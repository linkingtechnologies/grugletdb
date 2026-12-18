#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Local release gate. Never contacts an actual storage service.
Run in a disposable checkout copy: historical harnesses write their old report paths.
Optional official ADOdb and upstream archives are external, read-only inputs.
PASS_LOCAL_EXPERIMENTAL does not mean production or cloud qualification.
"""
import argparse
import hashlib
import json
import os
import pathlib
import platform
import shutil
import signal
import sqlite3
import subprocess
import sys
import tempfile
import time

ROOT = pathlib.Path(__file__).resolve().parents[1]


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('--output', type=pathlib.Path, required=True, help='new evidence directory outside source tree')
    p.add_argument('--adodb', type=pathlib.Path, help='official ADOdb adodb.inc.php')
    p.add_argument('--archives', type=pathlib.Path, help='directory containing the six original license archives')
    p.add_argument('--soak-seconds', type=int, default=20, help='per plaintext/encrypted profile; 0 skips')
    p.add_argument('--timeout', type=int, default=300, help='timeout per command, seconds')
    p.add_argument('--skip-benchmark', action='store_true')
    a = p.parse_args()
    if not __debug__ or sys.platform != 'linux' or a.soak_seconds < 0 or a.timeout < 30:
        p.error('requires Linux, Python assertions, nonnegative soak, timeout >= 30')
    out = a.output.resolve()
    if out == ROOT or ROOT in out.parents:
        p.error('output must be outside source tree')
    if a.adodb and not a.adodb.resolve().is_file():
        p.error('ADOdb entry point does not exist')
    if a.archives and not a.archives.resolve().is_dir():
        p.error('archive directory does not exist')
    out.mkdir(mode=0o700, parents=True, exist_ok=False)
    env = {k:v for k,v in os.environ.items() if not k.startswith(('AWS_', 'GRUGLETDB_', 'GDB_', 'M117', 'M118', 'M119'))}
    env['PYTHONDONTWRITEBYTECODE'] = '1'
    manifest = json.loads((ROOT/'RELEASE_MANIFEST.json').read_text())
    results = {'version':(ROOT/'VERSION').read_text().strip(), 'status':'RUNNING',
               'platform':platform.platform(), 'python':platform.python_version(),
               'sqlite':sqlite3.sqlite_version,
               'scope':'local and signed loopback only', 'cases':[],
               'not_qualified':['AWS S3','MinIO','NFS/EFS multi-host','power loss','independent security audit','PHP versions not executed']}
    def save():
        tmp = out/'summary.tmp'; tmp.write_text(json.dumps(results,indent=2)+'\n'); tmp.replace(out/'summary.json')
    def check_inputs():
        bad=[]
        for f in manifest['files']:
            path=ROOT/f['path']
            if not path.is_file() or hashlib.sha256(path.read_bytes()).hexdigest()!=f['sha256']:
                bad.append(f['path'])
        results['manifest']={'entries':len(manifest['files']),'mismatches':bad}
        return not bad
    def run(name, cmd, timeout=None):
        start=time.monotonic(); rc=None
        with (out/(name+'.log')).open('w') as log:
            proc=subprocess.Popen([str(x) for x in cmd],cwd=work,env=env,stdout=log,stderr=subprocess.STDOUT,start_new_session=True)
            try: rc=proc.wait(timeout=timeout or a.timeout)
            except subprocess.TimeoutExpired:
                os.killpg(proc.pid,signal.SIGKILL); proc.wait();rc=124
            finally:
                if proc.poll() is None: os.killpg(proc.pid,signal.SIGKILL);proc.wait()
        results['cases'].append(dict(name=name,command=list(map(str,cmd)),status='PASS' if rc==0 else 'FAIL',exit=rc,seconds=round(time.monotonic()-start,3)))
        save(); print(name,rc,flush=True)
    def skip(name,reason):
        results['cases'].append(dict(name=name,status='SKIP',reason=reason));save()
    try:
        if not check_inputs():
            results['status']='FAIL_MANIFEST';save();return 1
        results['php']=subprocess.check_output(['php','-n','-r','echo PHP_VERSION;'],text=True,env=env)
        save()
        with tempfile.TemporaryDirectory(prefix='gdb-release-qualification-') as td:
            work=pathlib.Path(td)/'source'
            shutil.copytree(ROOT,work,ignore=shutil.ignore_patterns('.git','vendor','__pycache__','*.pyc'))
            run('local',['sh','tools/test-core.sh'])
            run('conformance',['php','-n','spec/conformance/check.php'])
            run('security',['php','-n','-d','memory_limit=256M','tests/security/malicious_input.php'])
            for seed in range(11201,11205):
                run('fuzz-'+str(seed),['php','-n','-d','memory_limit=128M','tests/security/sql_fuzz.php',seed,2000 if seed==11201 else 5000])
            run('provenance',['python3','tools/verify-reference.py'])
            if a.archives: run('licenses',['python3','tools/audit-licenses.py',a.archives.resolve()])
            else: skip('licenses','original source archives not supplied')
            run('operations',['sh','tools/test-operations.sh'])
            run('live-differential',['python3','tests/sql/planner_differential.py'])
            run('storage-regression',['sh','tools/test-storage.sh'])
            run('local-io-faults',['python3','tests/storage/io_faults.py','--filesystem',subprocess.check_output(['stat','-f','-c','%T',td],text=True).strip(),'--report',out/'io-faults.json'])
            run('direct-crash',['python3','tests/storage/direct_commit_crash.py'])
            run('nfs-preflight',['python3','experimental/tests/nfs_preflight.py'])
            run('nfs-faults',['python3','experimental/tests/nfs_faults.py'])
            run('nfs-local-control',['python3','experimental/tests/nfs_qualify.py','--root',td,'--local-control','--ops','30','--timeout','120','--output',out/'nfs-local.json'])
            run('admission',['python3','experimental/tests/admission.py',out/'admission.json'])
            for name in ['provider','gc_online','portable_backup','lifecycle','receipts','contention']:
                run(name,['python3',f'experimental/tests/{name}_loopback.py',out/(name+'.json')])
            for name,script in [('cloud','aws_cloud.py'),('remote-queue','write_queue.py')]:
                run(name,['python3','experimental/tests/'+script])
            if a.adodb:
                ado=a.adodb.resolve()
                for name,script in [('adodb-factory','tests/adodb/factory.php'),('adodb-integration','tests/adodb/integration.php'),('adodb-helpers','tests/adodb/helpers.php'),('adodb-planner','tests/adodb/statistics.php'),('adodb-example','examples/adodb.php')]:
                    run(name,['php','-n',script,ado])
                run('adodb-differential',['python3','tests/adodb/differential.py',ado])
                run('adodb-remote',['python3','experimental/tests/adodb_remote_queue.py',ado])
            else:
                skip('official-adodb','official ADOdb not supplied')
                run('adodb-contract-double',['php','-n','tests/adodb/integration.php','--double'])
            if a.soak_seconds:
                for mode in ('plain','encrypted'):
                    dest=pathlib.Path(td)/('soak-'+mode)
                    run('soak-'+mode,['python3','tests/storage/soak.py','--work',dest,'--mode',mode,'--seconds',a.soak_seconds,'--workers',8,'--ops',100,'--timeout',120],timeout=a.soak_seconds+a.timeout)
                    if (dest/'report.json').is_file(): shutil.copyfile(dest/'report.json',out/('soak-'+mode+'.json'))
            else: skip('soak','disabled')
            if not a.skip_benchmark:
                run('benchmark',['python3','benchmarks/compare.py'])
                if results['cases'][-1]['status']=='PASS': shutil.copyfile(work/'benchmarks/compare.json',out/'benchmark.json')
            else: skip('benchmark','disabled')
        if any(c['status']=='FAIL' for c in results['cases']): results['status']='FAIL'
        elif any(c['status']=='SKIP' for c in results['cases']): results['status']='PASS_WITH_SKIPS_LOCAL_EXPERIMENTAL'
        else: results['status']='PASS_LOCAL_EXPERIMENTAL'
        save();print(results['status']);return 1 if results['status']=='FAIL' else 0
    except BaseException as e:
        results['status']='ERROR';results['error']=repr(e);save();raise

if __name__=='__main__': sys.exit(main())
