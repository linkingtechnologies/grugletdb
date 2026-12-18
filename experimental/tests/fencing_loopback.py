#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
import json,os,pathlib,subprocess,sys,threading
sys.path.insert(0,str(pathlib.Path(__file__).resolve().parent))
from mock_s3 import Server,KEY,SECRET,TOKEN,ROOT
s=Server();threading.Thread(target=s.serve_forever,daemon=True).start();env=dict(os.environ,M124B_ENDPOINT=f'http://127.0.0.1:{s.server_port}',AWS_ACCESS_KEY_ID=KEY,AWS_SECRET_ACCESS_KEY=SECRET,AWS_SESSION_TOKEN=TOKEN)
checks=0;rows=[]
try:
 for v in ('9',):
  for mode in ('plain','encrypted'):
   for toggle in ('on','off'):
    q=subprocess.run(['php','-n',str(ROOT/'experimental/tests/fencing_client.php'),mode,v,toggle],env=env,capture_output=True,text=True,timeout=60);print(v,mode,toggle,q.stdout,q.stderr,flush=True);assert q.returncode==0
    checks+=sum(l.startswith('PASS ') for l in q.stdout.splitlines());rows.append(dict(version=v,mode=mode,toggle=toggle,metrics=json.loads(q.stdout.splitlines()[-1])))
 assert s.stats['bad_signatures']==0
 result=dict(checks=checks,scenarios=len(rows),requests=s.stats,results=rows);print(json.dumps(result),flush=True);pathlib.Path(sys.argv[1]).write_text(json.dumps(result,indent=2)+'\n')
finally:s.shutdown();s.server_close()
