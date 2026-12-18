#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
import json,os,pathlib,random,sys,tempfile
R=pathlib.Path(__file__).resolve().parents[2];sys.path.insert(0,str(R/'tests/sql'));import oracle as m
cases=[]
for seed in range(11301,11307):
 rng=random.Random(seed)
 steps=['CREATE TABLE t(id INTEGER PRIMARY KEY, code TEXT UNIQUE, g INTEGER, h INTEGER, v TEXT)', 'CREATE INDEX ix ON t(g,h)', 'CREATE TABLE p(id INTEGER PRIMARY KEY,g INTEGER)', 'CREATE INDEX px ON p(g)']
 rows=[(i, f'c{i}' if i%7 else None, i%5,i%3, f'v{i%4}') for i in range(-20,21)]
 steps.append({'sql':'INSERT INTO t VALUES '+','.join(['(?,?,?,?,?)']*len(rows)),'params':[v for row in rows for v in row]})
 steps.append('INSERT INTO p VALUES(-1,4),(0,0),(1,1),(2,2),(3,NULL),(4,4),(5,0)')
 for i in range(75):
  k=rng.randrange(-23,23);lo=rng.randrange(-24,10);hi=rng.randrange(10,25);lim=rng.randrange(0,8);off=rng.randrange(0,6);direction=rng.choice(['ASC','DESC'])
  choices=[('SELECT id,v FROM t WHERE id BETWEEN ? AND ? ORDER BY id '+direction+' LIMIT ? OFFSET ?',[lo,hi,lim,off]),('SELECT id FROM t WHERE id>=? AND code=? ORDER BY id',[lo,f'c{k}']),('SELECT id FROM t WHERE g=? AND h=? AND code=? ORDER BY id',[k%5,k%3,f'c{k}']),('SELECT id AS x,v FROM t ORDER BY x '+direction+' LIMIT ? OFFSET ?',[lim,off]),('SELECT t.id,p.id FROM t LEFT JOIN p ON t.g=p.g AND t.h=p.id WHERE t.id BETWEEN ? AND ? ORDER BY t.id,p.id LIMIT ?',[lo,hi,lim]),('SELECT p.id,t.id FROM p JOIN t ON p.g=t.g AND p.id=t.h WHERE p.id=? ORDER BY p.id,t.id',[k%7]),('SELECT id FROM t WHERE code IS NULL ORDER BY id '+direction+' LIMIT ?',[lim]),('SELECT id,v FROM t WHERE g=? AND h=? ORDER BY v,id '+direction+' LIMIT ?',[k%5,k%3,lim]),('SELECT id FROM t AS q WHERE q.id=? ORDER BY q.id',[k])]
  sql,p=choices[i%len(choices)];steps.append({'sql':sql,'params':p})
  if i%15==0:steps.extend(['BEGIN',{'sql':'UPDATE t SET id=id+100 WHERE id=?','params':[k]},'SELECT id FROM t ORDER BY id DESC LIMIT 5','SAVEPOINT x',{'sql':'DELETE FROM t WHERE id=?','params':[k+100]},'SELECT id FROM t ORDER BY id DESC LIMIT 5','ROLLBACK TO x','RELEASE x','ROLLBACK'])
 cases.append({'id':f'planner-{seed}','steps':steps})
ref=os.environ.get('GRUGLETDB_SQLITE_ORACLE');oracle=m.Oracle(ref) if ref else m.PyOracle();report=[]
for mode in ('memory','local','encrypted'):
 with tempfile.TemporaryDirectory() as td:
  os.environ.pop('GRUGLETDB_TEST_KEY_FILE',None);os.environ['GRUGLETDB_TEST_ENGINE']='lsm-packed'
  if mode=='encrypted':p=pathlib.Path(td)/'key';p.write_bytes(b'k'*32);os.environ['GRUGLETDB_TEST_KEY_FILE']=str(p)
  res=m.run(cases,oracle,'memory' if mode=='memory' else 'local')
  fails=[(c['id'],s) for c in res for s in c['steps'] if s['status']!='PASS'];total=sum(len(c['steps']) for c in res);report.append({'mode':mode,'passed':total-len(fails),'total':total,'failures':fails});print(mode,total-len(fails),total,'SQLite',oracle.version,flush=True)
  if fails:print(fails[:4])
assert all(x['passed']==x['total'] for x in report)
