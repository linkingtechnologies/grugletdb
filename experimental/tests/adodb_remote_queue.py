#!/usr/bin/env python3
import os, pathlib, subprocess, sys, threading
ROOT=pathlib.Path(__file__).resolve().parents[2]
sys.path.insert(0,str(ROOT/'experimental/tests'))
from mock_s3 import Server
runtime=sys.argv[1] if len(sys.argv)>1 else '--double'
server=Server();threading.Thread(target=server.serve_forever,daemon=True).start()
env=os.environ.copy();env['GRUGLETDB_M7_ENDPOINT']=f'http://127.0.0.1:{server.server_port}'
def run(mode,prefix,action):
 p=subprocess.run(['php','-n',str(ROOT/'experimental/tests/adodb_remote_queue.php'),runtime,mode,prefix,action],env=env,text=True,capture_output=True,timeout=60)
 assert p.returncode==0,(p.stdout,p.stderr)
 assert not p.stderr,p.stderr
 print(p.stdout.strip(),flush=True)
def run_armed(mode,prefix,fault):
 # the connection registers a reader pin through HEAD, so the fault is armed only once the client is connected
 p=subprocess.Popen(['php','-n',str(ROOT/'experimental/tests/adodb_remote_queue.php'),runtime,mode,prefix,'fault-'+fault],env=env,text=True,stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.PIPE)
 assert p.stdout.readline().strip()=='READY'
 server.fail[f'/test-bucket/{prefix}/HEAD']=fault
 out,err=p.communicate('go\n',timeout=60)
 assert p.returncode==0,(out,err)
 assert not err,err
 print(out.strip(),flush=True)

try:
 for mode in ('plain','encrypted'):
  for fault in ('before','after'):
   prefix=f'm8-{mode}-{fault}';run(mode,prefix,'init');run_armed(mode,prefix,fault)
 assert not server.stats['bad_signatures'],server.stats
 print('PASS SigV4: '+str(server.stats))
finally:server.shutdown();server.server_close()
