#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
import pathlib,subprocess,tempfile,time
import sys as _sys, pathlib as _pathlib; _sys.path.insert(0, str(_pathlib.Path(__file__).resolve().parents[1]))
from portable import line
R=pathlib.Path(__file__).resolve().parent
n=0
for mode in ('plain','encrypted'):
 with tempfile.TemporaryDirectory() as d:
  ps=[]
  def start(a):
   p=subprocess.Popen(['php','-n',str(R/'lock_worker.php'),d,mode,a],stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.STDOUT,text=True);ps.append(p);return p
  def read(p,expected):
   global n
   assert line(p,10)==expected,expected;n+=1
  def finished(a,e):
   p=start(a);read(p,e);assert p.wait(timeout=10)==0
  try:
   finished('seed','SEEDED');p=start('hold');read(p,'LOCKED');q=start('reverse');r=start('single');time.sleep(.15);assert q.poll() is None and r.poll() is None;n+=1
   p.kill();p.wait();read(q,'ACQUIRED');read(r,'ACQUIRED');assert q.wait(timeout=10)==r.wait(timeout=10)==0
   p=start('occ');read(p,'READ');finished('rogue','WRITTEN');p.stdin.write('GO\n');p.stdin.flush();read(p,'CONFLICT');assert p.wait(timeout=10)==0;finished('verify','VERIFIED')
   print(mode,'kill releases locks, reversed keys and noncooperative OCC PASS',flush=True)
  finally:
   for p in ps:
    if p.poll() is None:p.kill();p.wait()
print(f'TOTAL {n} PASS')
