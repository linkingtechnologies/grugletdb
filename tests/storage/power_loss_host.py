#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Independent external witness for disposable single-writer power-loss tests.
No power-control commands. External host must survive the guest cut.
A local process-kill rehearsal is not physical durability certification.
"""
import argparse,hashlib,json,os,pathlib,secrets,select,subprocess,sys,time

def need(ok,msg):
    if not ok:raise RuntimeError(msg)

def record(f,v):
    f.write(json.dumps(v,separators=(',',':'))+'\n');f.flush();os.fsync(f.fileno())

def read_line(p,timeout):
    deadline=time.monotonic()+timeout;b=bytearray()
    while True:
        left=deadline-time.monotonic()
        if left<=0 or not select.select([p.stdout],[],[],left)[0]:raise TimeoutError('Guest did not respond')
        x=os.read(p.stdout.fileno(),1)
        if not x:raise EOFError('Guest disconnected')
        if x==b'\n':return json.loads(b)
        b.extend(x)
        need(len(b)<10000,'Oversized guest response')

def capture(a):
    need(a.count>0 and a.timeout>0,'Invalid count/timeout');need(not a.kill_after or 1<=a.kill_after<=a.count,'Invalid kill point')
    path=pathlib.Path(a.witness)
    with path.open('x') as f:
        os.chmod(path,0o600);fd=os.open(path.parent,os.O_RDONLY)
        try:os.fsync(fd)
        finally:os.close(fd)
        record(f,{'kind':'start','test':'single-writer-pair-v1','requested':a.count,'rehearsal':bool(a.kill_after)})
        p=subprocess.Popen(a.command,stdin=subprocess.PIPE,stdout=subprocess.PIPE,bufsize=0)
        try:
            need(read_line(p,a.timeout)=={'ready':True},'Guest not ready')
            for i in range(1,a.count+1):
                intent={'id':i,'payload':secrets.token_hex(32)};record(f,{'kind':'intent',**intent});p.stdin.write((json.dumps(intent)+'\n').encode());p.stdin.flush()
                if a.kill_after==i:
                    p.kill();p.wait();record(f,{'kind':'interrupted','reason':'local-process-kill-rehearsal'});return
                need(read_line(p,a.timeout)=={'ack':i},'Invalid acknowledgment');record(f,{'kind':'ack','id':i})
            p.stdin.close();need(p.wait(timeout=a.timeout)==0,'Guest exited with error');record(f,{'kind':'complete'})
        except (EOFError,TimeoutError,BrokenPipeError,KeyboardInterrupt) as ex:
            record(f,{'kind':'interrupted','reason':type(ex).__name__})
        finally:
            if p.poll() is None:p.kill();p.wait()

def verify(path,data):
    rows=[json.loads(line) for line in pathlib.Path(path).read_text().splitlines()];need(rows and rows[0]['kind']=='start','Missing witness header');intents={};acks=set();terminal=None
    for r in rows[1:]:
        need(terminal is None,'Records after terminal');kind=r['kind']
        if kind=='intent':
            i=r['id'];need(i==len(intents)+1 and len(acks)==len(intents),'Unexpected intent order');intents[i]=r['payload']
        elif kind=='ack':
            i=r['id'];need(i==len(intents) and i not in acks,'Unexpected ACK');acks.add(i)
        elif kind in ('complete','interrupted'):terminal=kind
        else:raise RuntimeError('Unknown witness event')
    need(terminal is not None,'Incomplete witness; do not certify');need(bool(intents),'No intents observed');need(terminal!='complete' or len(acks)==len(intents)==rows[0]['requested'],'Incomplete completed run')
    need(data['integrity']['ok'],'Guest integrity failure');actual=data['rows'] or {};expected={};present=set()
    for i,payload in intents.items():
        a=f'a:{i:012d}';b=f'b:{i:012d}';need((a in actual)==(b in actual),'Torn transaction '+str(i))
        if a in actual:present.add(i);expected[a]=payload;expected[b]=hashlib.sha256(('pair:'+payload).encode()).hexdigest()
    need(actual==expected,'Unexpected or incorrect data');need(acks<=present,'Acknowledged transaction lost')
    need(present==set(range(1,len(present)+1)),'Non-prefix committed history')
    return dict(status='PASS',intents=len(intents),durable_host_acks=len(acks),visible=len(present),unknown_committed=len(present-acks),terminal=terminal,rehearsal=rows[0]['rehearsal'],physical_power_cut_verified=False)

if __name__=='__main__':
    ap=argparse.ArgumentParser();sub=ap.add_subparsers(dest='action',required=True)
    c=sub.add_parser('capture');c.add_argument('--witness',required=True);c.add_argument('--count',type=int,default=100000);c.add_argument('--timeout',type=int,default=15);c.add_argument('--kill-after',type=int,default=0,help='Local process-kill rehearsal only');c.add_argument('command',nargs=argparse.REMAINDER)
    v=sub.add_parser('verify');v.add_argument('--witness',required=True);v.add_argument('--scan',required=True)
    a=ap.parse_args()
    if a.action=='capture':
        if a.command and a.command[0]=='--':a.command=a.command[1:]
        need(bool(a.command),'Guest command required');capture(a)
    else:print(json.dumps(verify(a.witness,json.loads(pathlib.Path(a.scan).read_text())),indent=2))
