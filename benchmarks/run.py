#!/usr/bin/env python3
"""Reproducible small-scale process benchmark. SQLite is Python binding, not PHP."""
import argparse, concurrent.futures, hashlib, json, os, pathlib, platform, signal, sqlite3, subprocess, sys, tempfile, time, math, select
ROOT=pathlib.Path(__file__).resolve().parents[1]
ENGINES=['lsm-packed','lsm-o1','sqlite-wal']
def command(engine,act,path,*args):
 if engine=='sqlite-wal':return [sys.executable,'-S',str(ROOT/'benchmarks/sqlite_worker.py'),act,str(path),*map(str,args)]
 return ['php','-n','-d','memory_limit=128M',str(ROOT/'benchmarks/worker.php'),act,engine,str(path),*map(str,args)]
def invoke(engine,act,path,*args):return json.loads(subprocess.check_output(command(engine,act,path,*args),text=True,timeout=120))
def quantile(a,p):return sorted(a)[max(0,min(len(a)-1,math.ceil(len(a)*p)-1))]
def bytes_used(path):return sum(f.stat().st_size for f in path.rglob('*') if f.is_file()) if path.is_dir() else sum(f.stat().st_size for f in path.parent.glob(path.name+'*') if f.is_file())
def benchmark(engine,n,workers,ops,mode,backup=False,maintenance=False):
 with tempfile.TemporaryDirectory(prefix='grugletdb-bench-') as td:
  base=pathlib.Path(td);path=base/('database.sqlite' if engine=='sqlite-wal' else 'database');barrier=base/'start';seed=invoke(engine,'init',path,n);before=bytes_used(path)
  ps=[subprocess.Popen(command(engine,'worker',path,n,w,workers,ops,mode,barrier),stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True) for w in range(workers)]
  try:
   for p in ps:
    if not select.select([p.stdout],[],[],15)[0]:raise RuntimeError('Worker startup timeout')
    if p.stdout.readline().strip()!='READY':raise RuntimeError('Worker failed before READY')
   start=time.perf_counter();barrier.touch()
   backup_result=None
   with concurrent.futures.ThreadPoolExecutor(max_workers=workers+1) as pool:
    back=pool.submit(invoke,engine,'backup',path,base/'backup') if backup and engine!='sqlite-wal' else None
    futures=[pool.submit(p.communicate,timeout=120) for p in ps]
    data=[]
    for p,f in zip(ps,futures):
     out,err=f.result()
     if p.returncode!=0:raise RuntimeError(err+out)
     data.append(json.loads(out))
    wall=time.perf_counter()-start
    if back:backup_result=back.result()
   verify=invoke(engine,'verify',path,n);writes=sum(d['writes'] for d in data);reads=sum(d['reads'] for d in data);assert verify['sum']==writes,(verify,writes);assert reads+writes==workers*ops
   if mode in ('hot','hot-locked'):assert verify['hot']==writes
   expected=[0]*n
   for w in range(workers):
    for i in range(ops):
     if mode!='mixed' or i%5==0:expected[0 if mode in ('hot','hot-locked') else (w+i*workers)%n]+=1
   digest=hashlib.sha256(''.join(f'r{i:08d}={v}\n' for i,v in enumerate(expected)).encode()).hexdigest()
   assert verify['digest']==digest,(verify['digest'],digest)
   if backup_result:assert 0<=backup_result['sum']<=writes
   lat=[x for d in data for x in d['lat_ms']];result={'engine':engine,'rows':n,'workers':workers,'ops_per_worker':ops,'mode':mode,'writes':writes,'reads':reads,'wall_s':round(wall,4),'ops_s':round(len(lat)/wall,1),'active_ops_s':round(len(lat)/max(d['seconds'] for d in data),1),'p50_ms':round(quantile(lat,.5),3),'p95_ms':round(quantile(lat,.95),3),'p99_ms':round(quantile(lat,.99),3),'conflicts':sum(d['conflicts'] for d in data),'cas_retries':sum(d['cas_retries'] for d in data),'seed_s':round(seed['seconds'],3),'bytes_before':before,'bytes_after':bytes_used(path),'max_php_allocated_bytes':max((d['peak_bytes'] or 0 for d in data)) if engine!='sqlite-wal' else None,'sync_metrics':{k:sum(d.get('sync_metrics',{}).get(k,0) for d in data) for k in ('file_syncs','directory_syncs')} if engine!='sqlite-wal' else None,'group_metrics':{k:sum(d.get('group_metrics',{}).get(k,0) for d in data) for k in ('groups_published','transactions_published','groups_resolved')},'verified':True,'online_backup':backup_result}
   if engine!='sqlite-wal':
    result['io_metrics']={k:sum(d['io_metrics'][k] for d in data) for k in data[0]['io_metrics']}
    result['logical_write_bytes']=sum(d['logical_write_bytes'] for d in data)
    result['temp_write_amplification']=round(result['io_metrics']['temp_bytes_written']/result['logical_write_bytes'],3) if result['logical_write_bytes'] else None
    result['compaction_metrics']={k:(max if k.startswith('max_') else sum)(d['compaction_metrics'][k] for d in data) for k in data[0]['compaction_metrics']}
    result['transaction_metrics']={k:sum(d['transaction_metrics'][k] for d in data) for k in data[0]['transaction_metrics']}
   else:
    result.update(io_metrics=None,logical_write_bytes=None,temp_write_amplification=None,compaction_metrics=None,transaction_metrics=None)
   if maintenance:
    result.update(runs_after=None,gc_deleted=None,gc_bytes=None,gc_ms=None,bytes_after_gc=None)
    if engine in ('lsm-binary','lsm-group','lsm-packed','lsm-o1'):
     cli=['env','GRUGLETDB_ENGINE='+engine,'php','-n',str(ROOT/'bin/grugletdb.php')];result['runs_after']=json.loads(subprocess.check_output(cli+['stats',str(path)],text=True))['runs']
     begin=time.perf_counter();gc=json.loads(subprocess.check_output(cli+['gc',str(path),'8'],text=True));result.update(gc_deleted=gc['deleted'],gc_bytes=gc['bytes'],gc_ms=round((time.perf_counter()-begin)*1000,3),bytes_after_gc=bytes_used(path));assert invoke(engine,'verify',path,n)==verify
   return result
  finally:
   for p in ps:
    if p.poll() is None:p.kill();p.wait()
def crash(engine,stage):
 with tempfile.TemporaryDirectory(prefix='grugletdb-crash-') as td:
  path=pathlib.Path(td)/'db';invoke(engine,'init',path,10)
  p=subprocess.Popen(command(engine,'crash',path,stage),stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
  try:
   assert select.select([p.stdout],[],[],15)[0] and p.stdout.readline().strip()=='READY';os.kill(p.pid,signal.SIGKILL);p.wait(timeout=10)
  finally:
   if p.poll() is None:p.kill();p.wait()
  values=invoke(engine,'get',path);expected=['0','0'] if stage=='before_head_rename' else ['123','456'];assert values==expected,(values,expected)
  return {'engine':engine,'stage':stage,'signal':'SIGKILL','values':values,'passed':True}
def main():
 p=argparse.ArgumentParser();p.add_argument('--output',default=str(ROOT/'benchmarks/results.json'));p.add_argument('--rows',type=int,default=1000);p.add_argument('--ops',type=int,default=30);p.add_argument('--workers',type=int,nargs='+',default=[1,4,8,16]);a=p.parse_args()
 results={'environment':{'platform':platform.platform(),'php':subprocess.check_output(['php','-n','-r','echo PHP_VERSION;'],text=True),'python':platform.python_version(),'sqlite':sqlite3.sqlite_version,'cpu_count':os.cpu_count(),'fs':subprocess.check_output(['df','-T',tempfile.gettempdir()],text=True),'durability':'local file+directory fsync; SQLite WAL synchronous=FULL','note':'single trial per workload; no power failure; SQLite via Python, not PHP'},'benchmarks':[],'crash':[]}
 for e in ENGINES:
  for w in a.workers:
   for mode in ('disjoint','mixed'):
    row=benchmark(e,a.rows,w,a.ops,mode,backup=False);results['benchmarks'].append(row);print(e,w,mode,row['ops_s'],row['p95_ms'],flush=True)
  row=benchmark(e,a.rows,4,a.ops,'hot',backup=e!='sqlite-wal');results['benchmarks'].append(row);print(e,'hot',row['ops_s'],row['p95_ms'],flush=True)
  if e!='sqlite-wal':
   for stage in ('before_head_rename','after_head_rename'):results['crash'].append(crash(e,stage))
  pathlib.Path(a.output).write_text(json.dumps(results,indent=2)+'\n')
if __name__=='__main__':main()
