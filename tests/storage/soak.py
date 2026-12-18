#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Bounded rolling-epoch qualification on ONE persistent database per mode.
Run without python -O: prior independent replay oracle uses assertions.
Evidence stays in caller-owned new directory. No automatic resume after failure.
"""
import argparse, gzip, hashlib, json, os, pathlib, shutil, subprocess, sys, time
from ledger import verify
ROOT=pathlib.Path(__file__).resolve().parent

def need(ok, reason):
    if not ok: raise RuntimeError(reason)

def atomic_report(path, data):
    tmp=path.with_suffix('.tmp')
    with tmp.open('w') as f:
        json.dump(data,f,indent=2);f.write('\n');f.flush();os.fsync(f.fileno())
    os.replace(tmp,path)
    if os.name=='nt': return  # Windows cannot open a directory to sync it
    fd=os.open(path.parent,os.O_RDONLY)
    try: os.fsync(fd)
    finally: os.close(fd)

def run(a):
    need(__debug__, 'Python -O disables independent replay assertions')
    need(a.mode=='plain' or os.name!='nt', 'Key files need POSIX file permissions')
    need(1<=a.workers<=64 and 1<=a.ops<1000000 and a.seconds>0 and a.timeout>0,'Invalid bounds')
    p=pathlib.Path(a.work).absolute();p.mkdir(mode=0o700,parents=False,exist_ok=False)
    env=os.environ.copy();env.pop('GRUGLETDB_TEST_KEY_FILE',None)
    if a.mode=='encrypted':
        fd=os.open(p/'key',os.O_WRONLY|os.O_CREAT|os.O_EXCL,0o600)
        with os.fdopen(fd,'wb') as f:f.write(os.urandom(32))
        env['GRUGLETDB_TEST_KEY_FILE']=str(p/'key')
    db=p/'db';report=p/'report.json';results=[]
    r=dict(status='RUNNING',mode=a.mode,engine=a.engine,php=subprocess.check_output([a.php,'-n','-r','echo PHP_VERSION;'],text=True),workers=a.workers,ops=a.ops,target_seconds=a.seconds,epochs=results)
    atomic_report(report,r)
    def cmd(action,path,*args):return [a.php,'-n',str(ROOT/'soak_worker.php'),action,str(path),a.engine,*map(str,args)]
    def call(action,path,*args):
        cp=subprocess.run(cmd(action,path,*args),env=env,text=True,capture_output=True,timeout=a.timeout,check=True)
        need(not cp.stderr,cp.stderr);return json.loads(cp.stdout)
    def used(path):return sum(f.stat().st_size for f in path.rglob('*') if f.is_file())
    start=time.monotonic()
    try:
        call('seed',db);e=0
        while time.monotonic()-start<a.seconds or e==0:
            need(shutil.disk_usage(p).free>=a.min_free_mib*1024**2,'Free-space guard')
            need(e<1000000,'Epoch ID limit')
            ep=p/f'epoch-{e:06d}';ep.mkdir();gate=ep/'go';ps=[];logs=[];backups=[];t0=time.monotonic()
            try:
                for w in range(a.workers):
                    f=(ep/f'w{w}.log').open('w');logs.append(f);ps.append(subprocess.Popen(cmd('worker',db,w,a.ops,gate,e),env=env,stdout=f,stderr=subprocess.STDOUT))
                deadline=time.monotonic()+min(a.timeout,30)
                while not all((ep/f'w{w}.log').read_bytes().startswith(b'READY\n') for w in range(a.workers)):
                    need(time.monotonic()<deadline and all(x.poll() is None for x in ps),'Worker startup failed');time.sleep(.02)
                gate.touch()
                def ack_count():return sum((ep/f'w{w}.log').read_bytes().count(b'\n{"ack":') for w in range(a.workers))
                for k in range(2):
                    time.sleep(.10);active=sum(x.poll() is None for x in ps);before=ack_count();b=call('backup',db,ep/'archive',ep/f'restore{k}');after=ack_count();b.update(active_workers=active,ack_during_capture_restore=after-before);backups.append(b)
                deadline=time.monotonic()+a.timeout
                for x in ps:need(x.wait(timeout=max(.01,deadline-time.monotonic()))==0,'Worker failed')
                acks={};conflicts=0
                for w in range(a.workers):
                    lines=(ep/f'w{w}.log').read_text().splitlines();need(lines[0]=='READY','Missing READY');n=0;summary=0
                    for line in lines[1:]:
                        v=json.loads(line)
                        if 'ack' in v:
                            row=v['ack'];need(row[0] not in acks and row[0]==e*1000000000+w*1000000+n+1,'Unexpected ACK ID');acks[row[0]]=row;n+=1
                        else:conflicts+=v['conflicts'];summary+=1
                    need(n==a.ops and summary==1,'Incomplete worker report')
                need(len(acks)==a.workers*a.ops,'Missing ACKs')
                final=call('snapshot',db);verify(final,acks)
                for k,b in enumerate(backups):
                    data=call('snapshot',ep/f'restore{k}');b['verified_events']=verify(data);need(all(acks[x[0]]==x for x in data['ledger']),'Backup not subset of final ACKs')
                need(any(b['ack_during_capture_restore']>0 for b in backups),'No observed concurrent ACK during backup')
                fbackup=call('backup',db,ep/'archive',ep/'restore-final');verify(call('snapshot',ep/'restore-final'),acks)
                # Preserve raw client ACKs and exact final state for offline independent replay.
                evidence=ep/'evidence.json.gz'
                with gzip.open(evidence,'wt') as f:json.dump(dict(acks=list(acks.values()),final=final),f,separators=(',',':'))
                with evidence.open('r+b') as f:os.fsync(f.fileno())  # Windows syncs only a writable handle
                digest=hashlib.sha256(evidence.read_bytes()).hexdigest()
                gc=call('reset',db);empty=call('snapshot',db);verify(empty,{})
                row=dict(epoch=e,acknowledged=len(acks),conflicts=conflicts,seconds=round(time.monotonic()-t0,3),online_backups=backups,final_backup=fbackup,gc=gc,db_bytes_after_gc=used(db),evidence_sha256=digest,serial_replay=True,integrity=True)
                results.append(row);r.update(elapsed_seconds=round(time.monotonic()-start,3),acknowledged=sum(x['acknowledged'] for x in results));atomic_report(report,r);print(json.dumps(row),flush=True)
                # Only test-generated copies, after verification and evidence persistence.
                for n in ('archive','restore0','restore1','restore-final'):shutil.rmtree(ep/n)
                for f in logs:f.close()  # Windows cannot delete an open file
                for w in range(a.workers):(ep/f'w{w}.log').unlink()
                e+=1
            finally:
                for x in ps:
                    if x.poll() is None:x.kill();x.wait()
                for f in logs:f.close()
        r.update(status='PASS',elapsed_seconds=round(time.monotonic()-start,3));atomic_report(report,r)
    except BaseException as ex:
        r.update(status='FAIL',error=repr(ex),elapsed_seconds=round(time.monotonic()-start,3));atomic_report(report,r);raise

if __name__=='__main__':
    ap=argparse.ArgumentParser();ap.add_argument('--work',required=True);ap.add_argument('--mode',choices=('plain','encrypted'),required=True);ap.add_argument('--engine',choices=('lsm-packed','lsm-o1'),default='lsm-packed');ap.add_argument('--seconds',type=int,default=86400);ap.add_argument('--workers',type=int,default=8);ap.add_argument('--ops',type=int,default=500);ap.add_argument('--timeout',type=int,default=180);ap.add_argument('--min-free-mib',type=int,default=512);ap.add_argument('--php',default='php');run(ap.parse_args())
