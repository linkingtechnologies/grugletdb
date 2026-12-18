#!/usr/bin/env python3
"""Check adapter output against frozen SQLite 3.40.1 oracle (not a fresh SQLite run).
BLOB and TEXT both become byte strings at the ADOdb API boundary; BLOB tag is
normalized to TEXT while preserving bytes. Native SQL tests verify type distinction.
"""
import json, os, pathlib, subprocess, sys, tempfile
ROOT=pathlib.Path(__file__).resolve().parents[2];sys.path.insert(0,str(ROOT/'tests/sql'))
from oracle import equal_rows
runtime=sys.argv[1] if len(sys.argv)>1 else '--double'
for encrypted in (False,True):
 for name in ('core','indexes','joins'):
  old=json.loads((ROOT/'tests/sql/frozen'/f'{name}.expected.json').read_text());cases=(ROOT/'tests/sql/frozen'/f'{name}.cases.json').read_text()
  with tempfile.TemporaryDirectory() as td:
   env=os.environ.copy();env.pop('GRUGLETDB_TEST_KEY_FILE',None)
   if encrypted:
    key=pathlib.Path(td)/'key';key.write_bytes(os.urandom(32));env['GRUGLETDB_TEST_KEY_FILE']=str(key)
   p=subprocess.run(['php','-n',str(ROOT/'tests/adodb/differential.php'),runtime,str(pathlib.Path(td)/'db')],input=cases,text=True,capture_output=True,check=True,timeout=90,env=env)
   assert not p.stderr,p.stderr;actual=json.loads(p.stdout)
  assert len(actual)==len(old['cases']);n=0
  for x,y in zip(actual,old['cases']):
   assert x['id']==y['id'] and len(x['steps'])==len(y['steps'])
   for got,step in zip(x['steps'],y['steps']):
    want=step['sqlite'];assert want['status']==got['status'],(x['id'],step['sql'],want,got)
    if want['status']=='ok':
     rows=[[['t',v[1]] if v[0]=='b' else v for v in row] for row in want['rows']]
     assert want['affected']==got['affected'] and equal_rows(rows,got['rows']),(x['id'],step['sql'],want,got)
    n+=1
  print(('encrypted' if encrypted else 'plain'),name,f'{n}/{n} PASS via {runtime} (frozen SQLite {old["sqlite_version"]})',flush=True)
