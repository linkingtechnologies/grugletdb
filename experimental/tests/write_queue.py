#!/usr/bin/env python3
import os,subprocess,tempfile,threading,pathlib,select,json,time
from mock_s3 import ROOT,Server
server=Server();threading.Thread(target=server.serve_forever,daemon=True).start()
env=dict(os.environ,GRUGLETDB_M7_ENDPOINT=f'http://127.0.0.1:{server.server_port}')
checks=0
bench=[]
def check(b,label):
 global checks
 assert b,label;checks+=1;print('PASS '+label,flush=True)
def cmd(*args):return ['php','-n',str(ROOT/'experimental/tests/write_queue.php'),*map(str,args)]
def output(s):
 global checks
 print(s,end='',flush=True);checks+=sum(x.startswith('PASS ') for x in s.splitlines())
def run(*args):
 p=subprocess.run(cmd(*args),env=env,text=True,capture_output=True,timeout=60);assert p.returncode==0,(args,p.stdout,p.stderr);output(p.stdout);return p.stdout
def child(*args):return subprocess.Popen(cmd(*args),env=env,text=True,stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.PIPE)
def ready(p):
 assert select.select([p.stdout],[],[],15)[0],p.poll();return p.stdout.readline().strip()
def finish(p):
 o,e=p.communicate('\n',timeout=40);assert p.returncode==0,(o,e);output(o);return o
try:
 with tempfile.TemporaryDirectory() as td:
  for mode in ('plain','encrypted'):
   prefix='queue-'+mode;d=pathlib.Path(td)/mode;d.mkdir();run('init',prefix,mode);run('functional',prefix,mode,d)
   for fault in ('before','after'):
    pfx=f'fault-{mode}-{fault}';run('init',pfx,mode);p=child('fault',pfx,mode,fault)
    try:
     assert ready(p)=='READY';server.fail[f'/test-bucket/{pfx}/HEAD']=fault;finish(p)
    finally:
     if p.poll() is None:p.kill();p.wait()
   for fault in ('before','after'):
    pfx=f'enqueuefault-{mode}-{fault}';run('init',pfx,mode);p=child('enqueuefault',pfx,mode,fault)
    try:
     assert ready(p)=='READY';server.fail[f'/test-bucket/{pfx}/HEAD']=fault;finish(p)
    finally:
     if p.poll() is None:p.kill();p.wait()
   for action,recover in [('enqueuecrash','recover')]:
    pfx=f'{action}-{mode}';run('init',pfx,mode);p=child(action,pfx,mode)
    try:
     txid=ready(p);assert len(txid)==32;p.kill();p.wait(timeout=10);run(recover,pfx,mode,txid)
    finally:
     if p.poll() is None:p.kill();p.wait()
   pfx=f'corrupt-{mode}';run('init',pfx,mode);p=child('inventory-corrupt',pfx,mode)
   try:
    obj=ready(p);assert len(obj)==64;k=f'/test-bucket/{pfx}/objects/{obj}';raw,tag=server.objects[k];server.objects[k]=(raw[:-1]+bytes([raw[-1]^1]),tag);finish(p)
   finally:
    if p.poll() is None:p.kill();p.wait()
   for rep in range(2):
    pfx=f'workers-{mode}-{rep}';run('init',pfx,mode);ps=[child('worker',pfx,mode,i) for i in range(8)]
    try:
     for p in ps:assert ready(p)=='READY'
     before=server.stats.copy();start=time.monotonic()
     for p in ps:p.stdin.write('\n');p.stdin.flush()
     ids=[]
     for p in ps:
      o,e=p.communicate(timeout=40);assert p.returncode==0,(o,e);assert o.startswith('COMMITTED '),o;ids.append(o.strip().split()[1])
     elapsed=time.monotonic()-start;delta={k:server.stats[k]-before[k] for k in before};run('verify',pfx,mode,8);check(len(set(ids))==8,'distinct worker transaction IDs');bench.append(dict(mode=mode,workers=8,seconds=elapsed,**delta))
    finally:
     for p in ps:
      if p.poll() is None:p.kill();p.wait()
 check(server.stats['bad_signatures']==0,'independent SigV4 validation');print('TOTAL',checks,'PASS',json.dumps(server.stats),flush=True)
finally:server.shutdown();server.server_close()
