#!/usr/bin/env python3
"""SQL compatibility on signed S3 v4, using frozen SQLite 3.40.1 results."""
import os,subprocess,tempfile,threading,pathlib,json,sys
from mock_s3 import ROOT,Server
sys.path.insert(0,str(ROOT/'tests/sql'));from oracle import equal_rows
server=Server();threading.Thread(target=server.serve_forever,daemon=True).start()
try:
 for mode in ('plain','encrypted'):
  with tempfile.TemporaryDirectory() as td:
   env=dict(os.environ,GRUGLETDB_M7_ENDPOINT=f'http://127.0.0.1:{server.server_port}',GRUGLETDB_TEST_COORDINATION='1',GRUGLETDB_TEST_QUEUE='1');env.pop('GRUGLETDB_TEST_KEY_FILE',None)
   if mode=='encrypted':
    p=pathlib.Path(td)/'key';p.write_bytes(os.urandom(32));env['GRUGLETDB_TEST_KEY_FILE']=str(p)
   for name in ('core','indexes','joins'):
    old=json.loads((ROOT/'tests/sql/frozen'/f'{name}.expected.json').read_text());cases=(ROOT/'tests/sql/frozen'/f'{name}.cases.json').read_text()
    p=subprocess.run(['php','-n',str(ROOT/'experimental/tests/s3_sql_runner.php'),f'v4-{mode}-{name}'],env=env,input=cases,text=True,capture_output=True,check=True,timeout=90);assert not p.stderr,p.stderr
    actual=json.loads(p.stdout);n=0;assert len(actual)==len(old['cases'])
    for x,y in zip(actual,old['cases']):
     assert x['id']==y['id'] and len(x['steps'])==len(y['steps'])
     for got,step in zip(x['steps'],y['steps']):
      want=step['sqlite'];assert want['status']==got['status'] and ((got.get('class') =='GrugletDB\\Sql\\SqlError') if want['status']=='error' else (want['affected']==got['affected'] and equal_rows(want['rows'],got['rows']))),(mode,x['id'],step['sql'],want,got);n+=1
    print(mode,name,f'{n}/{n} PASS',flush=True)
 assert server.stats['bad_signatures']==0;print(json.dumps(server.stats))
finally:server.shutdown();server.server_close()
