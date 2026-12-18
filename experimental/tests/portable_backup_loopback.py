#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
import json,os,pathlib,subprocess,sys,tempfile,threading,shutil
sys.path.insert(0,str(pathlib.Path(__file__).resolve().parent))
from mock_s3 import Server,Handler,KEY,SECRET,TOKEN,ROOT
class TestHandler(Handler):
 def do_DELETE(self):
  if not self.verify(b''): return self.reply(403)
  with self.server.lock:
   old=self.server.objects.get(self.path)
   if old is None or old[1]!=self.headers.get('If-Match'):return self.reply(412)
   self.server.stats['DELETE']+=1;del self.server.objects[self.path];return self.reply(204)
 def do_PUT(self):
  with self.server.lock:
   if self.path in self.server.inject:
    n,stage=self.server.inject[self.path];n-=1
    if n==0:self.server.fail[self.path]=stage;del self.server.inject[self.path]
    else:self.server.inject[self.path]=(n,stage)
  super().do_PUT()
server=Server();server.RequestHandlerClass=TestHandler;server.inject={};server.stats['DELETE']=0;threading.Thread(target=server.serve_forever,daemon=True).start()
env=dict(os.environ,M118_ENDPOINT=f'http://127.0.0.1:{server.server_port}',AWS_ACCESS_KEY_ID=KEY,AWS_SECRET_ACCESS_KEY=SECRET,AWS_SESSION_TOKEN=TOKEN)
checks=0
def check(b,label):
 global checks
 assert b,label;checks+=1;print('PASS '+label,flush=True)
def run(*args):
 global checks
 p=subprocess.run(['php','-n',str(ROOT/'experimental/tests/portable_backup_client.php'),*map(str,args)],env=env,text=True,capture_output=True,timeout=120)
 assert p.returncode==0,(args,p.stdout,p.stderr);lines=p.stdout.splitlines();checks+=sum(l.startswith('PASS ') for l in lines);print('\n'.join(l for l in lines if l.startswith('PASS ')),flush=True);return json.loads(lines[-1]) if lines and lines[-1].startswith('{') else None
try:
 with tempfile.TemporaryDirectory() as d:
  for mode in ('plain','encrypted'):
   for ver in ('9',):
    p=f'source-{mode}-{ver}';path=pathlib.Path(d)/p;target='target-'+p;tv='9'
    info=run('capture',p,ver,mode,path,2 if ver=='9' else 0);check(info['snapshots']>2,'checkpoint extends retained suffix')
    if ver=='9':check(info['omitted']>0,'retention excludes older history')
    baseline={k:v for k,v in server.objects.items() if k.startswith('/test-bucket/'+p+'/')}
    run('init',target,tv,mode,path);r=run('restore',target,tv,mode,path);check(info['source_head'] in r['source_to_destination'],'source to destination map returned');run('verify',target,tv,mode,path,info['first_tx'] or '')
    check(baseline=={k:v for k,v in server.objects.items() if k.startswith('/test-bucket/'+p+'/')},'restore leaves source byte-identical')
    same=target+'-same';run('init',same,ver,mode,path);run('restore',same,ver,mode,path);run('verify',same,ver,mode,path,info['first_tx'] or '')
    for stage in ('before','after'):
     q=target+'-'+stage;run('init',q,tv,mode,path);server.inject['/test-bucket/'+q+'/HEAD']=(2,stage);run('uncertain',q,tv,mode,path);before=dict(server.objects);n=server.stats['PUT'];result=run('reconcile',q,tv,mode,path);check(result['status']==('not_observed' if stage=='before' else 'published_verified'),'restore failure reconciled '+stage);check(not result['retry_authorized'] and server.stats['PUT']==n and before==server.objects,'reconcile is read-only and no retry authorization')
  # Exercise the actual CLI, including an independently captured archive.
  ce=dict(env,AWS_REGION='us-east-1',GRUGLETDB_S3_ENDPOINT=env['M118_ENDPOINT'],GRUGLETDB_S3_BUCKET='test-bucket',GRUGLETDB_S3_PREFIX='source-plain-9',GRUGLETDB_S3_PORTABLE_VERSION='9',GRUGLETDB_S3_LOOPBACK_HTTP='yes',GRUGLETDB_S3_GC_TOKEN='a'*32,GRUGLETDB_S3_GC_V9_CONFIRM='yes')
  def cli(*args,approved=False,script='s3-portable-backup.php'):
   e=dict(ce);e.pop('GRUGLETDB_S3_PORTABLE_OFFLINE_CONFIRM',None)
   if approved:e['GRUGLETDB_S3_PORTABLE_OFFLINE_CONFIRM']='yes'
   return subprocess.run(['php','-n',str(ROOT/'experimental/bin'/script),*map(str,args)],env=e,text=True,capture_output=True,timeout=60)
  path=pathlib.Path(d)/'cli-archive';b=cli('acquire',script='s3-gc.php');assert b.returncode==0,b.stderr;epoch=json.loads(b.stdout)['epoch']
  check(cli('capture',path,epoch).returncode!=0 and not path.exists(),'CLI capture requires confirmation')
  b=cli('capture',path,epoch,2,approved=True);assert b.returncode==0,b.stderr;catalog=json.loads(b.stdout)['catalog'];check(cli('verify',path).returncode==0,'CLI capture and verify');check(cli('release',epoch,script='s3-gc.php').returncode==0,'operator releases source barrier')
  ce['GRUGLETDB_S3_PREFIX']='cli-restored';check(cli('init-destination').returncode!=0,'CLI init requires confirmation');check(cli('init-destination',approved=True).returncode==0,'CLI initializes destination');check(cli('init-destination',approved=True).returncode!=0,'CLI refuses reused prefix');check(cli('restore',path,catalog).returncode!=0,'CLI restore requires confirmation');b=cli('restore',path,catalog,approved=True);assert b.returncode==0,b.stderr;check(cli('reconcile',path,catalog).returncode==0,'CLI restore and reconcile')
  broken=pathlib.Path(d)/'corrupt';shutil.copytree(path,broken);obj=broken/'objects'/catalog;obj.write_bytes(obj.read_bytes()+b'x');check(cli('verify',broken).returncode!=0,'corrupted archive rejected');ce['GRUGLETDB_S3_PREFIX']='cli-corrupt-target';check(cli('init-destination',approved=True).returncode==0,'corrupt test destination initialized');n=server.stats['PUT'];check(cli('restore',broken,catalog,approved=True).returncode!=0 and server.stats['PUT']==n,'corrupt archive never writes destination')
  check(server.stats['bad_signatures']==0,'independent SigV4 validation')
 print('TOTAL',checks,'PASS',json.dumps(server.stats),flush=True);pathlib.Path(sys.argv[1]).write_text(json.dumps(dict(status='PASS_LOOPBACK_ONLY',checks=checks,http=server.stats),indent=2)+'\n')
finally:server.shutdown();server.server_close()
