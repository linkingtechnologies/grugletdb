#!/usr/bin/env python3
import json, pathlib, subprocess, tempfile, time, sys, os
import sys as _sys, pathlib as _pathlib; _sys.path.insert(0, str(_pathlib.Path(__file__).resolve().parents[1]))
from portable import line as read
sys.path.insert(0,str(pathlib.Path(__file__).resolve().parents[2]/'benchmarks'))
from run import ROOT, invoke

def line(p):
 x=read(p,10);assert x is not None, 'timeout'
 assert x, 'empty output';return x

engine=os.getenv('GRUGLETDB_TEST_ENGINE','lsm-group')
def scenario(stage,same=False):
 with tempfile.TemporaryDirectory() as td:
  path=pathlib.Path(td)/'db';go=pathlib.Path(td)/'go';invoke(engine if engine=='lsm-o1' else 'lsm-binary','init',path,10)
  def start(key,s):return subprocess.Popen(['php','-n',str(ROOT/'tests/storage/group_worker.php'),str(path),key,s,str(go)],stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True,bufsize=1)
  # read exact line with plain blocking (first outputs may arrive in the same buffered read)
  p=start('r00000000',stage);q=None
  try:
   pid=line(p);assert p.stdout.readline().strip()=='COLLECT';q=start('r00000000' if same else 'r00000001','none');qid=line(q)
   limit=time.monotonic()+10
   while len(list((path/'group').glob('request-*')))<2:
    assert time.monotonic()<limit;time.sleep(.001)
   if os.getenv('GRUGLETDB_TEST_KEY_FILE'):
    for request in (path/'group').glob('request-*'):
     raw=request.read_bytes();assert raw.startswith(b'GDE1') and b'"writes"' not in raw and b'r000000' not in raw
   go.touch();b=None
   if stage=='after_group_notify':
    # The leader stops while it still holds the queue gate: a writer it has served must finish without that gate.
    assert line(p)=='PAUSED';b=json.loads(line(q));q.wait(timeout=10);p.kill();p.wait(timeout=10)
   elif stage!='never':
    assert line(p)=='PAUSED';p.kill();p.wait(timeout=10)
   else:
    a=json.loads(line(p));p.wait(timeout=10);assert a['status'] in ('ok','conflict')
   if b is None:b=json.loads(line(q));q.wait(timeout=10)
   assert q.returncode==0
   vals=invoke(engine,'get',path)
   if stage in ('before_head_rename','before_object_batch_sync','after_object_batch_sync'):assert vals==['0','1'] and b['status']=='ok', (vals,b)
   elif same:assert vals==['1','0'] and sorted([a['status'],b['status']])==['conflict','ok'],(vals,a,b)
   else:
    assert vals==['1','1'] and b['status']=='ok' and b['committed'],(vals,b)
    if stage=='never':assert a['head']==b['head']
   # Every surviving accepted transaction ID appears exactly once in the manifest history.
   ids=invoke(engine,'history',path)
   assert ids.count(qid)==(1 if b['status']=='ok' else 0),ids
   assert ids.count(pid)==(0 if stage in ('before_head_rename','before_object_batch_sync','after_object_batch_sync') or (same and a['status']=='conflict') else 1),ids
   print(stage,'same-key' if same else 'independent keys','PASS',vals,b['status'],flush=True)
  finally:
   for x in (p,q):
    if x is not None and x.poll() is None:x.kill();x.wait()
for stage in ('before_head_rename','after_head_rename','after_group_publish','after_group_notify','never','before_object_batch_sync','after_object_batch_sync'):scenario(stage)
scenario('never',True)
