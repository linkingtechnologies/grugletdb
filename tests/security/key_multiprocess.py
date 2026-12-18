#!/usr/bin/env python3
import pathlib,subprocess,tempfile,json,os
root=pathlib.Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory() as d:
 p=pathlib.Path(d);key=p/'key';key.write_bytes(os.urandom(32));key.chmod(0o600);ledger=p/'budget'
 php=['php','-n']; env=dict(os.environ,GRUGLETDB_KEY_FILE=str(key));env.pop('GRUGLETDB_GCM_BUDGET',None)
 def cli(*args):return json.loads(subprocess.check_output(php+['bin/gcm-budget.php',*map(str,args)],cwd=root,env=env))
 cli('init-fresh',p/'db',ledger,60,480)
 workers=[subprocess.Popen(php+['tests/security/key_worker.php',str(key),str(ledger),'25'],cwd=root,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True) for _ in range(4)]
 results=[]
 for w in workers:
  o,e=w.communicate(timeout=30);assert w.returncode==0,e;results.append(json.loads(o))
 state=cli('status',p/'db',ledger)
 assert sum(r['ok'] for r in results)==60 and sum(r['refused'] for r in results)==40
 assert (state['calls'],state['bytes'])==(60,480)
 print(json.dumps({'workers':results,'calls':state['calls'],'bytes':state['bytes'],'attempted':100,'pass':True},indent=2))
