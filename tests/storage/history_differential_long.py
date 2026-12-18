#!/usr/bin/env python3
"""Seeded SQL transaction sequences, plus selected historical SQLite tests, live reference."""
import argparse,json,os,pathlib,random,subprocess,sys,tempfile
root=pathlib.Path(__file__).resolve().parents[2];sys.path.insert(0,str(root/'tests/sql'))
from oracle import Oracle, PyOracle, equal_rows
p=argparse.ArgumentParser();p.add_argument('--oracle');p.add_argument('--seeds',type=int,default=20);a=p.parse_args();oracle=Oracle(a.oracle) if a.oracle else PyOracle();cases=[]
# Trans.test 6.1–6.6: selected DROP/recreate/rollback sequences, no Tcl catalog or named transaction syntax.
cases.append({'id':'sqlite-trans6','steps':['CREATE TABLE t1(a,b,c)','INSERT INTO t1 VALUES(1,2,3)','BEGIN','DROP TABLE t1','CREATE TABLE t1(p,q,r)','ROLLBACK','SELECT * FROM t1','BEGIN','DROP TABLE t1','CREATE TABLE t1(p,q,r)','COMMIT','SELECT * FROM t1','INSERT INTO t1 VALUES(1,2,3)','BEGIN','DROP TABLE t1','CREATE TABLE t1(a,b,c)','INSERT INTO t1 VALUES(4,5,6)','SELECT * FROM t1','DROP TABLE t1','ROLLBACK','SELECT * FROM t1']})
# savepoint.test 1.4.1–1.6: transaction-control behavior observed through actual row values.
cases.append({'id':'sqlite-savepoint1','steps':['CREATE TABLE t(id INTEGER PRIMARY KEY,v INTEGER)','SAVEPOINT sp1','INSERT INTO t VALUES(1,10)','SAVEPOINT sp2','INSERT INTO t VALUES(2,20)','RELEASE sp1','SELECT * FROM t ORDER BY id','SAVEPOINT sp1','SAVEPOINT sp2','UPDATE t SET v=99 WHERE id=1','ROLLBACK TO sp1','RELEASE sp1','SELECT * FROM t ORDER BY id','SAVEPOINT sp1','INSERT INTO t VALUES(3,30)','SAVEPOINT sp2','DELETE FROM t WHERE id=2','RELEASE sp2','ROLLBACK TO sp1','COMMIT','SELECT * FROM t ORDER BY id']})
for seed in range(a.seeds):
 rng=random.Random(19200+seed);steps=['CREATE TABLE t(id INTEGER PRIMARY KEY, bucket INTEGER NOT NULL, v INTEGER NOT NULL CHECK(v>=0), tag TEXT UNIQUE)','CREATE INDEX ix ON t(bucket)']
 def add(sql,*params):steps.append(dict(sql=sql,params=list(params)))
 for i in range(10):add('INSERT INTO t VALUES(?,?,?,?)',i,i%3,i,'init'+str(i))
 def op():
  i=rng.randrange(20);kind=rng.randrange(6)
  if kind==0:add('INSERT INTO t VALUES(?,?,?,?)',i,rng.randrange(3),rng.randrange(-2,20),'tag'+str(rng.randrange(20)))
  elif kind==1:add('UPDATE t SET v=v+? WHERE id=?',rng.randrange(-3,6),i)
  elif kind==2:add('DELETE FROM t WHERE id=?',i)
  elif kind==3:add('INSERT INTO t VALUES(?,?,?,?) ON CONFLICT(id) DO UPDATE SET v=excluded.v',i,rng.randrange(3),rng.randrange(20),'tag'+str(i))
  elif kind==4:add('SELECT id,v FROM t WHERE bucket=? ORDER BY id',rng.randrange(3))
  else:add('SELECT id,v FROM t WHERE id>=? AND id<? ORDER BY id',i//2,i+1)
 for i in range(18):
  steps.append('BEGIN');op();steps.append('SAVEPOINT s1');op();op();steps.append('SAVEPOINT s2');op()
  if rng.randrange(2):steps.append('ROLLBACK TO s2')
  steps.append('RELEASE s2');op()
  if rng.randrange(2):steps.append('ROLLBACK TO s1')
  steps.append('RELEASE s1');steps.append(rng.choice(['COMMIT','ROLLBACK']));steps.append('SELECT * FROM t ORDER BY id')
 cases.append({'id':f'random-{seed}','steps':steps})
expected=[oracle.execute_case(c) for c in cases];n=sum(map(len,expected));print('Oracle',oracle.version,'cases',len(cases),'steps',n,flush=True);reports=[]
for mode in ('memory','plain','encrypted'):
 with tempfile.TemporaryDirectory() as td:
  env=dict(os.environ,GRUGLETDB_TEST_ENGINE='lsm-packed');env.pop('GRUGLETDB_TEST_KEY_FILE',None);args=[] if mode=='memory' else [str(pathlib.Path(td)/'db')]
  if mode=='encrypted':key=pathlib.Path(td)/'key';key.write_bytes(os.urandom(32));env['GRUGLETDB_TEST_KEY_FILE']=str(key)
  r=subprocess.run(['php','-n',str(root/'tests/sql/case_runner.php'),*args],env=env,input=json.dumps(cases),text=True,capture_output=True,check=True,timeout=180);assert not r.stderr,r.stderr;actual=json.loads(r.stdout);assert len(actual)==len(cases),'missing result cases'
  failures=[]
  for c,w,g in zip(cases,expected,actual):
   assert g['id']==c['id'] and len(g['steps'])==len(w)
   for idx,(x,y) in enumerate(zip(w,g['steps'])):
    if not (x['status']==y['status'] and (y.get('class') =='GrugletDB\\Sql\\SqlError' if x['status']=='error' else x['affected']==y['affected'] and equal_rows(x['rows'],y['rows']))):failures.append(dict(case=c['id'],step=idx,sql=c['steps'][idx],expected=x,actual=y))
  row=dict(mode=mode,total=n,passed=n-len(failures),failures=failures);reports.append(row);print(mode,row['passed'],'/',n,flush=True)
  if failures:print(json.dumps(failures[:3]),flush=True)
assert all(not r['failures'] for r in reports)
