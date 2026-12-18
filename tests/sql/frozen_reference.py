#!/usr/bin/env python3
"""Compare current M6 runtime to the frozen SQLite 3.40.1 oracle outputs produced in M5.2.
Does not recompile or reexecute SQLite. Uses exactly the earlier reference outputs.
"""
import json, os, pathlib, subprocess, sys, tempfile
ROOT=pathlib.Path(__file__).resolve().parents[2]
sys.path.insert(0,str(ROOT/'tests/sql'))
from oracle import equal_rows
for encrypted in (False,True):
 for name in ('core','indexes','joins'):
  old=json.loads((ROOT/'tests/sql/frozen'/f'{name}.expected.json').read_text());cases=json.loads((ROOT/'tests/sql/frozen'/f'{name}.cases.json').read_text())
  with tempfile.TemporaryDirectory() as td:
   env=os.environ.copy();env.pop('GRUGLETDB_TEST_KEY_FILE',None)
   if encrypted:
    key=pathlib.Path(td)/'key';key.write_bytes(os.urandom(32));env['GRUGLETDB_TEST_KEY_FILE']=str(key)
   p=subprocess.run(['php','-n',str(ROOT/'tests/sql/case_runner.php'),str(pathlib.Path(td)/'db')],input=json.dumps(cases),text=True,capture_output=True,check=True,timeout=90,env=env)
   assert not p.stderr,p.stderr
   actual=json.loads(p.stdout)
  assert len(actual)==len(old['cases']);n=0
  for x,y in zip(actual,old['cases']):
   assert x['id']==y['id'] and len(x['steps'])==len(y['steps'])
   for got,step in zip(x['steps'],y['steps']):
    want=step['sqlite'];assert want['status']==got['status'] and ((got.get('class') =='GrugletDB\\Sql\\SqlError') if want['status']=='error' else (want['affected']==got['affected'] and equal_rows(want['rows'],got['rows']))),(x['id'],step['sql'],want,got);n+=1
  print(('encrypted' if encrypted else 'plain'),name,f'{n}/{n} PASS against frozen SQLite {old["sqlite_version"]} reference',flush=True)
