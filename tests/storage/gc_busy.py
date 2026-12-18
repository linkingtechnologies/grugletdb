#!/usr/bin/env python3
"""Regression: CLI GC must not block opening a store whose commit lock is held."""
import json,os,pathlib,subprocess,tempfile,time
import sys as _sys, pathlib as _pathlib; _sys.path.insert(0, str(_pathlib.Path(__file__).resolve().parents[1]))
from portable import line
root=pathlib.Path(__file__).resolve().parents[2]
checks=0
if os.name=='nt':print('SKIP encrypted store opened through a key file: POSIX file permissions only')
for encrypted in ((False,) if os.name=='nt' else (False,True)):
 for stage in ('before_head_rename','after_head_rename'):
  with tempfile.TemporaryDirectory() as td:
   p=pathlib.Path(td);env=dict(os.environ)
   for name in ('GRUGLETDB_ENGINE','GRUGLETDB_KEY_FILE','GRUGLETDB_KEY_ENVELOPE','GRUGLETDB_KEK_FILE','GRUGLETDB_GCM_BUDGET','GRUGLETDB_TEST_KEY_FILE'):env.pop(name,None)
   if encrypted:
    key=p/'key';key.write_bytes(os.urandom(32));key.chmod(0o600);env.update(GRUGLETDB_TEST_KEY_FILE=str(key),GRUGLETDB_KEY_FILE=str(key))
   db=p/'db';worker=['php','-n',str(root/'benchmarks/worker.php')];subprocess.check_call(worker+['init','lsm-packed',str(db),'10'],env=env,stdout=subprocess.DEVNULL)
   proc=subprocess.Popen(worker+['crash','lsm-packed',str(db),stage],env=env,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
   cli=['php','-n',str(root/'bin/grugletdb.php'),'gc',str(db),'2']
   try:
    assert line(proc,10)=='READY'
    for engine in (None,'lsm-packed'):
     e=env.copy()
     if engine:e['GRUGLETDB_ENGINE']=engine
     start=time.monotonic();res=subprocess.run(cli,env=e,capture_output=True,text=True,timeout=3);elapsed=time.monotonic()-start
     assert res.returncode==2 and json.loads(res.stdout)=={'busy':True,'deleted':0,'bytes':0},(res.returncode,res.stdout,res.stderr);checks+=1
     print('PASS',encrypted,stage,engine or 'auto',f'{elapsed*1000:.1f} ms',flush=True)
   finally:
    if proc.poll() is None:proc.kill();proc.wait()
   res=subprocess.run(cli,env=env,capture_output=True,text=True,timeout=3);assert res.returncode==0 and not json.loads(res.stdout)['busy']
   values=json.loads(subprocess.check_output(worker+['get','lsm-packed',str(db)],env=env,text=True));assert values==(['123','456'] if stage=='after_head_rename' else ['0','0']);checks+=1;print('PASS recovery',encrypted,stage,flush=True)
print('TOTAL',checks,'PASS')
