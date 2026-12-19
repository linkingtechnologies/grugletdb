#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""STRICT tables: PHP, the Python engine and SQLite (stdlib sqlite3) must accept and reject the same statements."""
import json, pathlib, sqlite3, subprocess, sys
ROOT = pathlib.Path(__file__).resolve().parents[2]
SETUP = ['CREATE TABLE s(id INTEGER PRIMARY KEY, n INT, r REAL, t TEXT, b BLOB, a ANY) STRICT']
STEPS = SETUP + [
    "INSERT INTO s VALUES (1,'42',3,'x',x'00ff',7)",
    "INSERT INTO s(id,n) VALUES (2,'abc')",
    "INSERT INTO s(id,n) VALUES (3,'4.0')",
    "INSERT INTO s(id,n) VALUES (4,4.5)",
    "INSERT INTO s(id,r) VALUES (5,'2.5')",
    "INSERT INTO s(id,r) VALUES (6,'z')",
    "INSERT INTO s(id,t) VALUES (7,5)",
    "INSERT INTO s(id,t) VALUES (8,x'41')",
    "INSERT INTO s(id,b) VALUES (9,'abc')",
    "INSERT INTO s(id,b) VALUES (10,x'01')",
    "INSERT INTO s(id,a) VALUES (11,'any')",
    "INSERT INTO s(id,n) VALUES (12,NULL)",
    "UPDATE s SET n='zz' WHERE id=1",
    "UPDATE s SET n='7' WHERE id=1",
    "UPDATE s SET b='q' WHERE id=1",
    'CREATE TABLE bad1(x VARCHAR(5)) STRICT',
    'CREATE TABLE bad2(x) STRICT',
    'CREATE TABLE bad3(x NUMERIC) STRICT',
    "CREATE TABLE bad4(x INTEGER DEFAULT 'abc') STRICT",
    'CREATE TABLE ok1(x INTEGER DEFAULT 3, y TEXT) STRICT, WITHOUT ROWID',
    'ALTER TABLE s ADD COLUMN z NUMERIC',
    'ALTER TABLE s ADD COLUMN z INTEGER DEFAULT 0',
    'CREATE TABLE loose(x NUMERIC)',
    "INSERT INTO loose VALUES ('abc')",
    'SELECT id, n, typeof(n), r, typeof(r), t, typeof(t), hex(b), typeof(a), z FROM s ORDER BY id',
    'SELECT x, typeof(x) FROM loose',
]


def native(case):
    out = []
    mem = sqlite3.connect(':memory:', isolation_level=None)
    for sql in case:
        try:
            cur = mem.execute(sql)
            out.append(('ok', [list(r) for r in cur.fetchall()] if cur.description else []))
        except sqlite3.Error:
            out.append(('error', None))
    return out


def engine(cmd):
    cases = [{'id': 'strict', 'steps': STEPS}]
    data = json.loads(subprocess.check_output(cmd, input=json.dumps(cases), text=True, timeout=120))
    return [(s['status'], s['rows'] if s['status'] == 'ok' else None) for s in data[0]['steps']]


def plain(rows):
    out = []
    for row in rows:
        r = []
        for v in row:
            tag = v[0]
            r.append(None if tag == 'n' else int(v[1]) if tag == 'i' else v[1])
        out.append(r)
    return out


ref = native(STEPS)
failed = 0
for name, cmd in (('php', ['php', '-n', str(ROOT / 'tests/sql/case_runner.php')]),
                  ('python', [sys.executable, str(ROOT / 'tests/sql/case_runner.py')])):
    got = engine(cmd)
    for sql, a, b in zip(STEPS, got, ref):
        same = a[0] == b[0]
        if same and a[0] == 'ok' and sql.startswith('SELECT id'):
            same = len(a[1]) == len(b[1]) and [r[:1] for r in plain(a[1])] == [r[:1] for r in b[1]]
        if not same:
            failed += 1
            print('MISMATCH', name, sql, a[0], b[0])
print('strict tables:', 'PASS' if not failed else f'{failed} mismatches', f'(SQLite {sqlite3.sqlite_version})')
sys.exit(1 if failed else 0)
