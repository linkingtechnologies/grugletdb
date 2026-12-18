#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""EXPLAIN output (plan strings included) of the Python engine against the PHP reference on identical statements."""
import argparse
import json
import os
import pathlib
import subprocess
import sys
import tempfile

ROOT = pathlib.Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'python'))

from grugletdb.sql.connection import Connection  # noqa: E402
from grugletdb.storage import writer  # noqa: E402

SETUP = [
    'CREATE TABLE t (id INTEGER PRIMARY KEY, a INTEGER, b TEXT, c REAL)',
    'CREATE INDEX t_a ON t (a)',
    'CREATE INDEX t_ab ON t (a, b)',
    'CREATE UNIQUE INDEX t_c ON t (c)',
    'CREATE TABLE u (k TEXT PRIMARY KEY, v INTEGER) WITHOUT ROWID',
    'CREATE TABLE w (x INTEGER, y INTEGER, z TEXT)',
    'CREATE INDEX w_xy ON w (x, y)',
    "INSERT INTO t VALUES (1,1,'a',1.5),(2,2,'b',2.5),(3,2,'c',3.5)",
    "INSERT INTO u VALUES ('k1',1),('k2',2)",
    "INSERT INTO w VALUES (1,1,'a'),(1,2,'b'),(2,3,'c')",
    'ANALYZE t u w',
]
QUERIES = [
    'SELECT * FROM t',
    'SELECT * FROM t WHERE id = 1',
    'SELECT * FROM t WHERE id > 1 AND id < 3',
    'SELECT * FROM t WHERE id IN (1, 2)',
    'SELECT * FROM t WHERE a = 2',
    'SELECT * FROM t WHERE a = 2 AND b = \'c\'',
    'SELECT * FROM t WHERE a > 1',
    'SELECT * FROM t WHERE a BETWEEN 1 AND 2',
    'SELECT * FROM t WHERE a IN (1, 2)',
    'SELECT * FROM t WHERE b = \'a\'',
    'SELECT * FROM t WHERE b LIKE \'a%\'',
    'SELECT * FROM t WHERE c = 2.5',
    'SELECT * FROM t WHERE a = 1 OR a = 2',
    'SELECT * FROM t WHERE a = 1 OR b = \'b\'',
    'SELECT * FROM t WHERE a IS NULL',
    'SELECT * FROM t WHERE a = ?',
    'SELECT * FROM t ORDER BY id',
    'SELECT * FROM t ORDER BY id DESC LIMIT 1',
    'SELECT * FROM t ORDER BY a',
    'SELECT * FROM t ORDER BY a, b',
    'SELECT * FROM t ORDER BY b',
    'SELECT * FROM t WHERE a = 2 ORDER BY b',
    'SELECT * FROM t LIMIT 2 OFFSET 1',
    'SELECT DISTINCT a FROM t',
    'SELECT count(*) FROM t',
    'SELECT count(*) FROM t WHERE a = 2',
    'SELECT min(a), max(a) FROM t',
    'SELECT a FROM t WHERE a = 2',
    'SELECT a, b FROM t WHERE a = 2',
    'SELECT * FROM u WHERE k = \'k1\'',
    'SELECT * FROM u WHERE k > \'k1\'',
    'SELECT * FROM u',
    'SELECT * FROM w WHERE x = 1',
    'SELECT * FROM w WHERE x = 1 AND y = 2',
    'SELECT * FROM w WHERE y = 2',
    'SELECT * FROM w WHERE x = 1 ORDER BY y',
    'SELECT * FROM w WHERE x > 1 ORDER BY y',
    'SELECT 1',
    'SELECT 1 + 1, \'a\'',
    'SELECT * FROM t WHERE nosuch = 1',
    'SELECT * FROM nosuch',
    'SELECT * FROM t JOIN u ON t.b = u.k',
    'SELECT a, count(*) FROM t GROUP BY a',
    'SELECT * FROM t WHERE a IN (SELECT v FROM u)',
    'SELECT * FROM t UNION SELECT * FROM t',
    'SELECT * FROM t WHERE id = 1 AND a = 1',
    'SELECT * FROM t WHERE rowid = 2',
    'SELECT * FROM t WHERE a = 2 AND id > 1',
    'SELECT * FROM t WHERE NOT a = 2',
    'SELECT * FROM t WHERE a + 1 = 3',
    'SELECT * FROM t WHERE abs(a) = 2',
]


def php_run(php_cmd, statements):
    cmd = php_cmd + [str(ROOT / 'tests' / 'sql' / 'runner.php')]
    out = subprocess.run(cmd, input=json.dumps(statements), capture_output=True, text=True, timeout=300)
    if out.returncode or not out.stdout.startswith('['):
        sys.exit('PHP runner failed: ' + out.stdout[:1500] + out.stderr[:1500])
    return json.loads(out.stdout)


def norm(rows):
    return json.loads(json.dumps(rows))


def py_run(statements):
    with tempfile.TemporaryDirectory() as d:
        db = Connection(writer.open_database(d))
        out = []
        for s in statements:
            sql, params = s if isinstance(s, list) else (s, [])
            try:
                r = db.execute(sql.encode(), params)
                out.append({'columns': list(r.columns), 'rows': [[v.decode() if isinstance(v, bytes) else v for v in row]
                                                                for row in r.rows]})
            except Exception as e:  # noqa: BLE001
                out.append({'error': str(e)})
        return out


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--php', default='php')
    ap.add_argument('--php-arg', action='append', default=[])
    args = ap.parse_args()
    flags = ['-n'] if not args.php_arg else args.php_arg
    if subprocess.Popen.__init__.__name__ == '_with_flags':
        flags = ['-n']
    php_cmd = [args.php] + flags
    statements = list(SETUP)
    for q in QUERIES:
        statements.append(['EXPLAIN QUERY PLAN ' + q, [1]] if '?' in q else 'EXPLAIN QUERY PLAN ' + q)
    want = php_run(php_cmd, statements)
    got = py_run(statements)
    bad = 0
    for s, w, g in zip(statements, want, got, strict=True):
        w = {k: v for k, v in w.items() if k in ('columns', 'rows', 'error')}
        if 'error' in w and 'error' in g:
            if w['error'] != g['error']:
                bad += 1
                print(f'ERROR TEXT DIFFERS: {s}\n  php   : {w["error"]}\n  python: {g["error"]}')
            continue
        if norm(w) != norm(g):
            bad += 1
            print(f'DIFF: {s}\n  php   : {w}\n  python: {g}')
    if bad:
        print(f'explain cross: {bad} differences in {len(statements)} statements')
        sys.exit(1)
    print(f'PASS explain cross: {len(statements)} statements identical')


if __name__ == '__main__':
    main()
