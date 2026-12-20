#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""RIGHT and FULL joins (sql92-entry dialect): PHP, the Python engine and SQLite (stdlib sqlite3) return the same rows."""
import json, pathlib, sqlite3, subprocess, sys, tempfile
ROOT = pathlib.Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.sql.connection import Connection  # noqa: E402
from grugletdb.sql.statementir import Sql92Dialect  # noqa: E402
from grugletdb.storage import writer  # noqa: E402

SETUP = [
    'CREATE TABLE a(id INTEGER PRIMARY KEY, k INT, v TEXT)',
    'CREATE TABLE b(id INTEGER PRIMARY KEY, k INT, w TEXT)',
    'CREATE TABLE c(k INT, z INT)',
    'CREATE TABLE e(k INT)',
    "INSERT INTO a VALUES (1,1,'a1'),(2,2,'a2'),(3,2,'a3'),(4,NULL,'a4'),(5,9,'a5')",
    "INSERT INTO b VALUES (1,2,'b1'),(2,3,'b2'),(3,NULL,'b3'),(4,1,'b4'),(5,2,'b5')",
    'INSERT INTO c VALUES (2,20),(3,30),(7,70)',
]
QUERIES = [
    'SELECT a.id, b.id FROM a RIGHT JOIN b ON a.k = b.k',
    'SELECT a.id, b.id FROM a RIGHT OUTER JOIN b ON a.k = b.k',
    'SELECT a.id, b.id FROM a FULL JOIN b ON a.k = b.k',
    'SELECT a.id, b.id FROM a FULL OUTER JOIN b ON a.k = b.k',
    'SELECT a.v, b.w FROM a RIGHT JOIN b ON a.k = b.k AND a.id > 1',
    'SELECT a.id, b.id FROM a FULL JOIN b ON a.k < b.k',
    'SELECT a.id, b.id FROM a RIGHT JOIN b ON a.k = b.k WHERE a.v = \'a2\'',
    'SELECT a.id, b.id FROM a RIGHT JOIN b ON a.k = b.k WHERE a.v IS NULL',
    'SELECT a.id, b.id FROM a FULL JOIN b ON a.k = b.k WHERE b.w IS NULL',
    'SELECT a.id, b.id FROM a FULL JOIN b ON a.k = b.k WHERE a.id = 1',
    'SELECT a.id, b.id, c.z FROM a RIGHT JOIN b ON a.k = b.k LEFT JOIN c ON b.k = c.k',
    'SELECT a.id, b.id, c.z FROM a LEFT JOIN b ON a.k = b.k RIGHT JOIN c ON b.k = c.k',
    'SELECT a.id, c.z FROM a FULL JOIN c ON a.k = c.k',
    'SELECT * FROM a RIGHT JOIN e ON a.k = e.k',
    'SELECT * FROM e RIGHT JOIN a ON a.k = e.k',
    'SELECT * FROM e FULL JOIN a ON a.k = e.k',
    'SELECT COUNT(*), COUNT(a.id), COUNT(b.id) FROM a FULL JOIN b ON a.k = b.k',
    'SELECT b.k, COUNT(a.id) FROM a RIGHT JOIN b ON a.k = b.k GROUP BY b.k',
    'SELECT a.id FROM a RIGHT JOIN b ON a.k = b.k ORDER BY b.id, a.id LIMIT 3',
    'SELECT * FROM a RIGHT JOIN b USING (k)',
    'SELECT * FROM a NATURAL FULL JOIN b',
]
STEPS = SETUP + QUERIES


def native():
    db = sqlite3.connect(':memory:', isolation_level=None)
    out = []
    for sql in STEPS:
        try:
            cur = db.execute(sql)
            out.append(('ok', [list(r) for r in cur.fetchall()] if cur.description else []))
        except sqlite3.Error:
            out.append(('error', None))
    return out


def php():
    cases = [{'id': 'outer', 'steps': STEPS}]
    data = json.loads(subprocess.check_output(['php', '-n', str(ROOT / 'tests/sql/sql92_runner.php')],
                                              input=json.dumps(cases), text=True, timeout=120))
    return [(s['status'], s.get('rows')) for s in data[0]['steps']]


def python():
    out = []
    with tempfile.TemporaryDirectory() as d:
        db = Connection(writer.open_database(d + '/db'), Sql92Dialect())
        for sql in STEPS:
            try:
                r = db.execute(sql.encode())
                out.append(('ok', [[c.decode() if isinstance(c, bytes) else c for c in row] for row in r.rows]))
            except Exception:  # noqa: BLE001
                out.append(('error', None))
    return out


def norm(rows):
    return sorted(json.dumps(r) for r in rows)


ref = native()
failed = 0
for name, got in (('php', php()), ('python', python())):
    for sql, a, b in zip(STEPS, got, ref):
        # USING / NATURAL with RIGHT or FULL are deliberately refused.
        if ('USING' in sql or 'NATURAL' in sql) and 'JOIN' in sql and sql.startswith('SELECT'):
            ok = a[0] == 'error'
        elif a[0] != b[0]:
            ok = False
        elif a[0] == 'error':
            ok = True
        else:
            ok = norm(a[1]) == norm(b[1]) if 'ORDER BY' not in sql else a[1] == b[1]
        if not ok:
            failed += 1
            print('MISMATCH', name, sql, a, b)
print('outer joins:', 'PASS' if not failed else f'{failed} mismatches', f'(SQLite {sqlite3.sqlite_version})')
sys.exit(1 if failed else 0)
