#!/usr/bin/env python3
"""Several processes draw numbers from one sequence of one database: no duplicates, no gaps."""
import json, os, secrets, shutil, subprocess, sys, tempfile

ROOT = os.path.dirname(os.path.abspath(__file__))
PHP = os.environ.get('PHP', 'php')
PROCS, EACH = 6, 40


def run(label, extra):
    d = tempfile.mkdtemp(prefix='gdb-genid-')
    os.makedirs(d + '/db')
    try:
        procs = [subprocess.Popen([PHP, '-n', os.path.join(ROOT, 'genid_worker.php'), d + '/db', str(EACH), 'ticket'] + extra,
                                  stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True) for _ in range(PROCS)]
        ids = []
        for p in procs:
            out, err = p.communicate(timeout=600)
            if p.returncode != 0:
                raise SystemExit(f'FAIL {label}: worker exited {p.returncode}\n{out}\n{err}')
            mine = json.loads(out)
            if mine != sorted(mine) or len(set(mine)) != len(mine):
                raise SystemExit(f'FAIL {label}: a worker saw numbers out of order {mine}')
            ids += mine
        if sorted(ids) != list(range(1, PROCS * EACH + 1)):
            dup = sorted({i for i in ids if ids.count(i) > 1})
            raise SystemExit(f'FAIL {label}: duplicates {dup[:10]} or gaps; got {len(ids)} numbers')
        print(f'PASS {label}: {PROCS} processes x {EACH} numbers, all distinct and contiguous')
    finally:
        shutil.rmtree(d, ignore_errors=True)


run('GenID concurrency plain store', [])
if subprocess.run([PHP, '-n', '-r', 'exit(extension_loaded("openssl")?0:1);']).returncode == 0:
    run('GenID concurrency encrypted store', [secrets.token_hex(32)])
else:
    print('SKIP encrypted: PHP OpenSSL missing')
