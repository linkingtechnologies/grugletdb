#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Micro benchmark of the local store: batched inserts, point reads, a full scan and a range scan, in Python and,
with --php, in PHP on the same workload (separate temporary stores). Numbers are indicative, not a guarantee.

Usage: bench.py [--rows N] [--php PATH] [--no-php]
"""
import argparse
import json
import os
import shutil
import subprocess
import sys
import tempfile
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.sql.connection import Connection  # noqa: E402
from grugletdb.storage import writer  # noqa: E402


def timed(out, name, fn, n):
    t = time.perf_counter()
    fn()
    s = time.perf_counter() - t
    out[name] = {'seconds': round(s, 4), 'ops_per_s': round(n / s) if s else None}


def python_bench(path, rows, compact=0):
    c = Connection(writer.open_database(path, compact_threshold=compact))
    out = {}
    c.execute(b'CREATE TABLE t(id INTEGER PRIMARY KEY, k TEXT, v INTEGER)')
    c.execute(b'CREATE INDEX tk ON t(k)')

    def insert():
        for base in range(0, rows, 500):
            c.begin_transaction()
            for i in range(base, min(rows, base + 500)):
                c.execute(b'INSERT INTO t VALUES(?,?,?)', [i, b'key%d' % i, i * 7])
            c.commit()

    timed(out, 'insert (500 per transaction)', insert, rows)
    step = max(1, rows // 1000)
    probes = list(range(0, rows, step))
    timed(out, 'point read by primary key', lambda: [c.query(b'SELECT v FROM t WHERE id=?', [i]).rows for i in probes], len(probes))
    timed(out, 'point read by index', lambda: [c.query(b'SELECT v FROM t WHERE k=?', [b'key%d' % i]).rows for i in probes], len(probes))
    timed(out, 'full scan', lambda: c.query(b'SELECT COUNT(*), SUM(v) FROM t').rows, rows)
    timed(out, 'range scan (10%)', lambda: c.query(b'SELECT id,v FROM t WHERE id BETWEEN ? AND ?', [0, rows // 10]).rows, rows // 10)
    return out


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--rows', type=int, default=5000)
    p.add_argument('--php', default=os.environ.get('PHP', 'php'))
    p.add_argument('--no-php', action='store_true')
    p.add_argument('--compact', type=int, default=0, help='Python automatic compaction threshold (PHP uses 32)')
    a = p.parse_args()
    work = tempfile.mkdtemp(prefix='gdb-bench-')
    try:
        report = {'rows': a.rows, 'python': python_bench(os.path.join(work, 'py'), a.rows, a.compact)}
        if not a.no_php:
            r = subprocess.run([a.php, '-n', str(ROOT / 'tools' / 'bench.php'), os.path.join(work, 'php'), str(a.rows)],
                               capture_output=True, text=True)
            report['php'] = json.loads(r.stdout.strip().splitlines()[-1]) if r.returncode == 0 else r.stderr[-300:]
        print(json.dumps(report, indent=1))
    finally:
        shutil.rmtree(work, ignore_errors=True)


if __name__ == '__main__':
    main()
