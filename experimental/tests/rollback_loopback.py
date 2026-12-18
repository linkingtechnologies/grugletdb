#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
import hashlib,json,os,pathlib,subprocess,sys,tempfile,threading
sys.path.insert(0,str(pathlib.Path(__file__).resolve().parent))
from mock_s3 import Server,Handler,KEY,SECRET,TOKEN,ROOT
class TestHandler(Handler):
 def do_DELETE(self):
  if not self.verify(b''): return self.reply(403)
  with self.server.lock:
   old=self.server.objects.get(self.path)
   if old is None or old[1]!=self.headers.get('If-Match'):return self.reply(412)
   self.server.stats['DELETE']+=1;del self.server.objects[self.path];return self.reply(204)
 def do_GET(self):
  with self.server.lock:
   if self.path in self.server.swap:
    key,value=self.server.swap.pop(self.path);self.server.objects[key]=value
  super().do_GET()
s=Server();s.RequestHandlerClass=TestHandler;s.swap={};s.stats['DELETE']=0;threading.Thread(target=s.serve_forever,daemon=True).start()
env=dict(os.environ,M125_ENDPOINT=f'http://127.0.0.1:{s.server_port}',AWS_ACCESS_KEY_ID=KEY,AWS_SECRET_ACCESS_KEY=SECRET,AWS_SESSION_TOKEN=TOKEN)
checks=0
def ck(ok,label):
 global checks
 assert ok,label;checks+=1;print('PASS '+label,flush=True)
def call(action,p,v,mode,*args,ok=True,readonly=False,error=None):
 before=dict(s.objects);puts=s.stats['PUT'];q=subprocess.run(['php','-n',str(ROOT/'experimental/tests/rollback_client.php'),action,p,v,mode,*map(str,args)],env=env,capture_output=True,timeout=60)
 ck((q.returncode==0)==ok,f'{v}/{mode} {action} expected={ok}: '+(q.stderr.decode().splitlines()[0] if q.stderr else ''))
 if error is not None:ck(error.encode() in q.stdout+q.stderr,'expected rejection reason: '+error)
 if readonly:ck(before==s.objects and puts==s.stats['PUT'],'read-only including rejection')
 return q.stdout if ok else b''
try:
 with tempfile.TemporaryDirectory() as d:
  for v in ('9',):
   for mode in ('plain','encrypted'):
    p=f'witness-{v}-{mode}';head=f'/test-bucket/{p}/HEAD';call('init',p,v,mode);old=s.objects[head];oldraw=call('capture',p,v,mode,readonly=True);oldf=pathlib.Path(d)/(p+'-old');oldf.write_bytes(oldraw);olddig=hashlib.sha256(oldraw).hexdigest();oldroot=json.loads(oldraw)['head']
    call('advance',p,v,mode);beforepin=s.objects[head];call('pin',p,v,mode);current=s.objects[head]
    raw=call('capture',p,v,mode,readonly=True);f=pathlib.Path(d)/p;f.write_bytes(raw);dig=hashlib.sha256(raw).hexdigest();w=json.loads(raw)
    ck(w['manifests']==3 and w['checkpoints']==1,'complete retained history and checkpoint')
    ans=json.loads(call('verify',p,v,mode,f,dig,readonly=True));ck(ans['status']=='exact_frozen_state_verified' and not ans['cutover_authorized'] and not ans['retry_authorized'],'no automatic cutover or retry')
    call('verify',p,v,mode,f,'0'*64,ok=False,readonly=True,error='Witness approval mismatch');call('capture',p,v,mode,1,ok=False,readonly=True,error='Witness history limit exceeded');call('unconfirmed',p,v,mode,ok=False,readonly=True,error='External exclusion')
    # Simulate privileged storage rollback, not a legitimate CAS. Authenticated old ciphertext is valid.
    s.objects[head]=old;ck(json.loads(call('rows',p,v,mode))==[[1,'one']],'ordinary open accepts old authentic HEAD (negative control)')
    # read-only transaction updates control; restore original replay to exercise exact comparison
    s.objects[head]=old;call('verify',p,v,mode,f,dig,ok=False,readonly=True,error='Frozen control differs');call('verify',p,v,mode,oldf,olddig,readonly=True);ck(True,'exact older approved witness cannot detect subsequent unrecorded rollback (negative control)')
    s.objects[head]=beforepin;call('verify',p,v,mode,f,dig,ok=False,readonly=True,error='Frozen control differs')
    s.objects[head]=current;call('verify',p,v,mode,f,dig,readonly=True)
    # The same authentic control with missing history is not sufficient.
    k=f'/test-bucket/{p}/objects/{w["head"]}';body=s.objects.pop(k);call('verify',p,v,mode,f,dig,ok=False,readonly=True);s.objects[k]=body
    ancestor=f'/test-bucket/{p}/objects/{oldroot}';body=s.objects.pop(ancestor);call('verify',p,v,mode,f,dig,ok=False,readonly=True,error='Object read failed');s.objects[ancestor]=body
    # Wrong scope even with a valid witness digest.
    other=p+'-other';call('init',other,v,mode);call('verify',other,v,mode,f,dig,ok=False,readonly=True,error='Frozen control differs')
    # Replay during traversal: externally injected mutation must be detected at the final HEAD observation.
    s.swap[k]=(head,beforepin);n=s.stats['PUT'];call('verify',p,v,mode,f,dig,ok=False,error='Control changed during witness inspection');ck(head in s.objects and not s.swap and s.stats['PUT']==n,'mid-inspection control change injected without witness writes');s.objects[head]=current
    if True:
     c=json.loads(call('gc',p,v,mode));ck(c['object_generation']==2,'GC advances generation');advanced=s.objects[head]
     raw=call('capture',p,v,mode,readonly=True);f.write_bytes(raw);dig=hashlib.sha256(raw).hexdigest();ck(json.loads(raw)['object_generation']==2,'witness captures new generation')
     s.objects[head]=current;ck(json.loads(call('control',p,v,mode,readonly=True))['object_generation']==1,'ordinary control accepts generation rollback');call('verify',p,v,mode,f,dig,ok=False,readonly=True,error='Frozen control differs')
     s.objects[head]=advanced;call('verify',p,v,mode,f,dig,readonly=True)
    call('barrier',p,v,mode);call('capture',p,v,mode,ok=False,readonly=True,error='Witness requires nonempty fully drained control')
  # CLI on a fresh, drained plaintext v9 prefix.
  p='cli-witness';call('init',p,'9','plain');ce=dict(env,AWS_REGION='us-east-1',GRUGLETDB_S3_ENDPOINT=env['M125_ENDPOINT'],GRUGLETDB_S3_BUCKET='test-bucket',GRUGLETDB_S3_PREFIX=p,GRUGLETDB_S3_WITNESS_VERSION='9',GRUGLETDB_S3_LOOPBACK_HTTP='yes',GRUGLETDB_S3_WITNESS_EXTERNAL_QUIESCENCE='yes')
  def cli(*args,ok=True,confirm=True):
   e=dict(ce);e['GRUGLETDB_S3_WITNESS_EXTERNAL_QUIESCENCE']='yes' if confirm else 'no';before=dict(s.objects);n=s.stats['PUT'];q=subprocess.run(['php','-n',str(ROOT/'experimental/bin/s3-recovery-witness.php'),*map(str,args)],env=e,capture_output=True,timeout=60);ck((q.returncode==0)==ok,'CLI '+args[0]+': '+q.stderr.decode());ck(before==s.objects and n==s.stats['PUT'],'CLI read-only');return q.stdout
  cli('capture',ok=False,confirm=False);raw=cli('capture');f=pathlib.Path(d)/'cli';f.write_bytes(raw);dig=hashlib.sha256(raw).hexdigest();cli('verify',f,dig);f.write_bytes(raw+b'\n');cli('verify',f,dig,ok=False)
 ck(s.stats['bad_signatures']==0,'no invalid signatures');result={'checks':checks,'scenarios':2,'requests':s.stats};print(json.dumps(result));pathlib.Path(sys.argv[1]).write_text(json.dumps(result,indent=2)+'\n')
finally:s.shutdown();s.server_close()
