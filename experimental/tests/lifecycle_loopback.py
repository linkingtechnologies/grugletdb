#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
import json,os,pathlib,subprocess,sys,tempfile,threading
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
env=dict(os.environ,M119_ENDPOINT=f'http://127.0.0.1:{server.server_port}',AWS_ACCESS_KEY_ID=KEY,AWS_SECRET_ACCESS_KEY=SECRET,AWS_SESSION_TOKEN=TOKEN)
checks=0
def check(b,label):
 global checks
 assert b,label;checks+=1;print('PASS '+label,flush=True)
def start(*args):return subprocess.Popen(['php','-n',str(ROOT/'experimental/tests/lifecycle_client.php'),*map(str,args)],env=env,text=True,stdout=subprocess.PIPE,stderr=subprocess.PIPE)
def finish(p):
 global checks
 out,err=p.communicate(timeout=90);assert p.returncode==0,(p.args,out,err);lines=out.splitlines();checks+=sum(l.startswith('PASS ') for l in lines);print('\n'.join(l for l in lines if l.startswith('PASS ')),flush=True);return json.loads(lines[-1]) if lines and lines[-1].startswith('{') else None
def run(*args):return finish(start(*args))
def crash(*a):
 p=start('crash',*a)
 try:
  import select
  assert select.select([p.stdout],[],[],30)[0],'worker did not become ready';r=json.loads(p.stdout.readline());assert r['ready'];return r
 finally:p.kill();p.communicate(timeout=10)
def plan(path,*a):
 p=run('plan',*a);path.write_text(json.dumps(p));return p
try:
 with tempfile.TemporaryDirectory() as d:
  d=pathlib.Path(d)
  for version in ('9',):
   for mode in ('plain','encrypted'):
    a=(f'm119-{version}-{mode}',version,mode);f=d/(a[0]+'.json');seed=run('seed',*a);abandoned=crash(*a);s=run('status',*a)
    check(s['writers']==1 and s['readers']==1 and s['owner_held'] and s['pending']==1 and s['receipts']==2,'SIGKILL leaves owner, writer, reader and queue registered')
    p=plan(f,*a);check(p['remove_writers']==1 and p['remove_readers']==1 and p['preserve_pending']==1 and p['preserve_receipts']==2,'plan inventories abandoned participants and preserves queue');run('guards',*a)
    before=dict(server.objects);n=server.stats['PUT'];result=run('reconcile',*a,f);check(result['status']=='original_state_observed' and before==server.objects and server.stats['PUT']==n,'initial reconcile is read-only')
    r=run('apply',*a,f);check(r['status']=='applied','recovery applied');r=run('reconcile',*a,f);check(r['status']=='expected_state_observed','expected state observed');run('stale',*a,f)
    inv=run('inventory',*a);check('t:'+abandoned['id'] in inv['pending'] and 't:'+seed['ok'] in inv['receipts'] and 't:'+seed['conflict'] in inv['receipts'],'queue and both terminal receipts survive recovery')
    check(run('drain',*a)['resolved']==1 and run('drain',*a)['resolved']==0,'drain publishes pending once; second drain empty');run('verify',*a,abandoned['id']);run('ack-all',*a);run('gc-guard',*a)
  for mode in ('plain','encrypted'):
   for stage in ('before','after'):
    a=(f'fault-{mode}-{stage}','9',mode);f=d/(a[0]+'.json');run('empty',*a);run('pin',*a);plan(f,*a);server.fail['/test-bucket/'+a[0]+'/HEAD']=stage;run('fault',*a,f)
    n=server.stats['PUT'];r=run('reconcile',*a,f);check(r['status']==('original_state_observed' if stage=='before' else 'expected_state_observed') and server.stats['PUT']==n,'lost recovery response reconciled '+stage)
    if stage=='before':plan(f,*a);run('apply',*a,f)
    check(run('status',*a)['barrier_ready_at_observation'],'recovered reader no longer blocks maintenance')
    a=(f'drain-{mode}-{stage}','9',mode);f=d/(a[0]+'.json');run('seed',*a);abandoned=crash(*a);plan(f,*a);run('apply',*a,f)
    server.inject['/test-bucket/'+a[0]+'/HEAD']=(3,stage);run('fault-drain',*a);s=run('status',*a)
    check(s['writers']==1 and s['owner_held']==(stage=='before') and s['pending']==int(stage=='before'),'ambiguous drain preserves durable state '+stage)
    plan(f,*a);run('apply',*a,f);check(run('drain',*a)['resolved']==int(stage=='before'),'pending request only drained when still queued');run('verify',*a,abandoned['id']);run('ack-all',*a)
  a=('stale','9','plain');f=d/'stale.json';run('empty',*a);run('pin',*a);plan(f,*a);run('repin',*a);run('stale',*a,f)
  other=('foreign','9','plain');run('empty',*other);run('pin',*other);run('foreign',*other,f);plan(f,*a)
  x=start('apply',*a,f);y=start('apply',*a,f);r=[finish(x),finish(y)];check(sorted(z['status'] for z in r)==['applied','conflict'],'competing recovery CAS has one winner')
  # actual CLI, no mutation on inspection or failed confirmation
  a=('cli','9','plain');seed=run('seed',*a);abandoned=crash(*a);f=d/'cli.json'
  ce=dict(env,AWS_REGION='us-east-1',GRUGLETDB_S3_ENDPOINT=env['M119_ENDPOINT'],GRUGLETDB_S3_BUCKET='test-bucket',GRUGLETDB_S3_PREFIX=a[0],GRUGLETDB_S3_LIFECYCLE_VERSION='9',GRUGLETDB_S3_LOOPBACK_HTTP='yes')
  def cli(*args,confirm=False,exclude=False,consumed=False):
   e=dict(ce)
   for k,v in [('CONFIRM',confirm),('EXTERNAL_QUIESCENCE',exclude),('RECEIPT_CONSUMED',consumed)]:
    e.pop('GRUGLETDB_S3_LIFECYCLE_'+k,None)
    if v:e['GRUGLETDB_S3_LIFECYCLE_'+k]='yes'
   return subprocess.run(['php','-n',str(ROOT/'experimental/bin/s3-lifecycle.php'),*map(str,args)],env=e,text=True,capture_output=True,timeout=60)
  def good(p):assert p.returncode==0,(p.args,p.stdout,p.stderr);return json.loads(p.stdout)
  before=dict(server.objects);n=server.stats['PUT'];check(good(cli('status'))['pending']==1,'CLI status');p=good(cli('plan'));f.write_text(json.dumps(p));check(good(cli('result',abandoned['id']))['status']=='pending','CLI result pending');check(good(cli('result',seed['ok']))['status']=='committed','CLI result committed');check(good(cli('result',seed['conflict']))['status']=='conflict','CLI result conflict');check(good(cli('inventory'))['receipts'] and server.stats['PUT']==n and server.objects==before,'CLI inspections never write');m=cli('metrics');check(m.returncode==0 and 'grugletdb_remote_pending 1' in m.stdout and 'grugletdb_remote_receipts 2' in m.stdout and abandoned['id'] not in m.stdout and server.stats['PUT']==n,'Prometheus gauges are redacted and read-only')
  check(cli('apply',f,p['digest']).returncode!=0 and cli('apply',f,p['digest'],confirm=True).returncode!=0,'CLI apply requires two confirmations');check(cli('drain').returncode!=0,'CLI drain requires confirmation');check(good(cli('apply',f,p['digest'],confirm=True,exclude=True))['status']=='applied','CLI apply confirmed');check(good(cli('reconcile',f,p['digest']))['status']=='expected_state_observed','CLI reconcile');check(good(cli('drain',confirm=True))['resolved']==1,'CLI drain recovered request')
  r=good(cli('result',abandoned['id']));obj=r['receipt']['object'];check(r['status']=='committed' and not r['retry_authorized'],'CLI recovered result');check(cli('ack',abandoned['id'],obj,confirm=True).returncode!=0,'CLI ack requires durable consumption');check(cli('ack',abandoned['id'],'0'*64,confirm=True,consumed=True).returncode!=0,'CLI rejects wrong receipt ID');check(good(cli('ack',abandoned['id'],obj,confirm=True,consumed=True))['receipt_absent_confirmed_by_ack'],'CLI exact receipt acknowledged');check(good(cli('result',abandoned['id']))['status']=='committed','CLI history survives receipt acknowledgement');check(good(cli('result','b'*32))['status']=='unknown','CLI unknown never implies abort');limited=good(cli('result','b'*32,1));check(limited['status']=='unknown' and limited['reason']=='scan_limit' and limited['manifests_examined']==1,'bounded history scan stops safely');check(cli('result','b'*32,0).returncode!=0 and cli('result','b'*32,100001).returncode!=0,'invalid scan limits refused')
  if os.environ.get('M119_OLD_ROOT'):
   old=pathlib.Path(os.environ['M119_OLD_ROOT'])/'src/GrugletDB.php'
   code='require $argv[1]; $h=new GrugletDB\\S3HttpTransport(GrugletDB\\S3Signer::fromEnvironmentVariables("us-east-1"),getenv("M119_ENDPOINT"),"test-bucket",10,true); $s=new GrugletDB\\S3Store($h,"m119-9-plain",rangePacks:true,coordination:true,queue:true,automaticReaderPins:true,retainedHistory:true,writerAdmission:true,recoverableGc:true,generationAware:true,onlineGc:true); $sql=GrugletDB\\openSql($s,"lsm-packed",0); if($sql->query("SELECT id,v FROM ledger ORDER BY id")->rows!==[[1,"before"],[2,"after"]])exit(2); $sql->execute("INSERT INTO ledger VALUES (?,?)",[3,"old-release"]);'
   oldrun=subprocess.run(['php','-n','-r',code,str(old)],env=env,capture_output=True,timeout=60);check(oldrun.returncode==0,'fresh alpha.19 process reads and writes recovered v9')
  check(server.stats['bad_signatures']==0,'independent SigV4 validation')
 print('TOTAL',checks,'PASS',json.dumps(server.stats),flush=True);pathlib.Path(sys.argv[1]).write_text(json.dumps(dict(status='PASS_LOOPBACK_ONLY',checks=checks,http=server.stats),indent=2)+'\n')
finally:server.shutdown();server.server_close()
