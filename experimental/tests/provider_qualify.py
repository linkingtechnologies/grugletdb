#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Concurrent independent PHP processes against an explicitly authorized test bucket.
No deletions, no credential output, no claim of independent hosts or durable service.
"""
import argparse,json,os,pathlib,secrets,select,subprocess,time
ROOT=pathlib.Path(__file__).resolve().parents[2]
def run(output,workers=4,ops=8,timeout=120):
    if os.environ.get('GRUGLETDB_S3_SMOKE_CONFIRM')!='yes':raise RuntimeError('Dedicated disposable test bucket authorization required')
    root=os.environ['GRUGLETDB_S3_TEST_ROOT'];prefix=root+'/m116-'+secrets.token_hex(12)
    report={'status':'FAIL','scope':'loopback-control' if os.environ.get('GRUGLETDB_S3_LOOPBACK_HTTP')=='yes' else 'endpoint-single-host-functional','prefix':prefix,'workers':workers,'ops':ops,'cases':[]}
    output=pathlib.Path(output)
    def save():output.write_text(json.dumps(report,indent=2)+'\n')
    save();print('Test prefix:',prefix,flush=True)
    def cmd(*a):return ['php','-n',str(ROOT/'experimental/tests/provider_client.php'),*map(str,a)]
    def one(*a):
        p=subprocess.run(cmd(*a),capture_output=True,text=True,timeout=timeout)
        if p.returncode:raise RuntimeError('Client failed: '+str(a[0])+' '+p.stderr.strip())
        return json.loads(p.stdout)
    def parallel(args):
        ps=[]
        try:
            for a in args:ps.append(subprocess.Popen(cmd(*a),stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True))
            deadline=time.monotonic()+timeout
            for p in ps:
                if not select.select([p.stdout],[],[],max(0,deadline-time.monotonic()))[0] or p.stdout.readline().strip()!='READY':raise RuntimeError('Client barrier failed')
            for p in ps:p.stdin.write('GO\n');p.stdin.flush()
            results=[]
            for p in ps:
                o,e=p.communicate(timeout=max(0.1,deadline-time.monotonic()));
                if p.returncode:raise RuntimeError('Concurrent client failed: '+e.strip())
                results.append(json.loads(o))
            return results
        finally:
            for p in ps:
                if p.poll() is None:p.kill();p.wait()
    def record(case,**kw):report['cases'].append(dict(case=case,**kw));save();print('PASS',case,flush=True)
    try:
        one('preflight',prefix);record('missing-key-404')
        for action in ('create-race','replace-race'):
            rr=parallel([(action,prefix,f'{action}-{i}') for i in range(workers)])
            wins=[r for r in rr if r['status']==200]
            if len(wins)!=1 or one('read-probe',prefix)['body']!=wins[0]['id']:raise RuntimeError('Conditional race violated')
            record(action,results=rr)
        for protocol in ('direct','queue'):
            for mode in ('plain','encrypted'):
                p=prefix+'/'+protocol+'-'+mode;one('init',p,mode,protocol);start=time.monotonic()
                rr=parallel([('worker',p,mode,protocol,w,ops) for w in range(workers)])
                if sorted(x for r in rr for x in r['acks'])!=list(range(1,workers*ops+1)):raise RuntimeError('ACK mismatch')
                v=one('verify',p,mode,protocol,workers*ops)
                record(protocol+'-'+mode,acks=workers*ops,seconds=round(time.monotonic()-start,3),writers=rr,verification=v)
        report['status']='PASS_LOOPBACK_CONTROL' if report['scope']=='loopback-control' else 'PASS_ENDPOINT_SINGLE_HOST_FUNCTIONAL';save()
    except BaseException:save();raise
    return report
if __name__=='__main__':
    p=argparse.ArgumentParser(description=__doc__);p.add_argument('--output',required=True);p.add_argument('--workers',type=int,default=4,choices=range(2,9));p.add_argument('--ops',type=int,default=8,choices=range(1,101));p.add_argument('--timeout',type=int,default=120);a=p.parse_args();run(a.output,a.workers,a.ops,a.timeout)
