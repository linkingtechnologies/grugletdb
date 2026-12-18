#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
import hashlib,json,os,pathlib,subprocess,sys,threading
sys.path.insert(0,str(pathlib.Path(__file__).resolve().parent))
from mock_s3 import Server,KEY,SECRET,TOKEN,ROOT
server=Server();threading.Thread(target=server.serve_forever,daemon=True).start()
env=dict(os.environ,M117E_ADMISSION_ENDPOINT=f'http://127.0.0.1:{server.server_port}',AWS_ACCESS_KEY_ID=KEY,AWS_SECRET_ACCESS_KEY=SECRET,AWS_SESSION_TOKEN=TOKEN)
checks=0
def check(b,label):
 global checks
 assert b,label;checks+=1;print('PASS '+label,flush=True)
def start(prefix,mode,action,*args):
 return subprocess.Popen(['php','-n',str(ROOT/'experimental/tests/admission.php'),prefix,mode,action,*map(str,args)],env=env,text=True,stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.PIPE)
def finish(p):
 global checks
 out,err=p.communicate(timeout=90);assert p.returncode==0,(out,err);lines=out.splitlines();checks+=sum(l.startswith('PASS ') for l in lines);print(out,end='',flush=True);return lines

def run(*a):return finish(start(*a))
try:
 for mode in ('plain','encrypted'):
  prefix='m117c-'+mode;run(prefix,mode,'init');ps=[start(prefix,mode,'worker',i) for i in range(3,7)]
  for p in ps:finish(p)
  run(prefix,mode,'verify-workers')
  prefix='direct-'+mode;run(prefix,mode,'empty');run(prefix,mode,'direct')
  prefix='queue-'+mode;run(prefix,mode,'empty');run(prefix,mode,'queue-guards')
  for stage in ('before','after'):
   prefix='release-'+mode+'-'+stage;run(prefix,mode,'empty');p=start(prefix,mode,'fault-release');check(p.stdout.readline().strip()=='READY','confirmed upload ready for release fault');server.fail['/test-bucket/'+prefix+'/HEAD']=stage;p.stdin.write('continue\n');p.stdin.flush();r=json.loads(finish(p)[-1]);check('/test-bucket/'+prefix+'/HEAD' not in server.fail and r['writers']==0,'release fault injected and registration removed')
  prefix='crash-'+mode;run(prefix,mode,'empty');p=start(prefix,mode,'hold');check(p.stdout.readline().strip()=='READY','writer registered in separate process');run(prefix,mode,'barrier');p.kill();p.communicate(timeout=10);run(prefix,mode,'barrier')
  for stage in ('before','after'):
   prefix='admission-'+mode+'-'+stage;run(prefix,mode,'empty');base='/test-bucket/'+prefix+'/';server.fail[base+'HEAD']=stage
   result=json.loads(run(prefix,mode,'fault-admission')[-1]);check(result['writers']==int(stage=='after'),'admission matches fault stage');check(not any(k.startswith(base+'objects/') for k in server.objects),'no object upload on ambiguous admission')
   prefix='barrier-'+mode+'-'+stage;run(prefix,mode,'empty');server.fail['/test-bucket/'+prefix+'/HEAD']=stage
   result=json.loads(run(prefix,mode,'fault-barrier')[-1]);check(result['barrier']==(stage=='after'),'barrier matches fault stage')
 for stage in ('before','after'):
  prefix='put-'+stage;run(prefix,'plain','empty');key='/test-bucket/'+prefix+'/objects/'+('0000000000000001'+hashlib.sha256(b'GrugletDB physical object v8\0'+b'0000000000000001\0'+hashlib.sha256(b'fault-object').hexdigest().encode()).hexdigest()[:48]);server.fail[key]=stage;run(prefix,'plain','fault-put');check((key in server.objects)==(stage=='after'),'object matches PUT failure stage')
 for i in range(6):
  prefix='race-'+str(i);run(prefix,'plain','empty');a=start(prefix,'plain','race-writer');b=start(prefix,'plain','race-barrier');r=finish(a)+finish(b);check(r.count('WIN')==1 and r.count('LOSE')==1,'one winner in writer/barrier race')
 check(server.stats['bad_signatures']==0,'independent SigV4 validation');print('TOTAL',checks,'PASS',json.dumps(server.stats),flush=True)
 pathlib.Path(sys.argv[1]).write_text(json.dumps(dict(status='PASS_LOOPBACK_ONLY',checks=checks,http=server.stats),indent=2)+'\n')
finally:server.shutdown();server.server_close()
