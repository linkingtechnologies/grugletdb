#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
import json,os,pathlib,subprocess,sys,tempfile,threading
sys.path.insert(0,str(pathlib.Path(__file__).resolve().parent))
from mock_s3 import Server,Handler,KEY,SECRET,TOKEN,ROOT
class GcHandler(Handler):
 def do_DELETE(self):
  if not self.verify(b''):
   with self.server.lock:self.server.stats['bad_signatures']+=1
   return self.reply(403)
  with self.server.lock:
   self.server.stats['DELETE']+=1;fault=self.server.delete_fault.pop(self.path,None)
  if fault=='pause':
   self.server.paused.set()
   if not self.server.resume.wait(15):return self.reply(503)
  with self.server.lock:
   old=self.server.objects.get(self.path)
   if fault=='race' and old:old=(old[0],'"changed"');self.server.objects[self.path]=old
   if not old or self.headers.get('If-Match')!=old[1]:self.server.stats['412']+=1;return self.reply(412)
   if fault=='before':return self.reply(503)
   del self.server.objects[self.path]
   if fault=='after':return self.reply(503)
   return self.reply(204)
server=Server();server.RequestHandlerClass=GcHandler;server.stats['DELETE']=0;server.delete_fault={};server.paused=threading.Event();server.resume=threading.Event();threading.Thread(target=server.serve_forever,daemon=True).start()
env=dict(os.environ,M124B_ENDPOINT=f'http://127.0.0.1:{server.server_port}',AWS_ACCESS_KEY_ID=KEY,AWS_SECRET_ACCESS_KEY=SECRET,AWS_SESSION_TOKEN=TOKEN)
checks=0
try:
 for mode in ('plain','encrypted'):
  for toggle in ('off','on'):
   p=subprocess.run(['php','-n',str(ROOT/'experimental/tests/request_guards.php'),mode,toggle],env=env,capture_output=True,text=True,timeout=60)
   print(mode,toggle,p.stdout,p.stderr,flush=True);assert p.returncode==0
   checks+=sum(x.startswith('PASS ') for x in p.stdout.splitlines())
 assert server.stats['bad_signatures']==0
 print('TOTAL',checks,server.stats)
 pathlib.Path(sys.argv[1]).write_text(json.dumps({'checks':checks,'requests':server.stats},indent=2)+'\n')
finally:server.shutdown();server.server_close()
