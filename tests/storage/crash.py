#!/usr/bin/env python3
"""Seeded randomized order of actual SIGKILLs at known commit boundaries. Not power-loss testing."""
import collections,json,os,pathlib,random,subprocess,tempfile,time
import sys as _sys, pathlib as _pathlib; _sys.path.insert(0, str(_pathlib.Path(__file__).resolve().parents[1]))
from portable import line as next_line, KILLED
root=pathlib.Path(__file__).resolve().parent
def read_line(proc,timeout=10):
 x=next_line(proc,timeout);assert x is not None, 'worker timeout'
 assert x,'unexpected EOF';return x
stages=['before_object_batch_sync','after_object_batch_sync','before_head_rename','after_head_rename','after_group_publish','after_ack']*4
rng=random.Random(9217);rng.shuffle(stages);results=[]
for mode in ('plain','encrypted'):
 with tempfile.TemporaryDirectory(prefix='m9f-crash-') as td:
  p=pathlib.Path(td);env=dict(os.environ);env.pop('GRUGLETDB_TEST_KEY_FILE',None)
  if mode=='encrypted':(p/'key').write_bytes(os.urandom(32));env['GRUGLETDB_TEST_KEY_FILE']=str(p/'key')
  base=['php','-n',str(root/'crash.php'),str(p/'db')];expected={};ids=[];cases=[]
  for i,stage in enumerate(stages):
   proc=subprocess.Popen(base+['write',str(i),stage],env=env,stdout=subprocess.PIPE,stderr=subprocess.PIPE,bufsize=0)
   try:
    tid=read_line(proc);assert len(tid)==32,tid
    line=read_line(proc);assert line==('ACK' if stage=='after_ack' else 'PAUSED'),(stage,line)
    proc.kill();proc.wait(timeout=10);assert proc.returncode==KILLED
   finally:
    if proc.poll() is None:proc.kill();proc.wait()
   present=stage in ('after_head_rename','after_group_publish','after_ack')
   if present:expected[f'a{i:06d}']=f'value-{i}';expected[f'b{i:06d}']=chr(65+i%26)*256;ids.append(tid)
   data=json.loads(subprocess.check_output(base+['verify'],env=env,text=True,timeout=10));assert data['rows']==expected or (not expected and data['rows']==[]),(stage,data['rows'],expected);assert collections.Counter(data['ids'])==collections.Counter(ids);assert data['integrity']['ok']
   cases.append(dict(step=i,phase=stage,transaction_id=tid,committed=present,acknowledged=stage=='after_ack'));print(mode,i,stage,'PASS',flush=True)
  results.append(dict(mode=mode,seed=9217,cases=cases,acknowledged=sum(x['acknowledged'] for x in cases),committed=len(ids),keys=len(expected)))
