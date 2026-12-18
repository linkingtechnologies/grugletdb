#!/usr/bin/env python3
import json, pathlib, subprocess, tempfile, time, math, sys
import sys as _sys, pathlib as _pathlib; _sys.path.insert(0, str(_pathlib.Path(__file__).resolve().parents[1]))
from portable import line
ROOT=pathlib.Path(__file__).resolve().parents[2]

def run(n,ops,mode):
    with tempfile.TemporaryDirectory(prefix='grugletdb-m5-mp-') as tmp:
        db=pathlib.Path(tmp)/'db';gate=pathlib.Path(tmp)/'gate';cmd=['php','-n',str(ROOT/'tests/sql/multiprocess_worker.php'),str(db)]
        subprocess.run(cmd+['init',str(n)],check=True,capture_output=True,text=True)
        ps=[]
        try:
            for i in range(n):ps.append(subprocess.Popen(cmd+[mode,str(i),str(ops),str(gate)],stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True))
            for p in ps:
                assert line(p,10)=='READY', 'startup timeout'
            start=time.monotonic();gate.touch();out=[]
            for p in ps:
                stdout,stderr=p.communicate(timeout=90);assert p.returncode==0 and not stderr,(p.returncode,stdout,stderr);out.append(json.loads(stdout))
            elapsed=time.monotonic()-start
            rows=json.loads(subprocess.check_output(cmd+['read'],text=True))
            expected=[[i,ops if mode=='independent' else 0] for i in range(1,2*n+1)]+[[10000,n*ops if mode=='hot' else 0]]
            assert rows==expected,(mode,rows,expected)
            lat=sorted(v for w in out for v in w['latency_ms']);tx=n*ops
            return {'mode':mode,'workers':n,'transactions':tx,'row_updates':tx*(2 if mode=='independent' else 1),'conflicts':sum(w['conflicts'] for w in out),'verified':True,'elapsed_s':elapsed,'tx_s':tx/elapsed,'p95_ms':lat[math.ceil(.95*len(lat))-1]}
        finally:
            for p in ps:
                if p.poll() is None:p.kill();p.wait()

if __name__=='__main__':
    results=[run(8,20,'independent'),run(8,20,'hot'),run(16,12,'independent')]
    print(json.dumps(results,indent=2))
