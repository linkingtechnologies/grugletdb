#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
import json,os,pathlib,subprocess,tempfile
R=pathlib.Path(__file__).resolve().parents[2];results=[]
with tempfile.TemporaryDirectory() as td:
 p=pathlib.Path(td);lib=p/'kill.so';subprocess.run(['cc','-shared','-fPIC','-O2','-Wall','-Wextra','-o',str(lib),str(R/'tests/storage/direct_commit_kill_io.c'),'-ldl'],check=True);env=dict(os.environ,LD_PRELOAD=str(lib));env.pop('GRUGLET_IO_TRACE',None)
 for mode in ('plain','encrypted'):
  for i,(op,nth) in enumerate([('',1)]+[('fsync',i) for i in range(1,7)]+[('rename',1)]):
   db=p/f'{mode}-{i}';trace=p/f'{mode}-{i}.trace';cmd=['php','-n',str(R/'tests/storage/direct_commit_crash.php'),str(db),mode];assert subprocess.check_output(cmd+['seed'],text=True).strip()=='READY';cp=subprocess.run(cmd+['write',str(trace),op,str(db/'HEAD') if op=='rename' else '*',str(nth)],env=env,text=True,capture_output=True,timeout=30);tid=cp.stdout.splitlines()[0];assert len(tid)==32;events=trace.read_text().splitlines();assert not list((db/'group').glob('*'))
   if op:assert cp.returncode==-9 and sum(x.endswith('\tKILL') for x in events)==1,(cp.returncode,cp.stdout,cp.stderr,events)
   else:assert cp.returncode==0 and json.loads(cp.stdout.splitlines()[1])==dict(direct=1,queued=0) and sum(x.startswith('fsync\t') for x in events)==6,events
   data=json.loads(subprocess.check_output(cmd+['verify',tid],text=True,timeout=30));assert data['ok'] and data['v'] in (['old','old'],['new','new']) and data['c']==(data['v']==['new','new']),data;assert data['c']==(not op or (op=='fsync' and nth==6)),data;results.append(dict(mode=mode,op=op,nth=nth,result=data,signal='SIGKILL' if op else None,events=[x.replace(str(p),'$TEST') for x in events]));print(mode,op or 'control',nth,'PASS',data,flush=True)
print('TOTAL',len(results),'PASS (14 actual SIGKILL, 2 controls)')
