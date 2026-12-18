#!/usr/bin/env python3
import os, json, pathlib, subprocess, tempfile
import sys as _sys, pathlib as _pathlib; _sys.path.insert(0, str(_pathlib.Path(__file__).resolve().parents[1]))
from portable import line, lock as try_lock
ROOT=pathlib.Path(__file__).resolve().parents[2]
for encrypted in (False,True):
 for mode in ('pause-before','pause-after'):
  with tempfile.TemporaryDirectory() as td:
   env=os.environ.copy();env.pop('GRUGLETDB_TEST_KEY_FILE',None)
   if encrypted:
    key=pathlib.Path(td)/'key';key.write_bytes(os.urandom(32));key.chmod(0o600);env['GRUGLETDB_TEST_KEY_FILE']=str(key)
   def cmd(mode,*args):return ['php','-n',str(ROOT/'tests/backup/worker.php'),mode,td,*args]
   def run(mode,*args):return json.loads(subprocess.check_output(cmd(mode,*args),env=env,text=True,timeout=15))
   initial=run('init')['snapshot'];second=run('write','key2','two')['snapshot']
   p=subprocess.Popen(cmd(mode),stdout=subprocess.PIPE,stderr=subprocess.PIPE,env=env,text=True)
   try:
    assert line(p,10)=='READY'
    # Writer completes while source remains protected by the backup reader.
    third=run('write','key3','three')['snapshot']
    compact=run('compact');assert compact['compacted'] and compact['snapshot']!=third,compact
    assert run('source-gc')['busy']
    # A new LocalStore open waits on the archive commit lock; inspect the actual maintenance lock instead.
    with open(pathlib.Path(td)/'archive'/'maintenance.lock','rb') as lock:
     assert not try_lock(lock),'archive lease missing'
    p.kill();p.wait(timeout=10)
    entries=run('entries');assert entries[-1]['snapshot']==(initial if mode=='pause-before' else second),entries
    assert run('verify')['snapshots']==(1 if mode=='pause-before' else 2)
    assert not run('source-gc')['busy']
    inc=run('incremental');assert inc['snapshot']==compact['snapshot'] and inc['new_snapshots']==(3 if mode=='pause-before' else 2)
    assert run('verify')['snapshots']==4
    assert run('restore',second)=={'key1':'one','key2':'two'}
    assert run('restore',initial)=={'key1':'one'}
    assert run('restore',third)=={'key1':'one','key2':'two','key3':'three'}
    assert run('restore')=={'key1':'one','key2':'two','key3':'three'}
    print(('encrypted' if encrypted else 'plain'),mode,'writer completed; GC excluded; SIGKILL; archive recovered; historical restore PASS',flush=True)
   finally:
    if p.poll() is None:p.kill();p.wait()
