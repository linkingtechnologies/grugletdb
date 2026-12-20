#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""SQL time travel (FOR SYSTEM_TIME AS OF): PHP and the Python engine agree on results and error messages.

One scenario is built with a deterministic clock (every commit gets its own microsecond) and run by both
runtimes; SQLite cannot be the oracle, so the expectations are written out below."""
import json, pathlib, re, subprocess, sys, tempfile
ROOT = pathlib.Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.sql.connection import Connection  # noqa: E402
from grugletdb.sql.statementir import MySQLDialect, Sql92Dialect  # noqa: E402
from grugletdb.storage import instant, writer  # noqa: E402

SNAP = "FOR SYSTEM_TIME AS OF SNAPSHOT '{snap:%s}'"


def snap(name):
    return SNAP % name


# A step is a dict; "expect" is a list of rows, or "!text": an error whose message contains text.
S = []


def sql(text, expect=None, dialect=None):
    S.append({'sql': text, 'expect': expect, **({'dialect': dialect} if dialect else {})})


def mark(name):
    S.append({'mark': name})


sql('CREATE TABLE orders(id INTEGER PRIMARY KEY, qty INT, note TEXT)')
mark('t0')
sql("INSERT INTO orders VALUES (1,10,'a'),(2,20,'b'),(3,30,'c')")
mark('t1')
sql('UPDATE orders SET qty = 200 WHERE id = 2')
mark('t2')
sql('CREATE INDEX orders_qty ON orders(qty)')
sql('CREATE VIEW big AS SELECT id, qty FROM orders WHERE qty >= 20')
mark('t3')
S.append({'cp': 'cp1'})
sql('DELETE FROM orders WHERE id = 1')
mark('t4')
sql('CREATE TABLE cust(id INTEGER PRIMARY KEY, name TEXT)')
sql("INSERT INTO cust VALUES (1,'one'),(2,'two'),(3,'three')")
mark('t5')
sql("ALTER TABLE orders ADD COLUMN extra TEXT DEFAULT 'x'")
mark('t6')
sql('DROP TABLE cust')
mark('t6b')
sql('DROP VIEW big')
mark('t7')

# data changes: exact instant, one microsecond before, snapshot form
q = 'SELECT id, qty, note FROM orders FOR SYSTEM_TIME AS OF '
full1 = [[1, 10, 'a'], [2, 20, 'b'], [3, 30, 'c']]
sql(q + "TIMESTAMP '{ts:t1}' ORDER BY id", full1)
sql(q + "TIMESTAMP '{ts:t1:-1}' ORDER BY id", [])
sql(q + "TIMESTAMP '{ts:t1:999}' ORDER BY id", full1)
sql(q + "SNAPSHOT '{snap:t1}' ORDER BY id", full1)
sql(q + "SNAPSHOT '{snap:t2}' ORDER BY id", [[1, 10, 'a'], [2, 200, 'b'], [3, 30, 'c']])
sql(q + "TIMESTAMP '{ts:t4}' ORDER BY id", [[2, 200, 'b'], [3, 30, 'c']])
sql(q + "CHECKPOINT 'cp1' ORDER BY id", [[1, 10, 'a'], [2, 200, 'b'], [3, 30, 'c']])
sql('SELECT COUNT(*), SUM(qty) FROM orders ' + snap('t1'), [[3, 60]])
sql('SELECT * FROM orders ' + snap('t5') + ' ORDER BY id', [[2, 200, 'b'], [3, 30, 'c']])
sql('SELECT * FROM orders ' + snap('t6') + ' ORDER BY id', [[2, 200, 'b', 'x'], [3, 30, 'c', 'x']])
sql('SELECT * FROM orders ORDER BY id', [[2, 200, 'b', 'x'], [3, 30, 'c', 'x']])
sql('SELECT o.id FROM orders FOR SYSTEM_TIME AS OF SNAPSHOT \'{snap:t2}\' AS o WHERE o.qty = 200', [[2]])
sql('SELECT o.id FROM orders ' + snap('t2') + ' o WHERE o.qty > 100', [[2]])

# timestamp boundaries
sql("SELECT COUNT(*) FROM orders FOR SYSTEM_TIME AS OF TIMESTAMP '{ts:t7}'", [[2]])
sql("SELECT COUNT(*) FROM orders FOR SYSTEM_TIME AS OF TIMESTAMP '2999-01-01T00:00:00Z'", [[2]])
sql("SELECT COUNT(*) FROM orders FOR SYSTEM_TIME AS OF TIMESTAMP '2999-01-01T02:00:00+02:00'", [[2]])
sql("SELECT COUNT(*) FROM orders FOR SYSTEM_TIME AS OF TIMESTAMP '{ts:t0:-1}'", '!No commit at or before')
sql("SELECT COUNT(*) FROM orders FOR SYSTEM_TIME AS OF TIMESTAMP '1970-01-01T00:00:00Z'", '!No commit at or before')
sql("SELECT COUNT(*) FROM orders FOR SYSTEM_TIME AS OF TIMESTAMP '{ts:t0}'", [[0]])
sql("SELECT 1 FROM orders FOR SYSTEM_TIME AS OF TIMESTAMP 'yesterday'", '!Invalid TIMESTAMP')
sql("SELECT 1 FROM orders FOR SYSTEM_TIME AS OF TIMESTAMP '2023-11-14T22:13:20'", '!Invalid TIMESTAMP')
sql("SELECT 1 FROM orders FOR SYSTEM_TIME AS OF TIMESTAMP '2023-02-30T00:00:00Z'", '!Invalid TIMESTAMP')
sql("SELECT 1 FROM orders FOR SYSTEM_TIME AS OF SNAPSHOT 'abc'", '!Invalid SNAPSHOT')
sql("SELECT 1 FROM orders FOR SYSTEM_TIME AS OF CHECKPOINT 'no way'", '!Invalid CHECKPOINT')
sql("SELECT 1 FROM orders FOR SYSTEM_TIME AS OF CHECKPOINT 'nope'", '!Unknown checkpoint: nope')
sql("SELECT 1 FROM orders FOR SYSTEM_TIME AS OF SNAPSHOT '" + '0' * 64 + "'", '!Snapshot not available')
sql("SELECT 1 FROM orders FOR SYSTEM_TIME AS OF VERSION 3", '!Expected TIMESTAMP')
sql("SELECT 1 FROM orders FOR SYSTEM_TIME AS OF TIMESTAMP 5", '!Expected a quoted string')

# catalog as of the snapshot: indexes, views, dropped tables
sql('SELECT id, qty FROM big ' + snap('t3') + ' ORDER BY id', [[2, 200], [3, 30]])
sql('SELECT id, qty FROM big ' + snap('t2'), '!big')
sql('SELECT id, qty FROM big', '!big')
sql('SELECT name FROM cust ' + snap('t5') + ' ORDER BY id', [['one'], ['two'], ['three']])
sql('SELECT name FROM cust ' + snap('t7'), '!cust')
sql('SELECT name FROM cust', '!cust')
sql('SELECT id FROM orders ' + snap('t3') + ' WHERE qty = 200', [[2]])
sql('EXPLAIN QUERY PLAN SELECT id FROM orders ' + snap('t3') + ' WHERE qty = 200')
sql('EXPLAIN QUERY PLAN SELECT id FROM orders ' + snap('t2') + ' WHERE qty = 200')
sql('SELECT extra FROM orders ' + snap('t5'), '!extra')

# joins, subqueries, CTEs, mixing
sql('SELECT o.id, c.name FROM orders ' + snap('t5') + ' o JOIN cust ' + snap('t5') + ' c ON c.id = o.id ORDER BY o.id',
    [[2, 'two'], [3, 'three']])
sql("SELECT o.id, c.name FROM orders FOR SYSTEM_TIME AS OF TIMESTAMP '{ts:t5}' o JOIN cust " + snap('t5')
    + ' c ON c.id = o.id ORDER BY o.id', [[2, 'two'], [3, 'three']])
sql('SELECT o.id FROM orders ' + snap('t5') + ' o JOIN cust ' + snap('t4') + ' c ON c.id = o.id',
    '!must resolve to the same snapshot')
sql('SELECT o.id FROM orders ' + snap('t5') + ' o JOIN cust c ON c.id = o.id', '!cannot be mixed')
sql('SELECT o.id FROM orders o JOIN cust ' + snap('t5') + ' c ON c.id = o.id', '!cannot be mixed')
sql('SELECT id FROM orders ' + snap('t5') + ' WHERE qty > (SELECT AVG(qty) FROM orders ' + snap('t5') + ')', [[2]])
sql('SELECT id FROM orders ' + snap('t5') + ' WHERE id IN (SELECT id FROM cust)', '!cannot be mixed')
sql('WITH x AS (SELECT * FROM orders ' + snap('t5') + ') SELECT COUNT(*) FROM x', [[2]])
sql('WITH x AS (SELECT * FROM orders) SELECT COUNT(*) FROM x', [[2]])
sql('WITH x AS (SELECT id FROM orders ' + snap('t5') + ') SELECT x.id, c.name FROM x JOIN cust ' + snap('t5')
    + ' c ON c.id = x.id ORDER BY x.id', [[2, 'two'], [3, 'three']])
sql('SELECT id FROM orders ' + snap('t5') + ' UNION SELECT id FROM cust ' + snap('t5') + ' ORDER BY 1',
    [[1], [2], [3]])
sql('SELECT x.n FROM (SELECT COUNT(*) AS n FROM orders ' + snap('t1') + ') x', [[3]])
sql('SELECT COUNT(*) FROM orders ' + snap('t1') + ', (SELECT 1) s', [[3]])
sql('SELECT 1 FROM (SELECT 1) ' + snap('t1'), '!tables and views only')
sql('SELECT 1 FROM pragma_user_version() ' + snap('t1'), '!tables and views only')

# writes and definitions never take the clause
sql('INSERT INTO orders(id, qty) SELECT id, qty FROM orders ' + snap('t1'), '!only allowed in SELECT')
sql('CREATE VIEW v1 AS SELECT * FROM orders ' + snap('t1'), '!only allowed in SELECT')
sql('CREATE TABLE copy AS SELECT * FROM orders ' + snap('t1'), '!only allowed in SELECT')
sql('UPDATE orders SET qty = (SELECT MAX(qty) FROM orders ' + snap('t1') + ')', '!only allowed in SELECT')
sql('DELETE FROM orders WHERE id IN (SELECT id FROM orders ' + snap('t1') + ')', '!only allowed in SELECT')
sql('UPDATE orders ' + snap('t1') + ' SET qty = 1', '!')
sql('SELECT COUNT(*) FROM orders', [[2]])

# other dialects reject the extension
q92 = "SELECT id FROM orders FOR SYSTEM_TIME AS OF TIMESTAMP '2999-01-01T00:00:00Z'"
sql(q92, '!not supported by this SQL dialect', 'sql92')
sql("SELECT id FROM orders FOR SYSTEM_TIME AS OF SNAPSHOT '{snap:t1}'", '!not supported by this SQL dialect', 'sql92')
sql(q92, '!not supported by this SQL dialect', 'mysql')
sql("SELECT id FROM orders FOR SYSTEM_TIME AS OF SNAPSHOT '{snap:t1}'", '!not supported by this SQL dialect', 'mysql')
sql('SELECT COUNT(*) FROM orders', [[2]], 'sql92')

# an open transaction: pending writes are not seen by the past snapshot, and stay pending
sql('BEGIN')
sql("INSERT INTO orders(id, qty, note) VALUES (9, 900, 'p')")
sql('SELECT COUNT(*) FROM orders ' + snap('t5'), [[2]])
sql('SELECT COUNT(*) FROM orders ' + snap('t1'), [[3]])
sql('SELECT COUNT(*) FROM orders', [[3]])
sql('SELECT COUNT(*) FROM orders ' + snap('t5') + ' WHERE id = 9', [[0]])
sql('ROLLBACK')
sql('SELECT COUNT(*) FROM orders', [[2]])

# history introspection
S.append({'history': 100})
S.append({'history': 2})
sql('SELECT snapshot FROM grugletdb_history(1)', [['{snap:t7}']])
sql('SELECT parent FROM grugletdb_history(1)', [['{snap:t6b}']])
sql('SELECT COUNT(*) FROM grugletdb_history(2)', [[2]])
sql('SELECT COUNT(*) FROM grugletdb_history(100) WHERE snapshot = \'{snap:t1}\'', [[1]])
sql('SELECT time FROM grugletdb_history(1)', [['{ts:t7}']])
sql('SELECT time_us FROM grugletdb_history(2) ORDER BY time_us', [['{us:t6b}'], ['{us:t7}']])
sql('SELECT * FROM grugletdb_history(0)', '!positive integer')
sql('SELECT * FROM grugletdb_history(1, 2)', '!at most one argument')
sql('SELECT snapshot FROM orders ' + snap('t5') + ', grugletdb_history(1)', [['{snap:t7}'], ['{snap:t7}']])
S.append({'history': 0, 'expect': '!limit must be at least 1'})

# garbage collection: collected snapshots give a clear error, checkpointed history stays readable
S.append({'gc': 2})
sql('SELECT COUNT(*) FROM orders ' + snap('t1'), '!Snapshot not available: history was collected')
sql('SELECT COUNT(*) FROM orders FOR SYSTEM_TIME AS OF TIMESTAMP \'{ts:t1}\'',
    '!Snapshot not available: history was collected')
sql('SELECT COUNT(*) FROM orders FOR SYSTEM_TIME AS OF TIMESTAMP \'{ts:t2}\'',
    '!Snapshot not available: history was collected')
sql('SELECT COUNT(*) FROM orders ' + snap('t3'), [[3]])
sql("SELECT COUNT(*) FROM orders FOR SYSTEM_TIME AS OF CHECKPOINT 'cp1'", [[3]])
sql('SELECT COUNT(*) FROM orders FOR SYSTEM_TIME AS OF TIMESTAMP \'{ts:t5}\'', [[2]])
sql('SELECT COUNT(*) FROM orders FOR SYSTEM_TIME AS OF TIMESTAMP \'{ts:t7}\'', [[2]])
sql('SELECT COUNT(*) FROM orders', [[2]])


def fill(text, marks):
    def one(m):
        mk = marks[m.group(2)]
        if m.group(1) == 'snap':
            return mk['snapshot']
        if m.group(1) == 'us':
            return str(mk['time_us'])
        return instant.format(mk['time_us'] + int(m.group(3) or 0))
    return re.sub(r'\{(snap|ts|us):(\w+)(?::(-?\d+))?\}', one, text)


def fill_rows(rows, marks):
    return [[int(fill(c, marks)) if isinstance(c, str) and c.startswith('{us:') else fill(c, marks)
             if isinstance(c, str) else c for c in row] for row in rows]


def php(d):
    return json.loads(subprocess.check_output(['php', '-n', str(ROOT / 'tests/sql/time_travel_runner.php'), d],
                                              input=json.dumps({'steps': S}), text=True, timeout=300))


def python(d):
    store = writer.LocalStore(d)
    db = writer.Database(store, writer.BinaryLsm(store, 16384, 262144), writer.DeterministicClock(), 0, 64,
                         group_commit=True, compact_threshold=0)
    connections = {'native': Connection(db), 'sql92': Connection(db, Sql92Dialect()),
                   'mysql': Connection(db, MySQLDialect())}
    marks, out = {}, []
    for step in S:
        try:
            if 'mark' in step:
                marks[step['mark']] = db.history(1)[0]
                out.append({'status': 'ok'})
            elif 'cp' in step:
                store.create_checkpoint(step['cp'])
                out.append({'status': 'ok'})
            elif 'gc' in step:
                db.collect(step['gc'])
                out.append({'status': 'ok'})
            elif 'history' in step:
                h = db.history(step['history'])
                chain = all(e['parent'] == h[i + 1]['snapshot'] for i, e in enumerate(h[:-1]))
                out.append({'status': 'ok', 'rows': [[len(h), [e['time_us'] for e in h], [e['time'] for e in h], chain]]})
            else:
                r = connections[step.get('dialect', 'native')].execute(fill(step['sql'], marks).encode())
                out.append({'status': 'ok', 'rows': [[c.decode() if isinstance(c, bytes) else c for c in row]
                                                     for row in r.rows]})
        except Exception as e:  # noqa: BLE001
            out.append({'status': 'error', 'message': str(e)})
    return {'steps': out, 'marks': marks}


failed = 0


def ids(result, marks):
    """Snapshot ids depend on the writer (transaction ids differ), so they are compared by the mark they name."""
    names = {m['snapshot']: '<' + k + '>' for k, m in marks.items()}
    return json.loads(re.sub(r'[0-9a-f]{64}', lambda m: names.get(m.group(0), m.group(0)), json.dumps(result)))


def check(label, got, marks):
    global failed
    for step, res in zip(S, got):
        want = step.get('expect')
        text = step.get('sql', next(iter(step.values())))
        bad = None
        if isinstance(want, str):
            if res['status'] != 'error' or want[1:] not in res.get('message', ''):
                bad = 'wanted error ' + want
        elif step.get('sql') is not None:
            if res['status'] != 'ok':
                bad = 'unexpected error'
            elif want is not None and res['rows'] != fill_rows(want, marks):
                bad = 'wanted ' + repr(fill_rows(want, marks))
        elif res['status'] != 'ok':
            bad = 'unexpected error'
        if bad:
            failed += 1
            print('MISMATCH', label, text, res, bad)


with tempfile.TemporaryDirectory() as d1, tempfile.TemporaryDirectory() as d2:
    php_run = php(d1 + '/db')
    py_run = python(d2 + '/db')
    for i, (a, b) in enumerate(zip(php_run['steps'], py_run['steps'])):
        if ids(a, php_run['marks']) != ids(b, py_run['marks']):
            failed += 1
            print('PHP/PYTHON DIFFER', json.dumps(S[i]), a, b)
    check('php', php_run['steps'], php_run['marks'])
    check('python', py_run['steps'], py_run['marks'])
    print('time travel:', 'PASS' if not failed else f'{failed} mismatches')
sys.exit(1 if failed else 0)
