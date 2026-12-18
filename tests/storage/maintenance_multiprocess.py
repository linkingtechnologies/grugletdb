#!/usr/bin/env python3
import os, json, pathlib, signal, subprocess, tempfile, sys
import sys as _sys, pathlib as _pathlib; _sys.path.insert(0, str(_pathlib.Path(__file__).resolve().parents[1]))
from portable import line
sys.path.insert(0,str(pathlib.Path(__file__).resolve().parents[2]/'benchmarks'))
from run import invoke, command, ROOT

def gc(path):
 p=subprocess.run(['php','-n',str(ROOT/'bin/grugletdb.php'),'gc',str(path),'2'],capture_output=True,text=True,timeout=10)
 assert p.returncode in (0,2),p.stderr
 return json.loads(p.stdout)
engine=os.environ.get('GRUGLETDB_ENGINE','lsm-binary')
for mode in ('reader','writer','backup','backup-destination','compaction','before_head_rename','after_head_rename'):
 with tempfile.TemporaryDirectory() as td:
  path=pathlib.Path(td)/'db';invoke(engine,'init',path,110 if mode=='compaction' else 10)
  args=(command(engine,'crash',path,mode) if 'rename' in mode else ['php','-n',str(ROOT/'tests/storage/maintenance_worker.php'),mode,str(path),str(pathlib.Path(td)/'backup')])
  p=subprocess.Popen(args,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
  try:
   assert line(p,10)=='READY'
   assert gc(path)['busy'],mode
   if mode=='backup-destination':assert gc(pathlib.Path(td)/'backup')['busy'],mode
   # SIGKILL releases the kernel lease, even with no PHP destructor.
   p.kill();p.wait(timeout=10)
   res=gc(path);assert not res['busy'],res
   expect=['123','456'] if mode=='after_head_rename' else ['0','0']
   assert invoke(engine,'get',path)==expect
   if mode=='backup-destination':
    dest=pathlib.Path(td)/'backup';assert not gc(dest)['busy'];assert invoke(engine,'get',dest)==['0','0']
   print(mode,'GC excluded while active; SIGKILL released lease; data verified PASS',json.dumps(res),flush=True)
  finally:
   if p.poll() is None:p.kill();p.wait()
