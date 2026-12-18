#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
import pathlib,subprocess,tempfile,os,json
R=pathlib.Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory(prefix='m115-fault-') as td:
    p=pathlib.Path(td);lib=p/'fault.so';subprocess.run(['cc','-shared','-fPIC','-O2','-Wall','-Wextra','-o',str(lib),str(R/'experimental/tests/nfs_semantics.c'),'-ldl'],check=True)
    results=[]
    for profile in ('plain','encrypted'):
        for mode in ('normal','head','checkpoint','request','request-sync'):
            work=p/(profile+'-'+mode);work.mkdir();env=dict(os.environ,LD_PRELOAD=str(lib),GDB_M115_ARM=str(work/'arm'),GDB_M115_MODE=mode)
            r=subprocess.run(['php','-n',str(R/'experimental/tests/nfs_faults.php'),str(work/'db'),mode,profile],env=env,capture_output=True,text=True,timeout=60)
            if r.returncode or 'PASS' not in r.stdout or 'rejected read-only' in r.stderr: raise RuntimeError(r.stdout+r.stderr)
            if mode in ('head','checkpoint','request') and f'lost rename reply: {mode}' not in r.stderr: raise RuntimeError('fault not injected')
            if mode=='request-sync' and 'request sync EIO' not in r.stderr: raise RuntimeError('fault not injected')
            if mode!='head' and 'request sync observed' not in r.stderr: raise RuntimeError('queue sync not observed')
            results.append(dict(profile=profile,case=mode,status='PASS',trace=r.stderr.splitlines()));print(r.stdout.strip(),flush=True)
    print(json.dumps(dict(status='PASS',scope='local syscall emulation',cases=results)))
