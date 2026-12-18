#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Run the PHP-driven SQL tests of tests/sql against the Python engine (tests/sql/python_engine shim).

Usage: run-sql-on-python.py [--timeout SECONDS] [NAME ...]   (NAME is a script name without .py)
Prints one PASS/FAIL line per script and the tail of the output of each failure.
"""
import argparse
import os
import subprocess
import sys
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SQL = ROOT / 'tests' / 'sql'
SKIP = {'oracle', 'py_adapter', 'runner', 'case_runner', 'frozen_reference_packed'}


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--timeout', type=int, default=1800)
    p.add_argument('names', nargs='*')
    a = p.parse_args()
    names = a.names or sorted(f.stem for f in SQL.glob('*.py') if f.stem not in SKIP)
    env = dict(os.environ, PYTHONUTF8='1', PYTHONDONTWRITEBYTECODE='1', TZ='UTC', GRUGLETDB_SQL_ENGINE='python',
               PYTHONPATH=str(SQL / 'python_engine'))
    failed = 0
    for name in names:
        start = time.time()
        try:
            r = subprocess.run([sys.executable, str(SQL / (name + '.py'))], cwd=ROOT, env=env, capture_output=True,
                               text=True, encoding='utf-8', errors='replace', timeout=a.timeout)
            ok, out = r.returncode == 0, (r.stdout + r.stderr)[-1500:]
        except subprocess.TimeoutExpired:
            ok, out = False, 'timeout'
        print('%s %6.1fs %s' % ('PASS' if ok else 'FAIL', time.time() - start, name), flush=True)
        if not ok:
            failed += 1
            print(out, flush=True)
    print('TOTAL %d scripts, %d failed' % (len(names), failed))
    return 1 if failed else 0


if __name__ == '__main__':
    sys.exit(main())
