#!/usr/bin/env python3
import os,subprocess,threading,json,secrets
from mock_s3 import ROOT,Server,KEY,SECRET,TOKEN,REGION
server=Server();threading.Thread(target=server.serve_forever,daemon=True).start()
try:
 endpoint=f'http://127.0.0.1:{server.server_port}';prefix='cli-v4'
 env=dict(os.environ,GRUGLETDB_M7_ENDPOINT=endpoint,GRUGLETDB_S3_ENDPOINT=endpoint,GRUGLETDB_S3_BUCKET='test-bucket',GRUGLETDB_S3_PREFIX=prefix,GRUGLETDB_S3_LOOPBACK_HTTP='yes',AWS_ACCESS_KEY_ID=KEY,AWS_SECRET_ACCESS_KEY=SECRET,AWS_SESSION_TOKEN=TOKEN,AWS_REGION=REGION)
 for k in ('GRUGLETDB_AWS_ROLE_ARN','GRUGLETDB_AWS_ROLE_SESSION','GRUGLETDB_AWS_EXTERNAL_ID','GRUGLETDB_KMS_WRAPPED_FILE','GRUGLETDB_KMS_KEY_ARN','GRUGLETDB_KMS_DOMAIN','GRUGLETDB_S3_SMOKE_KMS'):env.pop(k,None)
 for k in ('GRUGLETDB_KEY_FILE','GRUGLETDB_KEY_ENVELOPE','GRUGLETDB_KEK_FILE','GRUGLETDB_GCM_BUDGET','GRUGLETDB_S3_QUEUE_CONFIRM'):env.pop(k,None)
 subprocess.run(['php','-n',str(ROOT/'experimental/tests/write_queue.php'),'init',prefix,'plain'],env=env,check=True,capture_output=True,timeout=30)
 def run(*args,authorized=False,ok=True):
  e=dict(env);e['GRUGLETDB_S3_QUEUE_CONFIRM']='yes' if authorized else 'no';p=subprocess.run(['php','-n',str(ROOT/'experimental/bin/s3-queue.php'),*args],env=e,text=True,capture_output=True,timeout=30)
  assert (p.returncode==0)==ok,(args,p.stdout,p.stderr)
  return json.loads(p.stdout) if ok else None
 c=run('status');assert c['format']=='grugletdb-control-v6' and c['head'];print('PASS CLI status')
 assert not run('inventory')['deletion_authorized'];print('PASS CLI inventory')
 t=secrets.token_hex(16);run('pin-reader',t,ok=False);print('PASS CLI confirmation required')
 assert run('pin-reader',t,authorized=True)['snapshot']==c['head'];assert run('inventory')['reader_pins']==1;print('PASS CLI reader pin')
 assert run('unpin-reader',t,c['head'],authorized=True)['released'];print('PASS CLI reader release')
 assert run('drain',authorized=True)['resolved']==0;print('PASS CLI empty drain')
 assert run('result',secrets.token_hex(16))=={'receipt':None,'committed':None};print('PASS CLI absent receipt inspection')
 assert server.stats['bad_signatures']==0;print('PASS CLI signatures')
finally:server.shutdown();server.server_close()
