#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Synthetic, isolated endpoint tests; never automatically clean up remote prefixes."""
import argparse,json,os,pathlib,re,secrets,select,subprocess,tempfile
ROOT=pathlib.Path(__file__).resolve().parents[2]
def run(output,backend,timeout=180,workers=4,ops=4):
    if not 2<=workers<=8 or not 1<=ops<=100 or timeout<=0:raise ValueError("invalid workload parameters")
    env=os.environ.copy();root=env.get('GRUGLETDB_S3_TEST_ROOT','');endpoint=env.get('GRUGLETDB_S3_ENDPOINT','');region=env.get('AWS_REGION','');bucket=env.get('GRUGLETDB_S3_BUCKET','')
    if env.get('GRUGLETDB_M123_CONFIRM')!='disposable-synthetic-only' or not re.fullmatch(r'[A-Za-z0-9_-]+',root) or not re.fullmatch(r'[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]',bucket):raise ValueError('disposable bucket confirmation/configuration required')
    if backend=='loopback':
        if not re.fullmatch(r'http://127\.0\.0\.1:\d+',endpoint) or env.get('GRUGLETDB_S3_LOOPBACK_HTTP')!='yes':raise ValueError('loopback only')
    elif env.get('GRUGLETDB_S3_LOOPBACK_HTTP')=='yes' or not endpoint.startswith('https://') or not bucket.startswith('grugletdb-m123-'):raise ValueError('HTTPS and grugletdb-m123-* dedicated bucket mandatory')
    if backend=='aws' and (not re.fullmatch(r'[a-z]{2}-[a-z]+-\d+',region) or endpoint!=f'https://s3.{region}.amazonaws.com'):raise ValueError('AWS regional endpoint required')
    if backend=='minio' and ('amazonaws.com' in endpoint or env.get('GRUGLETDB_AWS_ROLE_ARN')):raise ValueError('MinIO endpoint and native credentials required')
    prefix=root+'/m123-'+secrets.token_hex(12);output=pathlib.Path(output)
    report={'status':'FAIL','backend_declared':backend,'scope':'single host, independent PHP processes','prefix':prefix,'workers':workers,'ops_per_worker':ops,'cases':[],'unqualified':['provider identity (operator attestation)','multi-host','network partition','endurance','real STS/KMS']}
    def save():output.write_text(json.dumps(report,indent=2)+'\n')
    def record(label,out):
        report['cases'].append({'case':label,'checks':sum(x.startswith('PASS ') for x in out.splitlines())});save();print('PASS',label,flush=True)
    def cmd(suite,*args):return ['php','-n',str(ROOT/('experimental/tests/s3_probe.php' if suite=='probe' else 'experimental/tests/s3_workload.php' if suite=='v9' else 'experimental/tests/'+{'117f':'gc_online','118':'portable_backup','119':'lifecycle'}.get(suite,'provider')+'_client.php')),*map(str,args)]
    def one(suite,*args):
        p=subprocess.run(cmd(suite,*args),env=env,capture_output=True,text=True,timeout=timeout)
        if p.returncode and backend=='loopback':print(p.stdout,p.stderr,flush=True)
        if p.returncode:raise RuntimeError('client failed: '+suite+' '+str(args[0])+' (inspect privately; exit '+str(p.returncode)+')')
        return p.stdout
    def obj(out):return json.loads(out.strip().splitlines()[-1])
    def start(suite,*args):return subprocess.Popen(cmd(suite,*args),env=env,stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
    save();print('Disposable test prefix:',prefix,flush=True)
    with tempfile.TemporaryDirectory(prefix='m123-') as td:
        t=pathlib.Path(td)
        record('conditional-probe',one('probe',prefix+'/probe'))
        for mode in ('plain','encrypted'):
            p=prefix+'/gc-'+mode
            out=one('117f',p,mode,'init');info=obj(out);plan=t/(mode+'-gc.json');plan.write_text(json.dumps(info));plan.chmod(0o600);record(mode+'-gc-init',out)
            for action in ('prepare','online','sweep'):record(mode+'-gc-'+action,one('117f',p,mode,action,plan))
            held=start('117f',p,mode,'hold',plan)
            try:
                if not select.select([held.stdout],[],[],timeout)[0] or held.stdout.readline().strip()!='READY':raise RuntimeError('hold not ready')
                record(mode+'-gc-finish',one('117f',p,mode,'finish',plan))
                o,e=held.communicate('GO\n',timeout=timeout)
                if held.returncode:raise RuntimeError('held reader/writer failed')
                record(mode+'-gc-hold',o)
            finally:
                if held.poll() is None:held.kill();held.wait()
            record(mode+'-gc-verify',one('117f',p,mode,'verify',plan))
            p=prefix+'/parallel-'+mode
            out=one('117f',p,mode,'init');plan=t/(mode+'-parallel.json');plan.write_text(json.dumps(obj(out)));plan.chmod(0o600);record(mode+'-parallel-init',out)
            record(mode+'-parallel-prepare',one('117f',p,mode,'prepare',plan))
            ps=[];acks=[];retries=0
            try:
                for w in range(workers):ps.append(start('v9',p,mode,'worker',w,ops))
                for proc in ps:
                    if not select.select([proc.stdout],[],[],timeout)[0] or proc.stdout.readline().strip()!='READY':raise RuntimeError('writer not ready')
                for proc in ps:proc.stdin.write('GO\n');proc.stdin.flush()
                record(mode+'-parallel-sweep',one('117f',p,mode,'sweep',plan))
                for proc in ps:
                    o,e=proc.communicate(timeout=timeout)
                    if proc.returncode:raise RuntimeError('concurrent writer failed')
                    r=obj(o);acks+=r['acks'];retries+=r['retries']
                if sorted(acks)!=list(range(100,100+workers*ops)):raise RuntimeError('ACK mismatch')
                report['cases'].append({'case':mode+'-parallel-acks','acks':len(acks),'retries':retries,'checks':0});save();print('PASS '+mode+'-parallel-acks',flush=True)
            finally:
                for proc in ps:
                    if proc.poll() is None:proc.kill();proc.wait()
            record(mode+'-parallel-finish',one('117f',p,mode,'finish',plan))
            v=obj(one('v9',p,mode,'verify',workers,ops));report['cases'].append({'case':mode+'-parallel-verify','checks':0,**v});save();print('PASS '+mode+'-parallel-verify',flush=True)
            source=prefix+'/backup-'+mode;dest=prefix+'/restore-'+mode;arc=t/(mode+'-archive')
            out=one('118','capture',source,'9',mode,arc,2);capture=obj(out);record(mode+'-capture',out)
            record(mode+'-dest-init',one('118','init',dest,'9',mode,arc))
            record(mode+'-restore',one('118','restore',dest,'9',mode,arc))
            record(mode+'-restore-verify',one('118','verify',dest,'9',mode,arc,capture.get('first_tx') or ''))
            p=prefix+'/recovery-'+mode;record(mode+'-recovery-seed',one('119','seed',p,'9',mode));crash=start('119','crash',p,'9',mode)
            try:
                if not select.select([crash.stdout],[],[],timeout)[0]:raise RuntimeError('crash not ready')
                pending=json.loads(crash.stdout.readline());assert pending['ready']
            finally:
                if crash.poll() is None:crash.kill();crash.wait()
            if crash.returncode!=-9:raise RuntimeError('expected SIGKILL')
            recovery=t/(mode+'-recovery.json');out=one('119','plan',p,'9',mode);recovery.write_text(json.dumps(obj(out)));recovery.chmod(0o600);record(mode+'-recovery-plan',out)
            for action in ('guards','apply','reconcile','drain','verify','ack-all'):
                extra=[recovery] if action in ('apply','reconcile') else [pending['id']] if action=='verify' else []
                record(mode+'-recovery-'+action,one('119',action,p,'9',mode,*extra))
    report['status']='PASS_LOOPBACK_CONTROL' if backend=='loopback' else 'PASS_DECLARED_ENDPOINT_SINGLE_HOST_SELECTED';save();return report
if __name__=='__main__':
    p=argparse.ArgumentParser(description=__doc__);p.add_argument('--backend',required=True,choices=['aws','minio','loopback']);p.add_argument('--output',required=True);p.add_argument('--timeout',type=int,default=180);p.add_argument('--workers',type=int,choices=range(2,9),default=4);p.add_argument('--ops',type=int,choices=range(1,101),default=4);a=p.parse_args();run(a.output,a.backend,a.timeout,a.workers,a.ops)
