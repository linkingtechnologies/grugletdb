#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
import json,os,pathlib,random,sys,tempfile
R=pathlib.Path(__file__).resolve().parents[2];sys.path.insert(0,str(R/'tests/sql'));import oracle as m
cases=[]
for seed in range(11321,11327):
 rng=random.Random(seed);steps=['CREATE TABLE t(id INTEGER PRIMARY KEY,a INTEGER,b INTEGER,c INTEGER,v TEXT)', 'CREATE INDEX ab ON t(a,b)','CREATE INDEX cx ON t(c)']
 rows=[(i,i%3,i%2,i%67,None if i%7==0 else f'v{i%6}') for i in range(-60,61)]
 steps.append({'sql':'INSERT INTO t VALUES '+','.join(['(?,?,?,?,?)']*len(rows)),'params':[v for row in rows for v in row]});steps.append('ANALYZE t')
 for i in range(100):
  x=rng.randrange(-70,71);lim=rng.randrange(0,20);off=rng.randrange(0,12);direction=rng.choice(['ASC','DESC'])
  choices=[('SELECT id,v FROM t WHERE a=? AND b=? AND c=? ORDER BY id',[x%3,x%2,x%67]),('SELECT id,v FROM t ORDER BY v '+direction+',id LIMIT ? OFFSET ?',[lim,off]),('SELECT id,v FROM t WHERE a=? ORDER BY b,id DESC LIMIT ? OFFSET ?',[x%3,lim,off]),('SELECT id FROM t WHERE c=? ORDER BY id',[x%67]),('SELECT id FROM t ORDER BY (a+b) DESC,v,id LIMIT ? OFFSET ?',[lim,off]),('SELECT DISTINCT v FROM t ORDER BY v LIMIT ? OFFSET ?',[lim,off])]
  sql,p=choices[i%len(choices)];steps.append({'sql':sql,'params':p})
  if i%20==0:steps.extend(['BEGIN',{'sql':'UPDATE t SET c=1 WHERE id=?','params':[x]},'ANALYZE t','SELECT id FROM t WHERE c=1 ORDER BY id','ROLLBACK'])
  if i%25==0:steps.extend([{'sql':'UPDATE t SET c=42 WHERE id=?','params':[x]},'SELECT id FROM t WHERE c=42 ORDER BY id'])
 cases.append({'id':f'cost-{seed}','steps':steps})
ref=os.environ.get('GRUGLETDB_SQLITE_ORACLE');oracle=m.Oracle(ref) if ref else m.PyOracle();report=[]
for mode in ('memory','local','encrypted'):
 with tempfile.TemporaryDirectory() as td:
  os.environ.pop('GRUGLETDB_TEST_KEY_FILE',None);os.environ['GRUGLETDB_TEST_ENGINE']='lsm-packed'
  if mode=='encrypted':p=pathlib.Path(td)/'key';p.write_bytes(b'k'*32);os.environ['GRUGLETDB_TEST_KEY_FILE']=str(p)
  res=m.run(cases,oracle,'memory' if mode=='memory' else 'local')
  fails=[(c['id'],s) for c in res for s in c['steps'] if s['status']!='PASS'];total=sum(len(c['steps']) for c in res);report.append({'mode':mode,'passed':total-len(fails),'total':total,'failures':fails});print(mode,total-len(fails),total,'SQLite',oracle.version,flush=True)
  if fails:print(fails[:4])
assert all(x['passed']==x['total'] for x in report)
