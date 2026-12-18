#!/usr/bin/env python3
import os,subprocess,tempfile,threading
from mock_s3 import ROOT,Server,KEY,SECRET,TOKEN,REGION
server=Server();threading.Thread(target=server.serve_forever,daemon=True).start()
try:
 with tempfile.TemporaryDirectory() as d:
  env=dict(os.environ,GRUGLETDB_S3_SMOKE_CONFIRM='yes',GRUGLETDB_S3_ENDPOINT=f'http://127.0.0.1:{server.server_port}',GRUGLETDB_S3_BUCKET='test-bucket',GRUGLETDB_S3_TEST_ROOT='test-m71',GRUGLETDB_S3_TEST_LOCAL_DIR=d,GRUGLETDB_S3_LOOPBACK_HTTP='yes',AWS_ACCESS_KEY_ID=KEY,AWS_SECRET_ACCESS_KEY=SECRET,AWS_SESSION_TOKEN=TOKEN,AWS_REGION=REGION)
  for k in ('GRUGLETDB_AWS_ROLE_ARN','GRUGLETDB_AWS_ROLE_SESSION','GRUGLETDB_AWS_EXTERNAL_ID','GRUGLETDB_KMS_WRAPPED_FILE','GRUGLETDB_KMS_KEY_ARN','GRUGLETDB_KMS_DOMAIN','GRUGLETDB_S3_SMOKE_KMS'):env.pop(k,None)
  p=subprocess.run(['php','-n',str(ROOT/'experimental/bin/s3-smoke.php')],env=env,text=True,capture_output=True,timeout=90)
  print(p.stdout,end='');assert p.returncode==0,p.stderr;assert server.stats['bad_signatures']==0;assert server.stats['ranges']>0;print('PASS runner on signed loopback only',server.stats)
finally:server.shutdown();server.server_close()
