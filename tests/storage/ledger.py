#!/usr/bin/env python3
"""Concurrent SQL transfer workload. Independent version-DAG serial replay and exact ACK reconciliation."""
import argparse, concurrent.futures, json, os, pathlib, select, subprocess, tempfile, time, collections, heapq
ROOT=pathlib.Path(__file__).resolve().parent

def verify(data, expected=None):
    events={r[0]:r for r in data['ledger']}; assert len(events)==len(data['ledger'])
    if expected is not None: assert events==expected, 'ACK mismatch'
    per=collections.defaultdict(dict); edges=collections.defaultdict(set); indeg={i:0 for i in events}
    for i,a,b,v,sb,bb,sv,bv in events.values():
        assert a!=b and v>0 and sv>=0 and bv>=0 and sv not in per[a] and bv not in per[b]
        per[a][sv]=i;per[b][bv]=i
    for account,versions in per.items():
        assert sorted(versions)==list(range(len(versions))), (account,'version gap')
        for k in range(1,len(versions)):
            a,b=versions[k-1],versions[k]
            if b not in edges[a]: edges[a].add(b);indeg[b]+=1
    ready=[i for i,n in indeg.items() if not n];heapq.heapify(ready);state=[[100000,0] for _ in range(32)];n=0
    while ready:
        i=heapq.heappop(ready);_,a,b,v,sb,bb,sv,bv=events[i];assert state[a]==[sb,sv] and state[b]==[bb,bv],('read mismatch',i,state[a],state[b]);state[a]=[sb-v,sv+1];state[b]=[bb+v,bv+1];assert state[a][0]>=0;n+=1
        for x in edges[i]:
            indeg[x]-=1
            if not indeg[x]:heapq.heappush(ready,x)
    assert n==len(events),'serialization cycle';assert data['accounts']==[[i,*x] for i,x in enumerate(state)]
    assert data['integrity']['ok'] and data['integrity']['rows']==32+n and data['integrity']['index_entries']==2*n
    return n

def run(mode,workers,ops):
    with tempfile.TemporaryDirectory(prefix='m9f-ledger-') as td:
        p=pathlib.Path(td);env=os.environ.copy();env.pop('GRUGLETDB_TEST_KEY_FILE',None)
        if mode=='encrypted':(p/'key').write_bytes(os.urandom(32));(p/'key').chmod(0o600);env['GRUGLETDB_TEST_KEY_FILE']=str(p/'key')
        def cmd(action,path,*args):return ['php','-n',str(ROOT/'ledger_worker.php'),action,str(path),'lsm-packed',*map(str,args)]
        def call(action,path,*args):return json.loads(subprocess.check_output(cmd(action,path,*args),env=env,text=True,timeout=180))
        db=p/'db';call('seed',db);gate=p/'go';ps=[];backups=[];logs=[]
        try:
            for w in range(workers):
                f=(p/f'w{w}.log').open('w+');logs.append(f);ps.append(subprocess.Popen(cmd('worker',db,w,ops,gate),env=env,stdout=f,stderr=subprocess.STDOUT))
            limit=time.monotonic()+15
            while not all((p/f'w{w}.log').read_text().startswith('READY\n') for w in range(workers)):
                assert time.monotonic()<limit;time.sleep(.02)
            start=time.monotonic();gate.touch()
            for k in range(3):
                time.sleep(.15);active=sum(x.poll() is None for x in ps);before=sum((p/f'w{w}.log').read_bytes().count(b'\n{\"ack\":') for w in range(workers));r=call('backup',db,p/'archive',p/f'restore{k}');after=sum((p/f'w{w}.log').read_bytes().count(b'\n{\"ack\":') for w in range(workers));r.update(active_workers_at_start=active,ack_observed_during_capture_and_restore=after-before);backups.append(r)
            for x in ps:assert x.wait(timeout=180)==0,[(p/f'w{w}.log').read_text()[-2000:] for w in range(workers)]
            wall=time.monotonic()-start;acks={};conflicts=0
            for w in range(workers):
                lines=(p/f'w{w}.log').read_text().splitlines();assert lines[0]=='READY'
                for l in lines[1:]:
                    r=json.loads(l)
                    if 'ack' in r: row=r['ack'];assert row[0] not in acks;acks[row[0]]=row
                    else:conflicts+=r['conflicts']
            assert len(acks)==workers*ops
            final=call('snapshot',db);verify(final,acks)
            for k,r in enumerate(backups):
                data=call('snapshot',p/f'restore{k}');r['verified_events']=verify(data);assert all(acks[x[0]]==x for x in data['ledger']);assert r['active_workers_at_start']>0
            assert any(r['ack_observed_during_capture_and_restore']>0 for r in backups)
            finalbackup=call('backup',db,p/'archive',p/'restore-final');verify(call('snapshot',p/'restore-final'),acks)
            gc=call('final',db);verify(call('snapshot',db),acks)
            return dict(mode=mode,workers=workers,ops_per_worker=ops,acknowledged=len(acks),conflicts=conflicts,elapsed_s=round(wall,3),online_backups=backups,final_backup=finalbackup,gc=gc,serial_replay=True,integrity=True)
        finally:
            for x in ps:
                if x.poll() is None:x.kill();x.wait()
            for f in logs:f.close()
if __name__=='__main__':
    ap=argparse.ArgumentParser();ap.add_argument('--ops',type=int,default=80);ap.add_argument('--workers',type=int,default=8);ap.add_argument('--output');a=ap.parse_args();rows=[]
    for mode in ('plain','encrypted'):
        r=run(mode,a.workers,a.ops);rows.append(r);print(json.dumps(r),flush=True);a.output and pathlib.Path(a.output).write_text(json.dumps(rows,indent=2)+'\n')
