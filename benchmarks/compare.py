#!/usr/bin/env python3
"""Short alpha smoke benchmark; reuse verified historical harness, new output only."""
import json,platform,sqlite3,statistics,subprocess
import run
variants=[('lsm-packed',1,'disjoint'),('sqlite-wal',1,'disjoint'),('lsm-packed',8,'disjoint'),('sqlite-wal',8,'disjoint'),('lsm-packed',8,'mixed'),('sqlite-wal',8,'mixed')]
trials=[]
for rep in range(2):
 for engine,workers,mode in (variants if rep==0 else reversed(variants)):
  r=run.benchmark(engine,4096,workers,32,mode);r['repeat']=rep+1;trials.append(r);print(engine,workers,mode,r['active_ops_s'],flush=True)
result={'php':subprocess.check_output(['php','-n','-r','echo PHP_VERSION;'],text=True),'sqlite':sqlite3.sqlite_version,'platform':platform.platform(),'durability':'SQLite WAL synchronous FULL versus GrugletDB file and directory fsync','note':'KV workload, Python SQLite binding, 2 trials each; final sum and full digest verified, not a general performance claim','trials':trials}
(run.ROOT/'benchmarks/compare.json').write_text(json.dumps(result,indent=2)+'\n')
