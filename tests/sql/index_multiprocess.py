import pathlib,subprocess,tempfile,json,os
import sys as _sys, pathlib as _pathlib; _sys.path.insert(0, str(_pathlib.Path(__file__).resolve().parents[1]))
from portable import line
root=pathlib.Path(__file__).resolve().parents[2]
results=[]
for mode in ('unique','phantom','disjoint'):
 for trial in range(3):
  with tempfile.TemporaryDirectory() as tmp:
   db=str(pathlib.Path(tmp)/'db');gate=pathlib.Path(tmp)/'go';cmd=['php','-n',str(root/'tests/sql/index_worker.php'),db]
   subprocess.run(cmd+['init'],check=True,capture_output=True)
   ps=[subprocess.Popen(cmd+[mode,role,str(gate)],stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True) for role in ('a','b')]
   try:
    for p in ps:assert line(p,10)=='READY'
    gate.touch();out=[]
    for p in ps:
     s,e=p.communicate(timeout=15);assert p.returncode==0 and not e,(s,e);out.append(s.strip())
    rows=json.loads(subprocess.check_output(cmd+['read'],text=True))
    if mode=='unique':assert sorted(out)==['conflict','ok'] and sum(r[1]=='same' for r in rows)==1,(out,rows)
    if mode=='phantom':
     assert out[1]=='ok' and out[0] in ('ok','conflict'),(out,rows) # reader first is a valid serialization
     assert [2,'two',2] in rows and rows[-1][2]==(100 if out[0]=='ok' else 10),(out,rows)
    if mode=='disjoint':assert out==['ok','ok'] and rows==[[1,'one',100],[10,'ten',101]],(out,rows)
    results.append(dict(mode=mode,trial=trial+1,outcomes=out,rows=rows,verified=True))
   finally:
    for p in ps:
     if p.poll() is None:p.kill();p.wait()
print(json.dumps(results,indent=2))
