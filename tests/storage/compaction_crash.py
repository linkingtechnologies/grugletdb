#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
import pathlib,subprocess,tempfile,json
import sys as _sys, pathlib as _pathlib; _sys.path.insert(0, str(_pathlib.Path(__file__).resolve().parents[1]))
from portable import line, KILLED
R=pathlib.Path(__file__).resolve().parent
n=0
for mode in ('plain','encrypted'):
 for stage,expected in [('before_object_batch_sync',8),('after_object_batch_sync',8),
                        ('before_object_batch_sync:2',8),('after_object_batch_sync:2',8),
                        ('before_head_rename',8),('after_head_rename',4)]:
  with tempfile.TemporaryDirectory() as d:
   cmd=lambda act,*x:['php','-n',str(R/'compaction_crash.php'),d,mode,act,*x]
   seed=json.loads(subprocess.check_output(cmd('seed'),text=True,timeout=30));p=subprocess.Popen(cmd('crash',stage),stdout=subprocess.PIPE,stderr=subprocess.STDOUT,text=True)
   try:
    assert line(p,15)=='READY',stage
    p.kill();assert p.wait(timeout=10)==KILLED
    r=json.loads(subprocess.check_output(cmd('verify',seed['seed']),text=True,timeout=30));assert r['ok'] and r['runs']==expected and (r['head']==seed['head'])==(expected==8),r;n+=1;print(mode,stage,'PASS',r,flush=True)
   finally:
    if p.poll() is None:p.kill();p.wait()
print(f'TOTAL {n} actual SIGKILL PASS')

# Resume a staged merge only after an independent writer has published.
for mode in ('plain','encrypted'):
 with tempfile.TemporaryDirectory() as d:
  cmd=lambda act,*x:['php','-n',str(R/'compaction_crash.php'),d,mode,act,*x]
  seed=json.loads(subprocess.check_output(cmd('seed'),text=True,timeout=30))
  gate=pathlib.Path(d)/'resume-test'
  p=subprocess.Popen(cmd('rebase','after_object_batch_sync',str(gate)),stdout=subprocess.PIPE,stderr=subprocess.STDOUT,text=True)
  try:
   assert line(p,15)=='READY',mode
   writer=json.loads(subprocess.check_output(cmd('writer'),text=True,timeout=30))
   assert writer['head']!=seed['head'],writer
   gate.touch()
   out,_=p.communicate(timeout=30);assert p.returncode==0,out
   merged=json.loads(out);assert merged['head']!=writer['head'] and merged['runs']==5,merged
   result=json.loads(subprocess.check_output(cmd('verify-rebase',seed['seed'],writer['id']),text=True,timeout=30))
   assert result['ok'],result
   print(mode,'concurrent compaction rebase PASS',flush=True)
  finally:
   if p.poll() is None:p.kill();p.wait()
