#!/usr/bin/env python3
import pathlib,subprocess,tempfile,json,os
root=pathlib.Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory() as d:
 p=pathlib.Path(d);key=p/'key';key.write_bytes(os.urandom(32));key.chmod(0o600);ledger=p/'budget'
 php=['php','-n'];env=dict(os.environ,GRUGLETDB_KEY_FILE=str(key));env.pop('GRUGLETDB_GCM_BUDGET',None)
 def cli(*args):return json.loads(subprocess.check_output(php+['bin/gcm-budget.php',*map(str,args)],cwd=root,env=env))
 cli('init-fresh',p/'db',ledger,60,480)
 workers=[subprocess.Popen(php+['tests/security/key_worker.php',str(key),str(ledger),'25','5','40'],cwd=root,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True) for _ in range(4)]
 results=[]
 for w in workers:
  o,e=w.communicate(timeout=30);assert w.returncode==0,e;results.append(json.loads(o))
 state=cli('status',p/'db',ledger)
 assert sum(r['ok'] for r in results)==60 and sum(r['refused'] for r in results)==40
 assert (state['calls'],state['bytes'])==(60,480)
 # Kill a worker after its first operation; charge the whole reservation, never refund.
 key=p/'key-crash';key.write_bytes(os.urandom(32));key.chmod(0o600);env['GRUGLETDB_KEY_FILE']=str(key);ledger=p/'crashbudget';cli('init-fresh',p/'db',ledger,10,80)
 code="require 'src/GcmBudget.php'; $p=GrugletDB\\Aes256Gcm::fromKeyFile($argv[1]); $g=GrugletDB\\GcmBudget::openLedger($p,$argv[2],5,40); $g->seal('worker','12345678'); echo 'READY'.PHP_EOL; fflush(STDOUT); sleep(60);"
 worker=subprocess.Popen(php+['-r',code,str(key),str(ledger)],cwd=root,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
 try:
  assert worker.stdout.readline().strip()=='READY';worker.kill();worker.wait(timeout=10)
 finally:
  if worker.poll() is None:worker.kill();worker.wait()
 before=cli('status',p/'db',ledger);assert (before['calls'],before['bytes'])==(5,40)
 r=json.loads(subprocess.check_output(php+['tests/security/key_worker.php',str(key),str(ledger),'10','5','40'],cwd=root));assert r=={'ok':5,'refused':5}
 after=cli('status',p/'db',ledger);assert (after['calls'],after['bytes'])==(10,80)
 print(json.dumps({'concurrent':results,'charged_calls':state['calls'],'charged_bytes':state['bytes'],'attempted':100,'kill_after_first_seal':{'before':before,'after':after,'second_worker':r},'pass':True},indent=2))
