#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Updatable views and WITH CHECK OPTION (sql92-entry dialect): PHP and the Python engine agree, and the final state is the expected one."""
import json, pathlib, subprocess, sys, tempfile
ROOT = pathlib.Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.sql.connection import Connection  # noqa: E402
from grugletdb.sql.statementir import Sql92Dialect  # noqa: E402
from grugletdb.storage import writer  # noqa: E402

# (statement, expected status); the SELECTs at the end are checked against EXPECT.
STEPS = [
    ('CREATE TABLE t(id INTEGER PRIMARY KEY, a INT, b TEXT DEFAULT \'d\')', 'ok'),
    ("INSERT INTO t VALUES (1,10,'x'),(2,20,'y'),(3,30,'z')", 'ok'),
    ('CREATE VIEW v(k,n) AS SELECT id, a FROM t WHERE a >= 20 WITH CHECK OPTION', 'ok'),
    ('CREATE VIEW loc AS SELECT * FROM t WHERE a < 25 WITH LOCAL CHECK OPTION', 'ok'),
    ('CREATE VIEW plain AS SELECT id, a AS qty FROM t WHERE a > 5', 'ok'),
    ('CREATE VIEW derived AS SELECT id, a + 1 AS c FROM t', 'ok'),
    ('CREATE VIEW grouped AS SELECT a, COUNT(*) AS n FROM t GROUP BY a', 'ok'),
    ('CREATE VIEW bad AS SELECT DISTINCT a FROM t WITH CHECK OPTION', 'error'),
    ('CREATE TABLE x(i INT) WITH CHECK OPTION', 'error'),
    ('INSERT INTO v(k,n) VALUES (4,40)', 'ok'),
    ('INSERT INTO v(k,n) VALUES (5,5)', 'error'),
    ('INSERT INTO v VALUES (6,60)', 'ok'),
    ('UPDATE v SET n = n + 1 WHERE k = 2', 'ok'),
    ('UPDATE v SET n = 1 WHERE k = 2', 'error'),
    ('UPDATE v SET n = 0 WHERE k = 1', 'ok'),
    ('UPDATE v SET a = 0', 'error'),
    ('DELETE FROM v WHERE n > 50', 'ok'),
    ("INSERT INTO loc(id, a, b) VALUES (7, 22, 'l')", 'ok'),
    ("INSERT INTO loc(id, a, b) VALUES (8, 99, 'l')", 'error'),
    ('INSERT INTO plain(id, qty) VALUES (9, 1)', 'ok'),
    ('UPDATE plain SET qty = qty * 2 WHERE id = 3', 'ok'),
    ('DELETE FROM plain WHERE qty = 14', 'ok'),
    ('DELETE FROM plain WHERE id IN (SELECT id FROM t WHERE a = 40)', 'error'),
    ('INSERT INTO derived VALUES (1, 1)', 'error'),
    ('UPDATE derived SET c = 1', 'error'),
    ('DELETE FROM derived WHERE c = 11', 'ok'),
    ('INSERT INTO grouped VALUES (1, 1)', 'error'),
    ('DELETE FROM grouped', 'error'),
    ('INSERT INTO nothing VALUES (1)', 'error'),
    ('SELECT id, a, b FROM t ORDER BY id', 'ok'),
    ('SELECT k, n FROM v ORDER BY k', 'ok'),
]
EXPECT = {
    'SELECT id, a, b FROM t ORDER BY id': [[2, 21, 'y'], [3, 60, 'z'], [4, 40, 'd'], [7, 22, 'l'], [9, 1, 'd']],
    'SELECT k, n FROM v ORDER BY k': [[2, 21], [3, 60], [4, 40], [7, 22]],
}


def php():
    cases = [{'id': 'v', 'steps': [s for s, _ in STEPS]}]
    data = json.loads(subprocess.check_output(['php', '-n', str(ROOT / 'tests/sql/sql92_runner.php')],
                                              input=json.dumps(cases), text=True, timeout=120))
    return [(s['status'], s.get('rows')) for s in data[0]['steps']]


def python():
    out = []
    with tempfile.TemporaryDirectory() as d:
        db = Connection(writer.open_database(d + '/db'), Sql92Dialect())
        for sql, _ in STEPS:
            try:
                r = db.execute(sql.encode())
                out.append(('ok', [[c.decode() if isinstance(c, bytes) else c for c in row] for row in r.rows]))
            except Exception:  # noqa: BLE001
                out.append(('error', None))
    return out


failed = 0
for name, got in (('php', php()), ('python', python())):
    for (sql, status), (state, rows) in zip(STEPS, got):
        if state != status or (sql in EXPECT and rows != EXPECT[sql]):
            failed += 1
            print('MISMATCH', name, sql, state, rows)
print('updatable views:', 'PASS' if not failed else f'{failed} mismatches')
sys.exit(1 if failed else 0)
