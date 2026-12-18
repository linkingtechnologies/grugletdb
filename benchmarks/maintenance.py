#!/usr/bin/env python3
"""Short repeatable benchmark: same implementation, compaction off/on, plus SQLite reference."""
import argparse, csv, json, os, pathlib, platform, sqlite3, subprocess, tempfile, time
from run import benchmark, ROOT
p=argparse.ArgumentParser();p.add_argument('--ops',type=int,default=30);p.add_argument('--rows',type=int,default=1000);p.add_argument('--workers',type=int,nargs='+',default=[1,4,16]);p.add_argument('--repeat',type=int,default=3);p.add_argument('--output-dir',type=pathlib.Path,default=ROOT/'benchmarks');a=p.parse_args()
if min(a.rows,a.ops,a.repeat,*a.workers)<1: p.error('positive sizes required')
a.output_dir.mkdir(parents=True,exist_ok=True)
results=[]
for rep in range(a.repeat):
 for w in a.workers:
  for mode in ('disjoint','mixed'):
   profiles=[('lsm-group',0),('lsm-group',32),('lsm-o1',0),('lsm-o1',32),('sqlite-wal',0)]
   # Rotate order across trials to reduce systematic warm-up bias.
   for e,t in profiles[rep%len(profiles):]+profiles[:rep%len(profiles)]:
    os.environ['GRUGLETDB_COMPACT_THRESHOLD']=str(t)
    row=benchmark(e,a.rows,w,a.ops,mode,maintenance=True);row.update(threshold=t,trial=rep+1);results.append(row)
    print(e,t,w,mode,row['ops_s'],row['p95_ms'],flush=True)
    (a.output_dir/'maintenance.json').write_text(json.dumps({'php':subprocess.check_output(['php','-n','-r','echo PHP_VERSION;'],text=True),'sqlite':sqlite3.sqlite_version,'platform':platform.platform(),'cpu_count':os.cpu_count(),'fs':subprocess.check_output(['df','-T',tempfile.gettempdir()],text=True),'note':'SQLite via Python; short trials; file and directory fsync / SQLite FULL; no GC during timed runs; post-run GC retains 8 manifests; active_ops_s excludes worker shutdown, ops_s includes it; per-key digest verification','results':results},indent=2)+'\n')
    with (a.output_dir/'maintenance.csv').open('w',newline='') as f:
     writer=csv.DictWriter(f,fieldnames=list(results[0]));writer.writeheader();writer.writerows(results)
