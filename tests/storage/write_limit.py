#!/usr/bin/env python3
"""Real OS-induced EFBIG/short-write failure, not a disk-full simulation."""
import tempfile, pathlib, os, sys, subprocess, resource, signal, json
root=pathlib.Path(__file__).resolve().parent
for encrypted in (False,True):
 for engine in ('lsm-binary','lsm-group','lsm-packed'):
  with tempfile.TemporaryDirectory() as td:
   env=os.environ.copy();env.pop('GRUGLETDB_TEST_KEY_FILE',None)
   if encrypted:
    key=pathlib.Path(td)/'key';key.write_bytes(os.urandom(32));env['GRUGLETDB_TEST_KEY_FILE']=str(key)
   cmd=['php','-n',str(root/'write_limit.php'),str(pathlib.Path(td)/'db'),engine]
   head=subprocess.check_output(cmd+['seed'],env=env,text=True).strip()
   def limit():
    resource.setrlimit(resource.RLIMIT_FSIZE,(4096,4096));signal.signal(signal.SIGXFSZ,signal.SIG_IGN)
   p=subprocess.run(cmd+['fault'],env=env,preexec_fn=limit,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True,timeout=10)
   assert p.returncode==0,(p.returncode,p.stdout,p.stderr)
   # PHP may print fwrite warnings in stdout; take the last JSON line.
   # Group engines report every failure during publication as UnknownCommit, even before HEAD moves.
   expected='GrugletDB\\StorageError' if engine=='lsm-binary' else 'GrugletDB\\UnknownCommit'
   result=json.loads(p.stdout.strip().splitlines()[-1]);assert result['type']==expected,result
   assert subprocess.check_output(cmd+['verify'],env=env,text=True).strip()==head
   print(engine,'encrypted' if encrypted else 'plain','PASS',result,flush=True)
