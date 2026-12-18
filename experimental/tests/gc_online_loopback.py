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
env=dict(os.environ,M117F_ENDPOINT=f'http://127.0.0.1:{server.server_port}',AWS_ACCESS_KEY_ID=KEY,AWS_SECRET_ACCESS_KEY=SECRET,AWS_SESSION_TOKEN=TOKEN)
checks=0
def check(b,label):
 global checks
 assert b,label;checks+=1;print('PASS '+label,flush=True)
def start(prefix,mode,action,*args):return subprocess.Popen(['php','-n',str(ROOT/'experimental/tests/gc_online_client.php'),prefix,mode,action,*map(str,args)],env=env,text=True,stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.PIPE)
def finish(p):
 global checks
 out,err=p.communicate(timeout=90);assert p.returncode==0,(out,err);lines=out.splitlines();checks+=sum(l.startswith('PASS ') for l in lines);print('\n'.join(l for l in lines if not l.startswith('{')),flush=True);return json.loads(lines[-1]) if lines and lines[-1].startswith('{') else None
def run(*a):return finish(start(*a))
try:
 with tempfile.TemporaryDirectory() as d:
  for mode in ('plain','encrypted'):
   for fault in ('none','before','after','race','pause','prepare-before','prepare-after','finish-before','finish-after'):
    prefix='m117f-'+mode+'-'+fault;info=run(prefix,mode,'init');ip=pathlib.Path(d)/'info.json';ip.write_text(json.dumps(info));base='/test-bucket/'+prefix+'/';key=base+'objects/'+info['orphan'];original=dict(server.objects);n=server.stats['DELETE']
    if fault.startswith('prepare-'):
     stage=fault.split('-')[1];server.fail[base+'HEAD']=stage;run(prefix,mode,'prepare-uncertain',ip);c=run(prefix,mode,'status',ip);check(bool(c['gc_intent'])==(stage=='after') and c['object_generation']==(2 if stage=='after' else 1) and (c['gc_barrier'] is None)==(stage=='after'),'intent CAS and generation fault reconciled');check(server.stats['DELETE']==n,'uncertain preparation issued no DELETE')
     if stage=='before':run(prefix,mode,'prepare',ip)
    else:run(prefix,mode,'prepare',ip)
    check(server.stats['DELETE']==n,'preparation issued no DELETE')
    if fault=='pause':
     server.paused.clear();server.resume.clear();server.delete_fault[key]='pause';p=start(prefix,mode,'sweep-stale',ip);check(server.paused.wait(8),'old DELETE paused at server');v=run(prefix,mode,'online',ip);check(key in server.objects,'transactions completed before DELETE');check(run(prefix,mode,'sweep',ip)['outcome']=='deleted','second GC worker removes same key');run(prefix,mode,'finish',ip);newkey=base+'objects/'+v['new'];newbytes=server.objects[newkey];server.resume.set();finish(p);check(key not in server.objects and server.objects[newkey]==newbytes,'delayed DELETE cannot affect new incarnation');run(prefix,mode,'verify',ip);continue
    run(prefix,mode,'online',ip)
    if fault in ('before','after','race'):
     server.delete_fault[key]=fault;run(prefix,mode,'sweep-error',ip);check((key in server.objects)==(fault!='after'),'actual target state matches failure');
     if fault=='race':
      check(server.stats['412']>0,'conditional DELETE precondition rejected');continue
    result=run(prefix,mode,'sweep',ip);check(result['outcome']==('already_absent' if fault=='after' else 'deleted'),'explicit sweep reconciles target');check(set(original)-set(server.objects)=={key},'only orphan removed')
    if fault.startswith('finish-'):
     stage=fault.split('-')[1];server.fail[base+'HEAD']=stage;run(prefix,mode,'finish-uncertain',ip);c=run(prefix,mode,'status',ip);check(bool(c['gc_intent'])==(stage=='before') and c['object_generation']==2,'completion CAS fault reconciled; generation retained')
     if stage=='before':run(prefix,mode,'finish',ip)
     else:check(c['gc_barrier'] is None,'no barrier after completion')
    else:run(prefix,mode,'finish',ip)
    run(prefix,mode,'verify',ip)
  # Close an intent while another process has both a reader pin and writer admission.
  for mode in ('plain','encrypted'):
   prefix='hold-'+mode;info=run(prefix,mode,'init');ip.write_text(json.dumps(info));run(prefix,mode,'prepare',ip);run(prefix,mode,'online',ip);run(prefix,mode,'sweep',ip)
   held=start(prefix,mode,'hold',ip);check(held.stdout.readline().strip()=='READY','independent client holds reader and writer');before=run(prefix,mode,'status',ip);run(prefix,mode,'finish',ip);after=run(prefix,mode,'status',ip);check(before['head']==after['head'] and before['writers']==after['writers'] and before['readers']==after['readers'],'finish preserves concurrent control roots');held.stdin.write('continue\n');held.stdin.flush();finish(held);run(prefix,mode,'verify',ip)
  prefix='cli-v9';info=run(prefix,'plain','init');ip.write_text(json.dumps(info));plan=pathlib.Path(d)/'plan.json';plan.write_text(json.dumps(info['plan']));inv=pathlib.Path(d)/'inv.json';inv.write_text(json.dumps(info['plan']['inventory']))
  cli_env=dict(env,AWS_REGION='us-east-1',GRUGLETDB_S3_ENDPOINT=env['M117F_ENDPOINT'],GRUGLETDB_S3_BUCKET='test-bucket',GRUGLETDB_S3_PREFIX=prefix,GRUGLETDB_S3_LOOPBACK_HTTP='yes',GRUGLETDB_S3_GC_TOKEN='a'*32)
  for k in ('GRUGLETDB_S3_GC_V9_CONFIRM','GRUGLETDB_S3_GC_CONDITIONAL_DELETE_QUALIFIED','GRUGLETDB_S3_GC_V9_PROTOCOL_CLIENTS_ONLY'):cli_env.pop(k,None)
  def cli(*args,approved=False):
   e=dict(cli_env)
   if approved:e.update(GRUGLETDB_S3_GC_V9_CONFIRM='yes',GRUGLETDB_S3_GC_CONDITIONAL_DELETE_QUALIFIED='yes',GRUGLETDB_S3_GC_V9_PROTOCOL_CLIENTS_ONLY='yes')
   return subprocess.run(['php','-n',str(ROOT/'experimental/bin/s3-gc.php'),*map(str,args)],env=e,text=True,capture_output=True,timeout=30)
  e=info['epoch'];digest=info['plan']['digest'];baseline=dict(server.objects);n=server.stats['DELETE'];r=cli('status');check(r.returncode==0 and json.loads(r.stdout)['object_generation']==1 and server.objects==baseline,'CLI status read-only');r=cli('plan',e,inv);check(r.returncode==0 and json.loads(r.stdout)==info['plan'],'CLI plan reproducible');check(cli('prepare',e,plan,digest).returncode!=0 and server.objects==baseline,'CLI requires confirmations');check(cli('prepare',e,plan,digest,approved=True).returncode==0 and server.stats['DELETE']==n,'CLI prepares without deletion');r=cli('status');check(r.returncode==0 and not json.loads(r.stdout)['barrier_held'] and json.loads(r.stdout)['intent_epoch']==e,'CLI reports detached intent');check(cli('release',e,approved=True).returncode!=0,'CLI refuses obsolete release');run(prefix,'plain','online',ip);check(cli('sweep',e,digest,info['orphan']).returncode!=0 and server.stats['DELETE']==n,'CLI refuses unconfirmed sweep');check(cli('sweep',e,digest,info['orphan'],approved=True).returncode==0,'CLI sweep succeeds');check(cli('finish',e,digest,approved=True).returncode==0,'CLI finish succeeds');run(prefix,'plain','verify',ip)
  if os.environ.get('M117F_OLD_ROOT'):
   old=pathlib.Path(os.environ['M117F_OLD_ROOT'])/'src/GrugletDB.php';script='require $argv[1]; $h=new GrugletDB\\S3HttpTransport(GrugletDB\\S3Signer::fromEnvironmentVariables("us-east-1"),getenv("M117F_ENDPOINT"),"test-bucket",10,true); try {new GrugletDB\\S3Store($h,"cli-v9",rangePacks:true,coordination:true,queue:true,automaticReaderPins:true,retainedHistory:true,writerAdmission:true,recoverableGc:true,generationAware:true); exit(1);} catch (GrugletDB\\StorageError $e) {exit(str_contains($e->getMessage(),"storage mode")?0:2);}'
   r=subprocess.run(['php','-n','-r',script,str(old)],env=env,capture_output=True,timeout=30);check(r.returncode==0,'actual alpha.17 refuses v9')
 check(server.stats['bad_signatures']==0,'independent SigV4 validation');print('TOTAL',checks,'PASS',json.dumps(server.stats),flush=True);pathlib.Path(sys.argv[1]).write_text(json.dumps(dict(status='PASS_LOOPBACK_ONLY',checks=checks,http=server.stats),indent=2)+'\n')
finally:server.resume.set();server.shutdown();server.server_close()
