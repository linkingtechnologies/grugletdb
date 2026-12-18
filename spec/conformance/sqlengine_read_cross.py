#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Read-path cross-check: PHP builds a database from a corpus script, then the Python engine opens that very
directory (writer.open_database(dir) + Connection) and re-runs the script's read statements (SELECT/WITH, no
PRAGMA/EXPLAIN, no nondeterministic functions) on the final state, while PHP (spec/conformance/sqlengine_dump.php)
runs the same statements on the same directory. Compared: status, columns, rows, error message.

Usage: sqlengine_read_cross.py [--php PATH] [--php-arg ARG]... [--sample N] [--only NAME] [--engine E]
       [--batch N] [--timeout SECONDS] [--keep]     (--sample 0 = every script; default 8, evenly spread)
"""
import json
import os
import re
import subprocess
import sys
import tempfile
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import sqlengine_cross as X  # noqa: E402

DUMP = Path(__file__).resolve().parent / 'sqlengine_dump.php'
READ = re.compile(r'\A\s*\(*\s*(SELECT|WITH)\b', re.I)
UNSTABLE = re.compile(r'\b(random|randomblob|changes|total_changes|last_insert_rowid|current_(?:date|time|timestamp)|'
                      r'now)\b|\'now\'|\bPRAGMA\b|\bEXPLAIN\b', re.I)


def read_statements(steps):
    return [s for s in steps if READ.match(s) and not UNSTABLE.search(s)]


def sample(scripts, n):
    if n <= 0 or n >= len(scripts):
        return scripts
    return [scripts[i * len(scripts) // n] for i in range(n)]


def php_reads(php, php_args, jobs, root, engine, timeout, batch):
    results = {}
    env = dict(os.environ, GRUGLETDB_TEST_ENGINE=engine)
    for i in range(0, len(jobs), batch):
        chunk = [{'id': n, 'steps': s} for n, s in jobs[i:i + batch]]
        done = subprocess.run([php, *php_args, str(DUMP), str(root), engine], input=json.dumps(chunk).encode(),
                              capture_output=True, env=env, timeout=timeout)
        if done.returncode or not done.stdout.startswith(b'['):
            raise RuntimeError('PHP sqlengine_dump failed\n%s%s' % (done.stdout[:2000].decode('utf-8', 'replace'),
                                                                     done.stderr[:2000].decode('utf-8', 'replace')))
        for case in json.loads(done.stdout):
            results[case['id']] = case['steps']
    return results


def py_read_step(conn, sql):
    from grugletdb.sql.values import SqlError
    try:
        r = conn.execute(sql, [])
        return {'status': 'ok', 'columns': [c.decode() if isinstance(c, bytes) else c for c in r.columns], 'rows': X.py_tag_rows(r.rows)}
    except SqlError as e:
        return {'status': 'error', 'message': str(e.args[0]) if e.args else str(e)}
    except Exception as e:  # noqa: BLE001
        return {'status': 'error', 'message': 'python exception %r' % (e,)}


def compare_reads(name, steps, want, directory):
    from grugletdb.storage import writer
    from grugletdb.sql.connection import Connection
    conn = Connection(writer.open_database(str(directory), durable=False))
    diffs = []
    for n, (sql, w) in enumerate(zip(steps, want), 1):
        g = py_read_step(conn, sql)
        d = X.step_diff({**w, 'affected': 0}, {**g, 'affected': 0})
        if not d and w['status'] == 'ok' and w['columns'] != g['columns']:
            d = 'columns php=%s py=%s' % (w['columns'], g['columns'])
        if d:
            diffs.append('%s read %d: %s\n    sql: %s' % (name, n, d, sql[:300]))
    return diffs


def main():
    import argparse
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('--php', default=os.environ.get('PHP', 'php'))
    p.add_argument('--php-arg', action='append', default=[])
    p.add_argument('--sample', type=int, default=8)
    p.add_argument('--only')
    p.add_argument('--engine', default='lsm-o1')
    p.add_argument('--batch', type=int, default=8)
    p.add_argument('--timeout', type=int, default=900)
    p.add_argument('--keep', action='store_true')
    a = p.parse_args()
    scripts = sample(X.load_scripts(a.only), a.sample)
    if not scripts:
        print('FAIL: no scripts selected')
        return 1
    work = Path(tempfile.mkdtemp(prefix='gdb-sqlread-'))
    try:
        try:
            X.php_run(a.php, a.php_arg, scripts, work, a.engine, a.timeout, a.batch)
            jobs = [(n, read_statements(s)) for n, s in scripts]
            want = php_reads(a.php, a.php_arg, jobs, work, a.engine, a.timeout, a.batch)
        except (RuntimeError, subprocess.TimeoutExpired) as e:
            print('FAIL: ' + str(e))
            return 1
        bad, reads = 0, 0
        for name, steps in jobs:
            reads += len(steps)
            try:
                diffs = compare_reads(name, steps, want[name], work / name)
            except Exception as e:  # noqa: BLE001
                diffs = ['%s: python side failed: %s: %s' % (name, type(e).__name__, e)]
            if diffs:
                bad += 1
                if bad <= 5:
                    print('MISMATCH script %s (%d difference(s)); first:\n  %s' % (name, len(diffs), diffs[0]))
        total = len(jobs)
        print(('FAIL' if bad else 'PASS') + ': %d/%d scripts match PHP on %d read statements' % (total - bad, total, reads))
        return 1 if bad else 0
    finally:
        if a.keep:
            print('stores kept in', work)
        else:
            import shutil
            shutil.rmtree(work, ignore_errors=True)


if __name__ == '__main__':
    sys.exit(main())