#!/usr/bin/env python3
import os,subprocess,threading,select,time,json
from mock_s3 import ROOT,Server
server=Server();threading.Thread(target=server.serve_forever,daemon=True).start();results=[]
try:
 for mode in ('plain','encrypted'):
  for rep in range(2):
   for variant in (('individual','queue') if rep==0 else ('queue','individual')):
    env=dict(os.environ,GRUGLETDB_M7_ENDPOINT=f'http://127.0.0.1:{server.server_port}',GRUGLETDB_TEST_INDIVIDUAL='1' if variant=='individual' else '0');pfx=f'bench-{mode}-{rep}-{variant}'
    def cmd(action,*args):return ['php','-n',str(ROOT/'experimental/tests/write_queue.php'),action,pfx,mode,*map(str,args)]
    subprocess.run(cmd('init'),env=env,check=True,capture_output=True,timeout=60)
    ps=[subprocess.Popen(cmd('benchworker',i,4),env=env,text=True,stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.PIPE) for i in range(8)]
    try:
     for p in ps:assert select.select([p.stdout],[],[],15)[0] and p.stdout.readline()=='READY\n'
     before=server.stats.copy();start=time.monotonic()
     for p in ps:p.stdin.write('\n');p.stdin.flush()
     for p in ps:
      o,e=p.communicate(timeout=50);assert p.returncode==0 and o=='COMMITTED\n',(o,e)
     seconds=time.monotonic()-start;delta={k:server.stats[k]-before[k] for k in before}
     verification=json.loads(subprocess.check_output(cmd('benchverify',32),env=env,text=True,timeout=60));assert verification['commits']==32
     r=dict(mode=mode,variant=variant,rep=rep,workers=8,seconds=seconds,**delta,**verification);results.append(r);print(json.dumps(r),flush=True)
    finally:
     for p in ps:
      if p.poll() is None:p.kill();p.wait()
 assert server.stats['bad_signatures']==0
finally:server.shutdown();server.server_close()
