#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Journal benchmark (docs/JOURNAL.md): commits with the journal off and on, PHP and Python, durable LocalStore.

Usage: journal_bench.py [--php PATH] [--reps N] [--txs N]
       journal_bench.py --child STORE JOURNAL|- TXS ROWS   (one Python measurement, internal)
"""
import argparse
import json
import os
import shutil
import statistics
import subprocess
import sys
import tempfile
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'python'))


def child(store_dir, jdir, txs, rows):
    from grugletdb.sql.connection import Connection
    from grugletdb.storage.writer import BinaryLsm, Database, LocalStore
    store = LocalStore(store_dir)
    db = Database(store, BinaryLsm(store, 16384, 262144), group_commit=True, compact_threshold=32)
    if jdir != '-':
        db.attach_journal(jdir)
    conn = Connection(db)
    conn.execute('CREATE TABLE b(id INTEGER PRIMARY KEY, name TEXT, n REAL, payload BLOB)')
    i = 0
    t0 = time.perf_counter()
    for _ in range(int(txs)):
        conn.execute('BEGIN')
        for _ in range(int(rows)):
            i += 1
            conn.execute("INSERT INTO b VALUES(%d, 'name %d', %d.5, X'0102030405060708')" % (i, i, i))
        conn.execute('COMMIT')
    print(json.dumps({'seconds': time.perf_counter() - t0}))


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--php', default='php')
    ap.add_argument('--reps', type=int, default=5)
    ap.add_argument('--txs', type=int, default=200)
    ap.add_argument('--child', nargs=4)
    a = ap.parse_args()
    if a.child:
        return child(*a.child)
    tmp = Path(tempfile.mkdtemp(prefix='scratch-bench-', dir=ROOT))
    env = dict(os.environ, PYTHONUTF8='1')
    try:
        for rows, txs in ((1, a.txs), (1000, max(3, a.txs // 20))):
            for rt in ('php', 'py'):
                res = {'off': [], 'on': []}
                for rep in range(a.reps):
                    for mode in ('off', 'on'):
                        store, journal = tmp / 's', tmp / 'j'
                        shutil.rmtree(store, ignore_errors=True)
                        shutil.rmtree(journal, ignore_errors=True)
                        jarg = '-' if mode == 'off' else str(journal)
                        if rt == 'php':
                            cmd = [a.php, '-n', '-d', 'memory_limit=2G', str(ROOT / 'tools' / 'journal_bench.php'), str(store), jarg, str(txs), str(rows)]
                        else:
                            cmd = [sys.executable, __file__, '--child', str(store), jarg, str(txs), str(rows)]
                        r = subprocess.run(cmd, capture_output=True, env=env, check=True)
                        res[mode].append(json.loads(r.stdout)['seconds'])
                off, on = statistics.median(res['off']), statistics.median(res['on'])
                per = txs
                print('%-3s %4d row(s)/tx %4d txs: off %.2f ms/commit, on %.2f ms/commit, overhead %+.1f%%  (reps %s)' % (
                    rt, rows, txs, off / per * 1000, on / per * 1000, (on / off - 1) * 100,
                    ' '.join('%.2f/%.2f' % (x, y) for x, y in zip(res['off'], res['on']))))
    finally:
        shutil.rmtree(tmp, ignore_errors=True)


if __name__ == '__main__':
    main()
