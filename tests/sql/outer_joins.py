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
    # More than 32 left rows probing a non-primary-key index: the join switches to a hash of the table.
    'CREATE TABLE big(id INTEGER PRIMARY KEY, g INT)',
    'CREATE TABLE small(id INTEGER PRIMARY KEY, g INT, t TEXT)',
    'CREATE INDEX small_g ON small(g)',
    'INSERT INTO big VALUES ' + ','.join(f'({i},{"NULL" if i % 17 == 0 else i % 40})' for i in range(1, 201)),
    'INSERT INTO small VALUES ' + ','.join(f"({i},{'NULL' if i % 11 == 0 else i % 25},'s{i}')" for i in range(1, 61)),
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
    'SELECT big.id, small.id FROM big LEFT JOIN small ON small.g = big.g',
    "SELECT big.id, small.t FROM big LEFT JOIN small ON small.g = big.g AND small.t <> 's3'",
    'SELECT COUNT(*), COUNT(small.id) FROM big LEFT JOIN small ON small.g = big.g',
    'SELECT big.g, COUNT(small.id) FROM big LEFT JOIN small ON small.g = big.g GROUP BY big.g',
    'SELECT big.id FROM big JOIN small ON small.g = big.g AND small.id > 50',
    # The star lists the merged columns first (SQL-92); SQLite keeps the left order, so name the columns.
    'SELECT k, a.id, a.v, b.id, b.w FROM a RIGHT JOIN b USING (k)',
    'SELECT k, a.id, a.v, b.id, b.w FROM a FULL JOIN b USING (k)',
    'SELECT k, a.k, b.k, a.v, b.w FROM a FULL JOIN b USING (k)',
    'SELECT k, COUNT(*) FROM a FULL JOIN b USING (k) GROUP BY k',
    'SELECT id, k, v, w FROM a NATURAL RIGHT JOIN b',
    'SELECT id, k, v, w FROM a NATURAL FULL JOIN b',
    'SELECT k, id, v FROM e NATURAL RIGHT JOIN a',
    'SELECT a.id, c.z, k FROM a LEFT JOIN b USING (k) FULL JOIN c USING (k)',
    'SELECT k, a.id, b.id, c.z FROM a FULL JOIN b USING (k) LEFT JOIN c USING (k)',
    'SELECT k, a.id, b.id, c.z FROM a FULL JOIN b USING (k) FULL JOIN c USING (k)',
    'SELECT k, a.id, c.z FROM a LEFT JOIN b USING (k) RIGHT JOIN c USING (k)',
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
        if a[0] != b[0]:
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
