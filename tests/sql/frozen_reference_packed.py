#!/usr/bin/env python3
"""Packed-mode comparisons against the frozen SQLite 3.40.1 advanced SQL reference."""
import json,os,pathlib,subprocess,sys,tempfile
root=pathlib.Path(__file__).resolve().parents[2];sys.path.insert(0,str(root/'tests/sql'))
from oracle import equal_rows
for casefile,reference in [('constraints','constraints'),('alter','alter')]:
 cases=json.loads((root/'tests/sql/frozen'/f'{casefile}.cases.json').read_text());want=json.loads((root/'tests/sql/frozen'/f'{reference}.expected.json').read_text());assert want['sqlite_version']=='3.40.1'
 for mode in ('memory','plain','encrypted'):
  with tempfile.TemporaryDirectory() as d:
   env=dict(os.environ,GRUGLETDB_TEST_ENGINE='lsm-packed');env.pop('GRUGLETDB_TEST_KEY_FILE',None);args=[] if mode=='memory' else [str(pathlib.Path(d)/'db')]
   if mode=='encrypted':key=pathlib.Path(d)/'key';key.write_bytes(os.urandom(32));env['GRUGLETDB_TEST_KEY_FILE']=str(key)
   proc=subprocess.run(['php','-n',str(root/'tests/sql/case_runner.php'),*args],env=env,input=json.dumps(cases),text=True,capture_output=True,check=True,timeout=90);assert not proc.stderr,proc.stderr;got=json.loads(proc.stdout)
  assert len(got)==len(want['cases']);n=0
  for a,b in zip(got,want['cases']):
   assert a['id']==b['id'] and len(a['steps'])==len(b['steps'])
   for step,ref in zip(a['steps'],b['steps']):
    exp=ref['sqlite'];assert step['status']==exp['status'] and ((step.get('class') =='GrugletDB\\Sql\\SqlError') if exp['status']=='error' else (step['affected']==exp['affected'] and equal_rows(step['rows'],exp['rows']))),(mode,a['id'],ref['sql'],step,exp);n+=1
  print(casefile,mode,f'{n}/{n} PASS (frozen SQLite 3.40.1)',flush=True)
