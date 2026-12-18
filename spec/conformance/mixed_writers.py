#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""PHP and Python writers on the same store at the same time (SQL transactions, optimistic concurrency).

Every worker runs transactions that bump a shared counter, bump its own counter and insert a unique log row, retrying
on Conflict. Afterwards no update may be lost (the shared counter equals the number of transactions, every worker
counter and log count equals its own transaction count), PHP Integrity::check must accept the store, and PHP and Python
must read the same data.

Usage: mixed_writers.py [--php PATH] [--php-arg ARG]... [--php-workers N] [--py-workers N] [--ops N] [--rounds N]
"""
import argparse
import json
import os
import random
import shutil
import subprocess
import sys
import tempfile
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.storage import writer  # noqa: E402
from grugletdb.sql.connection import Connection  # noqa: E402


def python_worker(path, worker, ops, gate):
    conn = Connection(writer.open_database(path, collect_every=16, retain=8))
    print('READY', flush=True)
    while not os.path.exists(gate):
        time.sleep(0.0005)
    conflicts = 0
    for i in range(ops):
        r = 0
        while True:
            try:
                conn.begin_transaction()
                conn.execute(b'UPDATE counters SET n=n+1 WHERE id=10000')
                conn.execute(b'UPDATE counters SET n=n+1 WHERE id=?', [worker])
                conn.execute(b'INSERT INTO log VALUES(?,?,?)', [b'py', worker, i])
                conn.commit()
                break
            except writer.Conflict:
                if conn.in_transaction():
                    conn.roll_back()
                conflicts += 1
                r += 1
                if r > 2000:
                    raise
                time.sleep(random.uniform(0.00005, min(0.005, 0.0001 * r)))
    print(json.dumps({'conflicts': conflicts}))


def php_json(php, script, *args):
    r = subprocess.run([*php, str(HERE / script), *map(str, args)], capture_output=True, text=True)
    if r.returncode:
        raise RuntimeError('%s failed: %s%s' % (script, r.stdout[-500:], r.stderr[-1500:]))
    return r.stdout


def one_round(php, rounds_dir, n_php, n_py, ops, kills=0):
    path = str(rounds_dir / 'store')
    conn = Connection(writer.open_database(path))
    conn.execute(b'CREATE TABLE counters(id INTEGER PRIMARY KEY,n INTEGER NOT NULL)')
    conn.execute(b'CREATE TABLE log(lang TEXT NOT NULL,worker INTEGER NOT NULL,i INTEGER NOT NULL,'
                 b'PRIMARY KEY(lang,worker,i))')
    ids = list(range(1, n_php + n_py + 1)) + [10000]
    for i in ids:
        conn.execute(b'INSERT INTO counters VALUES(?,0)', [i])
    gate = str(rounds_dir / 'gate')
    procs = []
    for k in range(n_php):
        procs.append(('php', k + 1, subprocess.Popen([*php, str(HERE / 'mixed_worker.php'), path, str(k + 1), str(ops), gate],
                                                      stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)))
    for k in range(n_py):
        procs.append(('py', n_php + k + 1, subprocess.Popen(
            [sys.executable, __file__, '--worker', path, str(n_php + k + 1), str(ops), gate],
            stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)))
    for _, _, p in procs:
        if p.stdout.readline().strip() != 'READY':
            raise RuntimeError('worker did not start: ' + p.stderr.read()[-1500:])
    Path(gate).write_text('go')
    victims = set(random.sample(range(len(procs)), min(kills, len(procs) - 1)))
    if victims:
        time.sleep(random.uniform(1.0, 3.0))
        for k in victims:
            procs[k][2].kill()
    conflicts = 0
    for k, (lang, w, p) in enumerate(procs):
        out, err = p.communicate(timeout=900)
        if k in victims:
            continue
        if p.returncode:
            raise RuntimeError('%s worker %d failed: %s%s' % (lang, w, out[-500:], err[-1500:]))
        conflicts += json.loads(out.strip().splitlines()[-1])['conflicts']
    survivors = {(procs[k][0], procs[k][1]) for k in range(len(procs)) if k not in victims}
    py_view = Connection(writer.open_database(path))
    got_py = {'counters': py_view.query(b'SELECT id,n FROM counters ORDER BY id').rows,
              'log': [[x.decode() if isinstance(x, bytes) else x for x in r] for r in py_view.query(
                  b'SELECT lang,worker,COUNT(*),MIN(i),MAX(i) FROM log GROUP BY lang,worker ORDER BY lang,worker').rows]}
    got_php = json.loads(php_json(php, 'mixed_verify.php', path))
    if got_py != got_php:
        raise AssertionError('python and php read different data: %s != %s' % (got_py, got_php))
    # A killed worker's last transaction is either whole or absent: the counters must agree with the log rows.
    counted = {}
    for lang, w, n, lo, hi in got_py['log']:
        counted[(lang, w)] = n
        if lo != 0 or hi != n - 1:
            raise AssertionError('log of %s %d is not a prefix: %s' % (lang, w, [lo, hi, n]))
        if n > ops or ((lang, w) in survivors and n != ops):
            raise AssertionError('%s worker %d committed %d of %d transactions' % (lang, w, n, ops))
    for lang, w, _ in procs:
        if (lang, w) in survivors and counted.get((lang, w)) != ops:
            raise AssertionError('survivor %s %d lost transactions' % (lang, w))
    want_counters = [[w, counted.get((lang, w), 0)] for lang, w, _ in procs] + [[10000, sum(counted.values())]]
    if got_py['counters'] != want_counters:
        raise AssertionError('counters %s != %s' % (got_py['counters'], want_counters))
    return conflicts, sum(counted.values())


def main():
    if len(sys.argv) > 1 and sys.argv[1] == '--worker':
        python_worker(sys.argv[2], int(sys.argv[3]), int(sys.argv[4]), sys.argv[5])
        return
    p = argparse.ArgumentParser()
    p.add_argument('--php', default=os.environ.get('PHP', 'php'))
    p.add_argument('--php-arg', action='append', default=[])
    p.add_argument('--php-workers', type=int, default=2)
    p.add_argument('--py-workers', type=int, default=2)
    p.add_argument('--ops', type=int, default=25)
    p.add_argument('--rounds', type=int, default=2)
    p.add_argument('--kill', type=int, default=0, help='workers killed (SIGKILL / TerminateProcess) mid-run per round')
    a = p.parse_args()
    php = [a.php, *(a.php_arg or ['-n', *([] if subprocess.Popen.__init__.__name__ == '_with_flags' else json.loads(os.environ.get('GRUGLETDB_PHP_FLAGS', '[]')))])]
    work = Path(tempfile.mkdtemp(prefix='gdb-mixed-'))
    try:
        for r in range(a.rounds):
            d = work / str(r)
            d.mkdir()
            c, done = one_round(php, d, a.php_workers, a.py_workers, a.ops, a.kill)
            print('round %d ok: %d of %d transactions committed, %d conflicts retried, %d workers killed'
                  % (r, done, (a.php_workers + a.py_workers) * a.ops, c, a.kill))
    except Exception as e:  # noqa: BLE001
        print('FAIL', type(e).__name__, e)
        sys.exit(1)
    finally:
        shutil.rmtree(work, ignore_errors=True)
    print('PASS mixed writers: %d PHP + %d Python workers, no lost update, integrity ok' % (a.php_workers, a.py_workers))


if __name__ == '__main__':
    main()
