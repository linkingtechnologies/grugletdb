#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Persistent v9 synthetic endurance. Stop on unknown outcomes or residual registrations."""
import argparse,io,json,os,pathlib,re,secrets,select,shutil,signal,subprocess,sys,time,threading
ROOT=pathlib.Path(__file__).resolve().parents[2]
def need(ok,why):
    if not ok:raise RuntimeError(why)
def save(path,v):
    tmp=path.with_suffix('.tmp')
    with tmp.open('w') as f:json.dump(v,f,indent=2);f.write('\n');f.flush();os.fsync(f.fileno())
    os.replace(tmp,path)
def clean(c):return not any(c[k] for k in ('writers','readers','queue','receipts','owner','barrier','intent'))
def pct(a,p):return sorted(a)[(len(a)*p+99)//100-1]
def run(a,server=None):
    env=os.environ.copy();env.pop('GRUGLETDB_M124_KNOWN_CHILD_DEAD',None);root=env.get('GRUGLETDB_S3_TEST_ROOT','');endpoint=env.get('GRUGLETDB_S3_ENDPOINT','');region=env.get('AWS_REGION','');bucket=env.get('GRUGLETDB_S3_BUCKET','')
    need(env.get('GRUGLETDB_M123_CONFIRM')=='disposable-synthetic-only' and re.fullmatch(r'[A-Za-z0-9_-]+',root) and re.fullmatch(r'[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]',bucket),'dedicated configuration required')
    if a.backend=='loopback':need(server is not None and re.fullmatch(r'http://127\.0\.0\.1:\d+',endpoint) and env.get('GRUGLETDB_S3_LOOPBACK_HTTP')=='yes','loopback only')
    else:
        need(env.get('GRUGLETDB_S3_LOOPBACK_HTTP')!='yes' and endpoint.startswith('https://') and bucket.startswith('grugletdb-m123-'),'dedicated HTTPS endpoint required')
        if a.backend=='aws':need(re.fullmatch(r'[a-z]{2}-[a-z]+-\d+',region) and endpoint==f'https://s3.{region}.amazonaws.com','AWS regional endpoint required')
        else:need('amazonaws.com' not in endpoint and not env.get('GRUGLETDB_AWS_ROLE_ARN'),'MinIO credentials required')
    p=pathlib.Path(a.work).absolute();p.mkdir(mode=0o700,parents=False,exist_ok=False)
    prefix=root+'/m123-'+secrets.token_hex(12);db=prefix+'/endurance-'+a.mode
    report={'status':'RUNNING','backend_declared':a.backend,'mode':a.mode,'scope':'single host; persistent v9 database, selected synthetic GC targets','prefix':prefix,'target_seconds':a.seconds,'max_epochs':a.max_epochs,'workers':a.workers,'transaction_reader_limit':env.get('GRUGLETDB_M124_READER_LIMIT','0'),'ops_per_worker':a.ops,'backup_every':a.backup_every,'crash_every':a.crash_every,'inject_receipt_cas':a.inject_receipt_cas,'epochs':[],'limitations':['no multi-host or service identity attestation','no real network/power loss','full history retained','GC synthetic orphan only','backup under exclusive barrier','synthetic keys, never use real data']};path=p/'report.json';save(path,report);start=time.monotonic();ps=[];expected=[[0,'seed']]
    def cmd(op,*args):return ['php','-n',str(ROOT/'experimental/tests/endurance_worker.php'),db,a.mode,op,*map(str,args)]
    def call(op,*args,extra=None):
        q=subprocess.run(cmd(op,*args),env=env|(extra or {}),capture_output=True,text=True,timeout=a.timeout)
        if q.returncode:(p/'last-error.txt').write_text(q.stdout+q.stderr);raise RuntimeError('client failed: '+op)
        return json.loads(q.stdout.strip().splitlines()[-1])
    def ready(proc):need(bool(select.select([proc.stdout],[],[],a.timeout)[0]) and proc.stdout.readline().strip()=='READY','worker readiness failed')
    try:
        q=subprocess.run(['php','-n',str(ROOT/'experimental/tests/s3_probe.php'),prefix+'/probe'],env=env,capture_output=True,text=True,timeout=a.timeout);(p/'probe.txt').write_text(q.stdout+q.stderr);need(q.returncode==0,'conditional probe failed')
        need(clean(call('seed')),'seed residual');epoch=0
        while epoch==0 or (time.monotonic()-start<a.seconds and epoch<a.max_epochs):
            need(shutil.disk_usage(p).free>=a.min_free_mib*1024**2,'free space guard');ep=p/f'epoch-{epoch:05d}';ep.mkdir(mode=0o700)
            row={'epoch':epoch,'status':'RUNNING'};report['epochs'].append(row);save(path,report)
            t=time.monotonic();plan=call('prepare',epoch);planpath=ep/'plan.json';save(planpath,plan);row.update(mark_prepare_seconds=time.monotonic()-t,manifests=plan['manifests'],candidate_bytes=plan['bytes']);first=len(expected);ps=[]
            if server and a.inject_receipt_cas and epoch==0:server.inject=True
            for w in range(a.workers):ps.append(subprocess.Popen(cmd('worker',first+w*a.ops,a.ops),env=env,stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True))
            for proc in ps:ready(proc)
            t=time.monotonic()
            for proc in ps:proc.stdin.write('GO\n');proc.stdin.flush()
            row['sweep']=call('sweep',planpath);row['workers_alive_after_sweep']=sum(x.poll() is None for x in ps);acks=[];lat=[];retry=0;peaks=[];cleanup=[];contention=[]
            for w,proc in enumerate(ps):
                o,e=proc.communicate(timeout=a.timeout);(ep/f'worker-{w}.jsonl').write_text(o);(ep/f'worker-{w}.stderr').write_text(e);need(proc.returncode==0,'worker failed; unknown outcomes never retried')
                values=[json.loads(line) for line in o.splitlines()];need(len(values)==a.ops+1 and 'peak_php_bytes' in values[-1],'incomplete worker report');peaks.append(values[-1]['peak_php_bytes']);cleanup.append(values[-1].get('receipt_cleanup',{}));contention.append(values[-1].get('control_contention',{}))
                for i,v in enumerate(values[:-1]):
                    ident=first+w*a.ops+i;need(v['ack']==[ident,'event-'+str(ident)],'ACK identity mismatch');acks.append(v['ack']);lat.append(v['us']/1000);retry+=v['conflicts']
            ps=[];row.update(acks=len(acks),conflicts=retry,workload_seconds=time.monotonic()-t,p50_ms=pct(lat,50),p95_ms=pct(lat,95),p99_ms=pct(lat,99),peak_php_bytes=max(peaks),receipt_cleanup=cleanup,control_contention=contention);row['acks_per_second']=len(acks)/row['workload_seconds'];expected+=acks
            row['pre_finish_control']=call('status');save(path,report);row['finish_control']=call('finish',planpath);observed=call('verify');save(ep/'observed.json',observed);need(observed['rows']==expected and observed['integrity'],'ledger mismatch');row['post_verify_control']=observed['control'];save(path,report);need(clean(observed['control']),'registrations not drained; no automatic recovery')
            if a.backup_every and (epoch+1)%a.backup_every==0:
                t=time.monotonic();b=call('backup',ep/'archive',prefix+f'/restore-{a.mode}-{epoch}');need(b['rows']==expected and clean(b['control']),'backup mismatch/residual');row.update(backup_seconds=time.monotonic()-t,backup_snapshots=b['snapshots']);save(ep/'restore.json',b)
            if a.crash_every and (epoch+1)%a.crash_every==0:
                crash=subprocess.Popen(cmd('crash'),env=env,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True);ps=[crash];ready(crash);crash.kill();crash.wait(timeout=a.timeout);need(crash.returncode==-signal.SIGKILL,'expected SIGKILL');ps=[];row['crash_control']=call('status');need(row['crash_control']['writers']>=1 and row['crash_control']['readers']>=1,'missing abandoned registration');save(path,report)
                r=call('recover',extra={'GRUGLETDB_M124_KNOWN_CHILD_DEAD':'yes'});need(r['removed_writers']>=1 and r['removed_readers']>=1 and clean(r['control']),'recovery failed');v=call('verify');need(v['rows']==expected and clean(v['control']),'post-recovery mismatch');row['recovery']=r
            if server:
                with server.lock:row['simulator']={'requests':dict(server.stats),'objects':len(server.objects),'stored_bytes':sum(len(v[0]) for v in server.objects.values())}
                need(row['simulator']['requests']['bad_signatures']==0,'signature verification failure')
            row['status']='PASS';epoch+=1;report['acknowledged']=len(expected)-1;report['elapsed_seconds']=time.monotonic()-start;save(path,report);print('PASS epoch',epoch,'acks',row['acks'],flush=True)
        report['stop_reason']='epoch_cap' if epoch>=a.max_epochs and time.monotonic()-start<a.seconds else 'duration';report['status']=('INCOMPLETE_EPOCH_CAP' if report['stop_reason']=='epoch_cap' and a.seconds>=3600 else 'PASS_SELECTED_DURATION' if a.seconds>=3600 else 'PASS_SHORT_CONTROL');save(path,report)
    except BaseException as e:
        report.update(status='FAIL',error=str(e),elapsed_seconds=time.monotonic()-start)
        for i,proc in enumerate(ps):
            if proc.poll() is None:proc.kill()
            try:
                o,e=proc.communicate(timeout=10);(p/f'failure-worker-{i}.stdout').write_text(o);(p/f'failure-worker-{i}.stderr').write_text(e)
            except (OSError,ValueError,subprocess.TimeoutExpired):proc.wait(timeout=10)
        try:report['failure_control']=call('status')
        except Exception as x:report['failure_observation_error']=str(x)
        if server:
            with server.lock:report['failure_simulator']={'requests':dict(server.stats),'objects':len(server.objects),'stored_bytes':sum(len(v[0]) for v in server.objects.values())}
        save(path,report);raise
    return report

def main():
    ap=argparse.ArgumentParser(description=__doc__);ap.add_argument('--backend',required=True,choices=['aws','minio','loopback']);ap.add_argument('--mode',required=True,choices=['plain','encrypted']);ap.add_argument('--work',required=True);ap.add_argument('--seconds',type=int,default=3600);ap.add_argument('--max-epochs',type=int,default=1000);ap.add_argument('--workers',type=int,default=4);ap.add_argument('--ops',type=int,default=4);ap.add_argument('--backup-every',type=int,default=2);ap.add_argument('--crash-every',type=int,default=2);ap.add_argument('--timeout',type=int,default=180);ap.add_argument('--min-free-mib',type=int,default=512);ap.add_argument('--inject-receipt-cas',action='store_true',help='fault control: reject 20 plaintext receipt cleanup CAS attempts');a=ap.parse_args();need(1<=a.seconds<=259200 and 1<=a.max_epochs<=10000 and (2<=a.workers<=64 or a.inject_receipt_cas and a.workers==1) and 1<=a.ops<=100 and a.timeout>0 and a.backup_every>=0 and a.crash_every>=0 and a.min_free_mib>=0,'invalid bounds')
    need(not a.inject_receipt_cas or (a.backend=='loopback' and a.mode=='plain' and a.workers==1 and a.ops==1),'fault injection requires plain loopback, one worker and one operation')
    if a.backend!='loopback':
        if run(a)['status']=='INCOMPLETE_EPOCH_CAP':sys.exit(2)
        return
    sys.path.insert(0,str(ROOT/'experimental/tests'));from mock_s3 import Server,Handler,KEY,SECRET,TOKEN,REGION
    class DeleteHandler(Handler):
        def do_PUT(self):
            # Plaintext bounded contention control. Reject the receipt removal without mutating HEAD.
            if self.server.inject and self.path.endswith('/HEAD'):
                body=self.rfile.read(int(self.headers.get('Content-Length',0)))
                if not self.verify(body):
                    with self.server.lock:self.server.stats['bad_signatures']+=1
                    return self.reply(403)
                with self.server.lock:
                    old=self.server.objects.get(self.path)
                    if old and self.headers.get('If-Match')==old[1]:
                        previous=json.loads(old[0]);proposed=json.loads(body)
                        removed=set(previous.get('receipts',{}))-set(proposed.get('receipts',{}))
                        if removed and self.server.stats['receipt_cas_injected']<20:
                            self.server.stats['receipt_cas_injected']+=1;self.server.stats['PUT']+=1;self.server.stats['412']+=1
                            return self.reply(412)
                # Normal parent path re-verifies signature and CAS against latest state.
                self.rfile=io.BytesIO(body)
            return super().do_PUT()
        def do_DELETE(self):
            if not self.verify(b''):
                with self.server.lock:self.server.stats['bad_signatures']+=1
                return self.reply(403)
            with self.server.lock:
                self.server.stats['DELETE']+=1;old=self.server.objects.get(self.path)
                if old is None or old[1]!=self.headers.get('If-Match'):self.server.stats['412']+=1;return self.reply(412)
                del self.server.objects[self.path];return self.reply(204)
    s=Server();s.RequestHandlerClass=DeleteHandler;s.stats['DELETE']=0;s.stats['receipt_cas_injected']=0;s.inject=False;threading.Thread(target=s.serve_forever,daemon=True).start()
    for k in list(os.environ):
        if k.startswith('GRUGLETDB_AWS_'):os.environ.pop(k)
    os.environ.update(GRUGLETDB_M123_CONFIRM='disposable-synthetic-only',GRUGLETDB_S3_TEST_ROOT='test-m124',GRUGLETDB_S3_ENDPOINT=f'http://127.0.0.1:{s.server_port}',GRUGLETDB_S3_BUCKET='test-bucket',GRUGLETDB_S3_LOOPBACK_HTTP='yes',AWS_ACCESS_KEY_ID=KEY,AWS_SECRET_ACCESS_KEY=SECRET,AWS_SESSION_TOKEN=TOKEN,AWS_REGION=REGION)
    try:
        if run(a,s)['status']=='INCOMPLETE_EPOCH_CAP':sys.exit(2)
    finally:s.shutdown();s.server_close()
if __name__=='__main__':main()
