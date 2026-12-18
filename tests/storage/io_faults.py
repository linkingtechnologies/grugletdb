#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Linux/glibc laboratory: inject EIO at fsync/rename boundaries, never on a real DB.
Adapted testing pattern from SQLite test/ioerr.test ioerr-1, ioerr-2: sweep a
failure through I/O operations and check consistency after each failure.
Not a port of SQLite's pager/VFS or a power-loss simulator.
"""
import argparse,json,os,pathlib,subprocess,tempfile
ROOT=pathlib.Path(__file__).resolve().parents[2]
def run(a):
    report=[];base=pathlib.Path(a.work).resolve() if a.work else None
    if base:base.mkdir(parents=False,exist_ok=False)
    with tempfile.TemporaryDirectory(prefix='gdb-m111-',dir=base) as td:
        p=pathlib.Path(td);lib=p/'fault.so'
        subprocess.run(['cc','-shared','-fPIC','-O2','-Wall','-Wextra','-o',str(lib),str(ROOT/'tests/storage/io_fault.c'),'-ldl'],check=True)
        env=dict(os.environ,LD_PRELOAD=str(lib));env.pop('GRUGLET_IO_TRACE',None)
        counter=0
        def case(runtime,mode,engine,action,op='',nth=1,persist=False):
            nonlocal counter
            counter+=1;work=p/f'case-{counter:04d}';work.mkdir();trace=work/'trace.tsv'
            cp=subprocess.run([a.php,'-n',str(ROOT/'tests/storage/io_fault_worker.php'),str(runtime),str(work),mode,engine,action,str(trace),op,str(nth),str(int(persist))],env=env,text=True,capture_output=True,timeout=30)
            if cp.returncode:raise RuntimeError(f'{action} {op} {nth}: {cp.stdout}\n{cp.stderr}')
            result=json.loads(cp.stdout.splitlines()[-1]);events=[x.split('\t') for x in trace.read_text().splitlines()] if trace.exists() else []
            normalized=[[e[0],e[1].replace(str(work),'$CASE'),e[2]] for e in events]
            item=dict(runtime='baseline' if runtime!=ROOT else 'candidate',mode=mode,engine=engine,action=action,op=op,nth=nth,persistent=persist,result=result,events=normalized)
            report.append(item);return result,events,work
        def require(condition,message):
            if not condition:raise AssertionError(message)
        for mode in ('plain','encrypted'):
            for engine in ('lsm-binary','lsm-packed'):
                for action in ('gc','reconcile','nested','nested-retry','checkpoint-gc','gc-unlink'):
                    r,events,w=case(ROOT,mode,engine,action)
                    if action=='gc':
                        require(r['oldExists'] and r['error'] and r['valid'] and r['reconciled'] and r['retry']['deleted']>0,r)
                        require(events==[['fsync',str(w/'db'),'EIO']],events)
                    elif action=='reconcile':
                        require(r['result'] is None and r['error'] is None and r['reconciled'] and r['valid'],r)
                        require(events==[['fsync',str(w/'db'),'EIO']],events)
                    elif action=='checkpoint-gc':
                        require(r['removalUnknown'] and r['gcError'] and r['oldExists'] and r['valid'] and r['retry']['deleted']>0,r)
                        require(sum(e[2]=='EIO' for e in events)==2 and not any(e[0]=='unlink' for e in events),events)
                    elif action=='nested-retry':
                        require(r['failed'] and not r['markerBefore'] and r['ok'],r)
                        require(['fsync',str(w/'one'),'EIO'] in events and ['fsync',str(w/'one'),'CALL'] in events and ['fsync',str(w),'CALL'] in events,events)
                    elif action=='gc-unlink':
                        require(r['error'] and r['valid'] and r['retry']['deleted']>0,r)
                        require(events[0]==['fsync',str(w/'db'),'CALL'] and any(e[0]=='unlink' and e[2]=='EIO' for e in events),events)
                    else:
                        dirs=[str(w/x) for x in ('one/two/three/db','one/two/three','one/two','one','.')]
                        require(r['ok'] and [x[1] for x in events[:5]]==dirs and all(x[0]=='fsync' and x[2]=='CALL' for x in events[:5]),events[:5])
                    print('PASS',mode,engine,action,flush=True)
                r,events,_=case(ROOT,mode,engine,'sweep')
                require(r['acked'] and r['confirmed'] and r['v']==['new','new'] and r['ok'] and r['recovered'],r)
                calls=sum(e[0]=='fsync' for e in events)
                for op,nth,persist in [('fsync',i,p) for p in (False,True) for i in range(1,calls+1)]+[('rename',1,False)]:
                    r,events,_=case(ROOT,mode,engine,'sweep',op,nth,persist)
                    failures=sum(e[2]=='EIO' for e in events)
                    require(failures>=1 if persist else failures==1,events)
                    require(not r['acked'] and r['error'] and r['ok'] and r['recovered'],r)
                    require(r['v'] in (['old','old'],['new','new']) and r['confirmed']==(r['v']==['new','new']),r)
                    print('PASS',mode,engine,op,nth,'persistent' if persist else 'single','new' if r['confirmed'] else 'old',flush=True)
        if a.baseline:
            old=pathlib.Path(a.baseline).resolve()
            for action in ('gc','reconcile','nested'):
                r,events,w=case(old,'plain','lsm-packed',action)
                if action=='gc':require(not r['oldExists'] and r['error'] and any(e[0]=='unlink' for e in events),r)
                elif action=='reconcile':require(r['result'] is True and not events,r)
                else:require(not any(e[1]==str(w/'one') for e in events),events)
                print('BASELINE reproduced',action,flush=True)
    out=dict(status='PASS',filesystem=a.filesystem,candidate_cases=sum(x['runtime']=='candidate' for x in report),baseline_reproductions=sum(x['runtime']=='baseline' for x in report),cases=report)
    pathlib.Path(a.report).write_text(json.dumps(out,indent=2)+'\n');print('TOTAL',out['candidate_cases'],'candidate cases;',out['baseline_reproductions'],'baseline reproductions PASS')
if __name__=='__main__':
    ap=argparse.ArgumentParser();ap.add_argument('--work');ap.add_argument('--baseline');ap.add_argument('--filesystem',default='unspecified');ap.add_argument('--php',default='php');ap.add_argument('--report',required=True);run(ap.parse_args())
