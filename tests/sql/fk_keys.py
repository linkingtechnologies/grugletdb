#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Foreign keys to a non-INTEGER PRIMARY KEY or a UNIQUE column: PHP, the Python engine and SQLite (stdlib sqlite3) agree."""
import json, pathlib, sqlite3, subprocess, sys, tempfile
ROOT = pathlib.Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.sql.connection import Connection  # noqa: E402
from grugletdb.sql.statementir import Sql92Dialect  # noqa: E402
from grugletdb.storage import writer  # noqa: E402

STEPS = [
    'CREATE TABLE p(code TEXT PRIMARY KEY, name TEXT)',
    'CREATE TABLE c(id INTEGER PRIMARY KEY, pc TEXT REFERENCES p(code) ON DELETE CASCADE ON UPDATE CASCADE)',
    'CREATE TABLE d(id INTEGER PRIMARY KEY, pc TEXT REFERENCES p ON DELETE SET NULL ON UPDATE SET NULL)',
    'CREATE TABLE r(id INTEGER PRIMARY KEY, pc TEXT REFERENCES p(code))',
    "INSERT INTO p VALUES ('a','A'),('b','B'),('c','C'),('d','D')",
    "INSERT INTO c VALUES (1,'a'),(2,'a'),(3,'b'),(4,NULL)",
    "INSERT INTO d VALUES (1,'b'),(2,'c'),(3,'c')",
    "INSERT INTO r VALUES (1,'d')",
    "INSERT INTO c VALUES (5,'zz')",
    "INSERT INTO d VALUES (4,'zz')",
    "UPDATE c SET pc = 'zz' WHERE id = 1",
    "UPDATE c SET pc = 'c' WHERE id = 1",
    "UPDATE p SET code = 'a2' WHERE code = 'a'",
    "SELECT id, pc FROM c",
    "UPDATE p SET name = 'B2' WHERE code = 'b'",
    "UPDATE p SET code = 'b9' WHERE code = 'b'",
    "SELECT id, pc FROM c",
    "SELECT id, pc FROM d",
    "DELETE FROM p WHERE code = 'c'",
    "SELECT id, pc FROM c",
    "SELECT id, pc FROM d",
    "DELETE FROM p WHERE code = 'd'",
    "UPDATE p SET code = 'dd' WHERE code = 'd'",
    "DELETE FROM r",
    "DELETE FROM p WHERE code = 'd'",
    "SELECT code FROM p",
    'CREATE TABLE u(id INTEGER PRIMARY KEY, email TEXT UNIQUE, n INT UNIQUE)',
    'CREATE TABLE ue(id INTEGER PRIMARY KEY, e TEXT REFERENCES u(email), m INT REFERENCES u(n) ON DELETE CASCADE)',
    "INSERT INTO u VALUES (1,'x@y',10),(2,'z@y',20),(3,NULL,NULL)",
    "INSERT INTO ue VALUES (1,'x@y',10),(2,NULL,NULL),(3,'z@y',NULL)",
    "INSERT INTO ue VALUES (4,'q@y',10)",
    "INSERT INTO ue VALUES (5,'x@y',99)",
    "UPDATE ue SET m = 20 WHERE id = 1",
    "UPDATE u SET email = 'new' WHERE id = 1",
    "UPDATE u SET n = 11 WHERE id = 2",
    "DELETE FROM u WHERE id = 2",
    "SELECT id, e, m FROM ue",
    "DELETE FROM u WHERE id = 1",
    "SELECT id, e, m FROM ue",
    'CREATE TABLE emp(id INTEGER PRIMARY KEY, code TEXT UNIQUE, boss TEXT REFERENCES emp(code) ON DELETE SET NULL)',
    "INSERT INTO emp VALUES (1,'e1',NULL),(2,'e2','e1'),(3,'e3','e2'),(4,'e4','e1')",
    "INSERT INTO emp VALUES (5,'e5','nobody')",
    "DELETE FROM emp WHERE code = 'e1'",
    "SELECT id, code, boss FROM emp",
    "UPDATE emp SET code = 'e22' WHERE code = 'e2'",
    "SELECT id, code, boss FROM emp",
    'CREATE TABLE q(k INT UNIQUE)',
    'CREATE TABLE s(id INTEGER PRIMARY KEY, k INT REFERENCES q(k))',
    'CREATE INDEX s_k ON s(k)',
    'INSERT INTO q VALUES (1),(2),(3)',
    "INSERT INTO s VALUES (1,1),(2,'2'),(3,3)",
    'INSERT INTO s VALUES (4,9)',
    'DELETE FROM q WHERE k = 2',
    'DELETE FROM q WHERE k = 1 AND 0',
    'UPDATE q SET k = 7 WHERE k = 3',
    'SELECT id, k FROM s',
    'DROP INDEX s_k',
    'CREATE TABLE w(a TEXT COLLATE NOCASE UNIQUE)',
    'CREATE TABLE x(id INTEGER PRIMARY KEY, a TEXT COLLATE NOCASE REFERENCES w(a))',
    "INSERT INTO w VALUES ('Abc')",
    "INSERT INTO x VALUES (1,'ABC')",
    "INSERT INTO x VALUES (2,'abd')",
    "DELETE FROM w WHERE a = 'abc'",
    'BEGIN',
    "INSERT INTO q VALUES (50)",
    "INSERT INTO s VALUES (9,50)",
    'ROLLBACK',
    'SELECT id, k FROM s',
]
# Accepted by SQLite when the table is created (it fails on the first write instead); this engine refuses at once.
STRICTER = ['CREATE TABLE bad(x INT)', 'CREATE TABLE b2(y INT REFERENCES bad(x))']
DROP_BLOCKED = ['CREATE TABLE g(a TEXT)', 'CREATE UNIQUE INDEX g_a ON g(a)', 'CREATE TABLE h(a TEXT REFERENCES g(a))', 'DROP INDEX g_a']


def native():
    db = sqlite3.connect(':memory:', isolation_level=None)
    db.execute('PRAGMA foreign_keys=ON')
    out = []
    for sql in STEPS:
        try:
            out.append(('ok', [list(r) for r in db.execute(sql).fetchall()]))
        except sqlite3.Error:
            out.append(('error', None))
    return out


def php():
    cases = [{'id': 'fk', 'steps': STEPS}, {'id': 'strict', 'steps': STRICTER}, {'id': 'drop', 'steps': DROP_BLOCKED}]
    data = json.loads(subprocess.check_output(['php', '-n', str(ROOT / 'tests/sql/sql92_runner.php')],
                                              input=json.dumps(cases), text=True, timeout=120))
    return [[(s['status'], s.get('rows')) for s in c['steps']] for c in data]


def python():
    res = []
    with tempfile.TemporaryDirectory() as d:
        for n, steps in enumerate((STEPS, STRICTER, DROP_BLOCKED)):
            db = Connection(writer.open_database(d + f'/db{n}'), Sql92Dialect())
            out = []
            for sql in steps:
                try:
                    r = db.execute(sql.encode())
                    out.append(('ok', [[c.decode() if isinstance(c, bytes) else c for c in row] for row in r.rows]))
                except Exception:  # noqa: BLE001
                    out.append(('error', None))
            res.append(out)
    return res


ref = native()
failed = 0
for name, got in (('php', php()), ('python', python())):
    for sql, a, b in zip(STEPS, got[0], ref):
        ok = a[0] == b[0] and (a[0] == 'error' or sorted(map(json.dumps, a[1])) == sorted(map(json.dumps, b[1])))
        if not ok:
            failed += 1
            print('MISMATCH', name, sql, a, b)
    if [s for s, _ in got[1]] != ['ok', 'error']:
        failed += 1
        print('MISMATCH', name, 'REFERENCES a column without a UNIQUE index must be refused', got[1])
    if [s for s, _ in got[2]] != ['ok', 'ok', 'ok', 'error']:
        failed += 1
        print('MISMATCH', name, 'DROP INDEX of the key of a foreign key must be refused', got[2])
print('foreign keys by value:', 'PASS' if not failed else f'{failed} mismatches', f'(SQLite {sqlite3.sqlite_version})')
sys.exit(1 if failed else 0)
