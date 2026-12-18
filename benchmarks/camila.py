#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Collect comparable samples, fail closed on result differences, no speculative speed gate."""
import argparse
import json
import math
from pathlib import Path
import platform
import statistics
import subprocess
import tempfile

HERE=Path(__file__).resolve().parent
def percentile(xs,p):
    return sorted(xs)[max(0,math.ceil(p*len(xs))-1)]

def summary(xs):
    if not xs or any(not math.isfinite(x) or x<0 for x in xs):
        raise ValueError('invalid timings')
    return {'samples':len(xs),'p50_ms':statistics.median(xs),'p95_ms':percentile(xs,.95),
            'p99_ms':percentile(xs,.99),'ops_per_second':1000*len(xs)/max(sum(xs),1e-9)}

def main():
    p=argparse.ArgumentParser()
    p.add_argument('--adodb',required=True)
    p.add_argument('--rows',nargs='+',type=int,default=[1000,10000])
    p.add_argument('--repeat',type=int,default=30)
    p.add_argument('--report',type=Path,required=True)
    p.add_argument('--commit',required=True)
    args=p.parse_args()
    report={'schema':1,'commit':args.commit,'platform':platform.platform(),'status':'INCOMPLETE','runs':[]}
    def save():
        args.report.parent.mkdir(parents=True,exist_ok=True)
        tmp=args.report.with_suffix('.tmp')
        tmp.write_text(json.dumps(report,indent=2)+'\n')
        tmp.replace(args.report)
    save()
    for n in args.rows:
        for layer in ('native','adodb'):
            reference=None
            for backend in ('sqlite','gruglet','o1'):
                with tempfile.TemporaryDirectory(prefix='gdb-bench-') as tmp:
                    job={'rows':n,'repeat':args.repeat,'backend':backend,'layer':layer,'dir':tmp,'adodb':str(Path(args.adodb).resolve())}
                    proc=subprocess.run(['php',str(HERE/'camila_worker.php')],input=json.dumps(job),text=True,capture_output=True,timeout=900)
                    if proc.returncode:
                        raise RuntimeError(proc.stderr[-4000:]+proc.stdout[-4000:])
                    data=json.loads(proc.stdout)
                    data['disk_bytes']=sum(f.stat().st_size for f in Path(tmp).rglob('*') if f.is_file())
                values={k:v['result'] for k,v in data['cases'].items()}
                if reference is None: reference=values
                elif json.dumps(values,sort_keys=True)!=json.dumps(reference,sort_keys=True):
                    raise RuntimeError(f'{n}/{layer}: result mismatch')
                for k,v in data['cases'].items():
                    v['summary']=summary(v['ms'])
                    del v['result']
                report['runs'].append(data)
                save()
                print(f'{n} {layer} {backend}: '+json.dumps({k:round(v['summary']['p95_ms'],3) for k,v in data['cases'].items()}),flush=True)
    report['status']='PASS'
    save()

if __name__=='__main__':
    main()
