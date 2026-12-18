#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Two independent Linux clients, or explicitly labelled local control. Never run on existing DB."""
import argparse,concurrent.futures,json,pathlib,select,shlex,subprocess,sys,uuid
R=pathlib.Path(__file__).resolve().parents[2];sys.path.insert(0,str(R/'tests/storage'));from ledger import verify

def require(ok,message):
    if not ok: raise RuntimeError(message)

def check_mount(info):
    m=info['mount'];o=set(m['options'].split(','));bad={'soft','softerr','softreval','nolock','nocto','ro','local_lock=all','local_lock=flock','local_lock=posix'}
    require(m['fstype'] in ('nfs','nfs4') and 'vers=4.1' in o and 'hard' in o and 'local_lock=none' in o and not o&bad,'unsupported mount: require NFSv4.1 hard, server-side locks and close-to-open')

def main():
    require(__debug__,'do not disable Python assertions: serial replay uses them')
    a=argparse.ArgumentParser(description=__doc__);a.add_argument('--root',required=True,help='existing disposable parent, same absolute path on both clients');a.add_argument('--peer',help='SSH host (key-based auth), same checkout absolute path');a.add_argument('--local-control',action='store_true');a.add_argument('--ops',type=int,default=30);a.add_argument('--timeout',type=int,default=180);a.add_argument('--output',required=True);args=a.parse_args()
    require(bool(args.peer)!=args.local_control,'choose exactly one of --peer or --local-control');require(1<=args.ops<=10000 and args.timeout>=20,'bounds');require(pathlib.Path(args.root).is_absolute() and pathlib.Path(args.root).is_dir(),'root must already exist');require(not args.peer or not args.peer.startswith('-'),'invalid SSH peer')
    run=uuid.uuid4().hex;root=str(pathlib.Path(args.root)/('m115-'+run));result={'schema':1,'run_id':run,'scope':'local_control' if args.local_control else 'two_client_nfs41','status':'FAIL','cases':[],'limitations':['no server power loss','no network partition/reclaim','no EFS service identity attestation','no production qualification'],'scratch':root};procs=[]
    def save(): pathlib.Path(args.output).write_text(json.dumps(result,indent=2)+'\n')
    def start(host,kind,path,*extra):
        cmd=['timeout','--kill-after=5s',str(args.timeout)+'s','python3',str(R/'experimental/tests/nfs_agent.py'),kind,str(path),run,*map(str,extra)]
        if host and args.peer: cmd=['ssh','-o','BatchMode=yes','-o','ConnectTimeout=10','-o','ServerAliveInterval=10','-o','ServerAliveCountMax=2',args.peer,shlex.join(cmd)]
        p=subprocess.Popen(cmd,stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True);procs.append(p);return p
    def finish(p,expected=0):
        out,err=p.communicate(timeout=args.timeout+15);require(p.returncode==expected,f'worker exit {p.returncode}, expected {expected}: {err[-600:]} {out[-600:]}');return out
    def call(host,kind,path,*extra): return json.loads(finish(start(host,kind,path,*extra)))
    def ready(p):
        require(select.select([p.stdout],[],[],args.timeout)[0],'READY timeout');line=p.stdout.readline();require(bool(line),'worker exited before READY');j=json.loads(line);require(j.get('ready') is True,'unexpected readiness');return j
    def release(p): p.stdin.write('GO\n');p.stdin.flush();return json.loads(finish(p))
    def record(name,**details): result['cases'].append(dict(name=name,status='PASS',**details));save();print(name,'PASS',flush=True)
    try:
        info=[call(h,'info',args.root) for h in (0,1)];result['clients']=info;require(info[0]['source_digest']==info[1]['source_digest'],'runtime mismatch');require(info[0]['php']==info[1]['php'],'PHP version mismatch')
        if not args.local_control:
            require(info[0]['boot']!=info[1]['boot'],'same kernel boot identity');[check_mount(i) for i in info]
        record('preflight');call(0,'create',root)
        call(0,'probe',root,'plain','raw-write',run)
        for h,old,new in ((1,run,run+'-b'),(0,run+'-b',run+'-a')):
            p=start(h,'probe',root,'plain','raw-read',old,new);ready(p);call(1-h,'probe',root,'plain','raw-write',new);require(release(p)['ok'],'visibility')
        record('rename_fsync_close_reopen_both_directions')
        for h in (0,1):
            for m in ('exclusive','shared'):
                p=start(h,'probe',root,'plain','raw-hold',m);ready(p)
                for peer_mode in ('exclusive','shared'):
                    r=call(1-h,'probe',root,'plain','raw-try',peer_mode);allow=m==peer_mode=='shared';require(r['acquired']==allow and r['blocked']==(not allow),'cross-client flock mismatch')
                require(release(p)['ok'],'release');require(call(1-h,'probe',root,'plain','raw-try','exclusive')['acquired'],'lock not released')
        record('flock_shared_exclusive_both_directions',checks=12)
        for mode in ('plain','encrypted'):
            db=root+'/kv-'+mode;seed=call(0,'probe',db,mode,'seed')['seed'];p=start(0,'probe',db,mode,'stale');ready(p);call(1,'probe',db,mode,'write','1');require(release(p)['conflict'],'OCC');record(mode+'_stale_writer_conflict')
            p=start(1,'probe',db,mode,'pin');require(ready(p)['old']=='1','pin initial');call(0,'probe',db,mode,'write','2');require(call(0,'probe',db,mode,'compact')['compacted'],'compaction did not run');require(call(0,'probe',db,mode,'gc')['busy'],'GC must be busy');require(release(p)['ok'],'snapshot');require(not call(0,'probe',db,mode,'gc')['busy'],'GC remained busy');record(mode+'_snapshot_gc_exclusion')
            for i,stage in enumerate(('before_head_rename','after_head_rename','after_group_publish')):
                key='crash-'+str(i);lines=finish(start(i%2,'probe',db,mode,'crash',stage,key),137).splitlines();tx,hit=map(json.loads,lines);require(hit['reached']==stage,'crash stage');h=1-i%2;r=call(h,'probe',db,mode,'status',tx['tx']);expected='committed' if i else 'not_found';require(r['status']==expected or (i==0 and r['status']=='unknown'),'reconcile');v=call(h,'probe',db,mode,'verify',seed);require(v['integrity'] and v['historical']=={'a':'0','b':'0'} and v['rows']['a']=='2' and v['rows']['b']=='0' and v['rows'].get(key)==('visible' if i else None),'crash visibility');record(mode+'_sigkill_'+stage,transaction_status=r['status'])
            ledger=root+'/ledger-'+mode;call(0,'ledger',ledger,mode,'seed');gate=root+'/gate-'+mode
            workers=[start(w%2,'ledger',ledger,mode,'worker',w,args.ops,gate) for w in range(4)]
            for p in workers:
                require(select.select([p.stdout],[],[],args.timeout)[0] and p.stdout.readline().strip()=='READY','ledger worker not ready')
            pathlib.Path(gate).touch(exist_ok=False)
            with concurrent.futures.ThreadPoolExecutor(max_workers=5) as pool:
                futures=[pool.submit(finish,p) for p in workers];reader=pool.submit(call,1,'probe',ledger,mode,'ledger-snapshot');observed=reader.result();verify(observed);outputs=[f.result() for f in futures]
            acks={};conflicts=0
            for output in outputs:
                rows=[json.loads(l) for l in output.splitlines()];require(len(rows)==args.ops+1 and 'conflicts' in rows[-1],'worker incomplete');conflicts+=rows[-1]['conflicts']
                for row in rows[:-1]:
                    ack=row['ack'];require(ack[0] not in acks,'duplicate ACK');acks[ack[0]]=ack
            require(len(acks)==4*args.ops,'ACK count');require(all(acks[x[0]]==x for x in observed['ledger']),'reader not a valid subset')
            for h in (0,1): require(verify(call(h,'probe',ledger,mode,'ledger-snapshot'),acks)==len(acks),'replay mismatch')
            call(1,'ledger',ledger,mode,'final');require(verify(call(0,'probe',ledger,mode,'ledger-snapshot'),acks)==len(acks),'post-GC replay mismatch');record(mode+'_concurrent_sql_ledger',acks=len(acks),conflicts=conflicts,reader_rows=len(observed['ledger']))
        result['status']='PASS_LOCAL_CONTROL' if args.local_control else 'PASS_TWO_CLIENT_FUNCTIONAL';save()
    except BaseException as e:
        result['error']=type(e).__name__+': '+str(e);save();raise
    finally:
        for p in procs:
            if p.poll() is None:
                try:p.stdin.close()
                except OSError:pass
                p.terminate()
                try:p.wait(timeout=5)
                except subprocess.TimeoutExpired:p.kill();p.wait()
        print('Evidence:',args.output,'Scratch retained:',root,flush=True)
if __name__=='__main__':main()
