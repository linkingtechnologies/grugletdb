"""Cross-check of MySQLDialect (python/grugletdb/sql/statementir.py) against the PHP MySQLDialect.
Usage: sqldialect_cross.py [--php PATH] [--php-arg ARG]... [--mutations N]
Every statement is compiled by both: the AST (as compact JSON) or the error message must agree.
"""
import json
import os
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.sql.statementir import MySQLDialect, Sql92Dialect  # noqa: E402
from grugletdb.sql.values import SqlError  # noqa: E402


def php_json(x):
    if isinstance(x, dict):
        return [] if not x else {k: php_json(v) for k, v in x.items()}
    if isinstance(x, (list, tuple)):
        return [php_json(v) for v in x]
    if isinstance(x, str):
        return x.encode('utf-8', 'surrogateescape').decode('utf-8', 'replace')
    return x


def dumps(x):
    return json.dumps(php_json(x), separators=(',', ':'), ensure_ascii=True)


def end_to_end():
    """tests/sql/mysql_dialect.php on a Python store: the frontend maps onto the native engine unchanged."""
    import shutil
    import tempfile
    from grugletdb.sql.connection import Connection
    from grugletdb.storage import writer
    tmp = tempfile.mkdtemp(prefix='gdbmy')
    try:
        path = os.path.join(tmp, 'db')
        db = Connection(writer.open_database(path), MySQLDialect())

        def ck(ok, label):
            if not ok:
                raise SystemExit('FAIL end to end: ' + label)

        ck(db.dialect_name() == 'mysql-subset', 'frontend identity')
        db.execute(b'CREATE TABLE `t`(`id` INTEGER PRIMARY KEY,`v` TEXT)')
        db.execute(b"INSERT INTO t VALUES(1,'START TRANSACTION'),(2,'IGNORE'),(3,'a''b')")
        db.execute(b'/* START TRANSACTION */ START /* ordinary */ TRANSACTION')
        db.execute(b'UPDATE t SET v=? WHERE id=?', [b'pending', 1])
        ck(db.query(b'SELECT v FROM t WHERE id=1').rows == [[b'pending']], 'transaction visibility')
        db.execute(b'ROLLBACK')
        ck(db.query(b'SELECT `v` FROM `t` ORDER BY `id` LIMIT ?,?', [1, 2]).rows == [[b'IGNORE'], [b"a'b"]],
           'limit order and quoting')
        ck(db.query(b'SELECT v FROM t WHERE id=1').rows == [[b'START TRANSACTION']], 'rollback')
        db.execute(b'START TRANSACTION')
        db.execute(b'UPDATE t SET v=? WHERE id=?', [b'committed', 1])
        db.execute(b'COMMIT')
        for bad in (b'INSERT IGNORE INTO t VALUES(1,2)', b'INSERT INTO t VALUES(1,2) ON DUPLICATE KEY UPDATE v=3',
                    b'SELECT "ambiguous"', b'SELECT 1 # comment', b'REPLACE INTO t VALUES(1,2)',
                    b'START TRANSACTION READ ONLY'):
            try:
                db.prepare(bad)
            except SqlError:
                continue
            raise SystemExit('FAIL end to end: accepted ' + repr(bad))
        ck(not db.in_transaction(), 'rejected statements do not start transactions')
        native = Connection(writer.open_database(path))
        ck(native.query(b'SELECT v FROM t WHERE id=1').rows == [[b'committed']], 'native reader')
        try:
            native.prepare(b'START TRANSACTION')
            raise SystemExit('FAIL end to end: default dialect accepts START TRANSACTION')
        except SqlError:
            pass
        print('ok end to end: MySQL frontend over the Python writer')
    finally:
        shutil.rmtree(tmp, ignore_errors=True)


def sql92_end_to_end():
    """The SQL-92 entry frontend over the Python writer: rewritten statements run on the native engine."""
    import shutil
    import tempfile
    from grugletdb.sql.connection import Connection
    from grugletdb.storage import writer
    tmp = tempfile.mkdtemp(prefix='gdb92')
    try:
        db = Connection(writer.open_database(os.path.join(tmp, 'db')), Sql92Dialect())

        def rows(sql):
            return [[c.decode() if isinstance(c, bytes) else c for c in r] for r in db.query(sql).rows]

        def ck(ok, label):
            if not ok:
                raise SystemExit('FAIL sql92 end to end: ' + label)

        ck(db.dialect_name() == 'sql92-entry', 'frontend identity')
        db.execute(b'CREATE TABLE emp(id INTEGER PRIMARY KEY, name VARCHAR(20), dept CHAR(3), hired DATE)')
        db.execute(b'CREATE TABLE dept(code CHAR(3) PRIMARY KEY)')
        db.execute(b"INSERT INTO emp VALUES (1,'  Ann ','ENG',DATE '2020-01-05'),(2,'Bob','OPS',DATE '2021-02-03')")
        db.execute(b"INSERT INTO dept VALUES ('ENG')")
        ck(rows(b'SELECT CHAR_LENGTH(name), OCTET_LENGTH(name) FROM emp ORDER BY id') == [[6, 6], [3, 3]], 'lengths')
        ck(rows(b'SELECT SUBSTRING(name FROM 3 FOR 2), SUBSTRING(name FROM 3) FROM emp ORDER BY id')
           == [['An', 'Ann '], ['b', 'b']], 'substring')
        ck(rows(b"SELECT TRIM(BOTH ' ' FROM name), TRIM(LEADING ' ' FROM name), TRIM(TRAILING FROM name) "
                b"FROM emp WHERE id=1") == [['Ann', 'Ann ', '  Ann']], 'trim')
        ck(rows(b"SELECT POSITION('n' IN name) FROM emp ORDER BY id") == [[4], [0]], 'position')
        ck(rows(b"SELECT name FROM emp WHERE hired = DATE '2021-02-03'") == [['Bob']], 'typed literal')
        ck(rows(b'SELECT id FROM emp WHERE dept = ANY (SELECT code FROM dept)') == [[1]], '= ANY')
        ck(rows(b'SELECT id FROM emp WHERE dept <> ALL (SELECT code FROM dept)') == [[2]], '<> ALL')
        ck(rows(b'SELECT id FROM emp ORDER BY id DESC FETCH FIRST 1 ROWS ONLY') == [[2]], 'fetch first')
        db.execute(b'START TRANSACTION')
        db.execute(b'DELETE FROM emp')
        db.execute(b'ROLLBACK WORK')
        ck(rows(b'SELECT COUNT(*) FROM emp') == [[2]], 'rollback work')
        ck(rows(b'SELECT id FROM emp WHERE id >= ALL (SELECT id FROM emp)') == [[2]], '>= ALL')
        ck(rows(b'SELECT id FROM emp WHERE id > ALL (SELECT id FROM emp)') == [], '> ALL')
        ck(rows(b'SELECT id FROM emp WHERE id < ANY (SELECT id FROM emp)') == [[1]], '< ANY')
        db.execute(b'CREATE TABLE ca(id INTEGER PRIMARY KEY, x INT, y TEXT)')
        db.execute(b'CREATE TABLE cb(y TEXT, z INT, x INT)')
        db.execute(b"INSERT INTO ca VALUES (1,10,'p'),(2,20,'q'),(3,10,'p')")
        db.execute(b"INSERT INTO cb VALUES ('p',5,10),('r',6,30)")
        ck(rows(b'SELECT * FROM ca UNION CORRESPONDING SELECT * FROM cb') == [[10, 'p'], [20, 'q'], [30, 'r']], 'union corr')
        ck(rows(b'SELECT * FROM ca UNION ALL CORRESPONDING SELECT * FROM cb')
           == [[10, 'p'], [20, 'q'], [10, 'p'], [10, 'p'], [30, 'r']], 'union all corr')
        ck(rows(b'SELECT * FROM ca INTERSECT CORRESPONDING BY (x) SELECT * FROM cb') == [[10]], 'intersect corr by')
        ck(rows(b'SELECT * FROM ca EXCEPT CORRESPONDING SELECT * FROM cb') == [[20, 'q']], 'except corr')
        try:
            db.query(b'SELECT id FROM ca UNION CORRESPONDING SELECT z FROM cb')
            ck(False, 'corr without common column')
        except SqlError:
            pass
        db.execute(b'CREATE VIEW ev AS SELECT id FROM emp')
        try:
            db.execute(b'DROP TABLE emp RESTRICT')
            raise SystemExit('FAIL sql92 end to end: RESTRICT dropped a table with a view')
        except SqlError:
            pass
        db.execute(b'DROP VIEW ev CASCADE')
        db.execute(b'CREATE TABLE l(k INTEGER, a INTEGER, c INTEGER)')
        db.execute(b'CREATE TABLE r(k INTEGER, b INTEGER, c INTEGER)')
        db.execute(b'CREATE TABLE s(k INTEGER, d INTEGER)')
        db.execute(b'INSERT INTO l VALUES (1,10,100),(2,20,200),(3,30,300)')
        db.execute(b'INSERT INTO r VALUES (1,11,100),(2,22,999),(4,44,400)')
        db.execute(b'INSERT INTO s VALUES (1,5),(3,6)')
        ck(rows(b'SELECT * FROM l JOIN r USING (k) ORDER BY k') == [[1, 10, 100, 11, 100], [2, 20, 200, 22, 999]],
           'USING star')
        ck(rows(b'SELECT * FROM l NATURAL JOIN r') == [[1, 100, 10, 11]], 'NATURAL star')
        ck(rows(b'SELECT k, a, b FROM l LEFT JOIN r USING (k) ORDER BY k') == [[1, 10, 11], [2, 20, 22], [3, 30, None]],
           'LEFT USING')
        ck(rows(b'SELECT * FROM l JOIN r USING (k) JOIN s USING (k)') == [[1, 10, 100, 11, 100, 5]], 'chained USING')
        ck(rows(b'SELECT COUNT(*) FROM s NATURAL JOIN emp') == [[4]], 'NATURAL without common columns')
        for bad in (b'SELECT c FROM l JOIN r USING (k)', b'SELECT * FROM l JOIN r USING (a)',
                    b'CREATE VIEW nv AS SELECT * FROM l NATURAL JOIN s'):
            try:
                db.execute(bad)
            except SqlError:
                continue
            raise SystemExit('FAIL sql92 end to end: accepted ' + repr(bad))
        for bad in (b"SELECT DATE '2020-13-01'", b'DROP SCHEMA s CASCADE',
                    b'CREATE VIEW bv AS SELECT id FROM emp WHERE id > ALL (SELECT id FROM emp)',
                    b'PRAGMA table_info(emp)', b'INSERT OR REPLACE INTO dept VALUES (1)',
                    b'GRANT SELECT ON emp TO PUBLIC'):
            try:
                db.prepare(bad)
            except SqlError:
                continue
            raise SystemExit('FAIL sql92 end to end: accepted ' + repr(bad))
        print('ok sql92 end to end: SQL-92 entry frontend over the Python writer')
    finally:
        shutil.rmtree(tmp, ignore_errors=True)


def main():
    argv = sys.argv[1:]
    php, args, mutations, sql92 = os.environ.get('PHP', 'php'), [], '4', False
    while argv:
        a = argv.pop(0)
        if a == '--php':
            php = argv.pop(0)
        elif a == '--php-arg':
            args.append(argv.pop(0))
        elif a == '--mutations':
            mutations = argv.pop(0)
        elif a == '--sql92':
            sql92 = True
    sql92_end_to_end() if sql92 else end_to_end()
    done = subprocess.run([php, *args, str(ROOT / 'spec' / 'conformance' / 'sqldialect_cases.php'), mutations]
                          + (['sql92'] if sql92 else []), capture_output=True)
    if done.returncode:
        print('FAIL: PHP generator failed\n' + done.stdout.decode('utf-8', 'replace')[:2000]
              + done.stderr.decode('utf-8', 'replace')[:2000])
        return 1
    cases = json.loads(done.stdout)['cases']
    dialect = Sql92Dialect() if sql92 else MySQLDialect()
    bad = accepted = 0
    for c in cases:
        sql = bytes.fromhex(c['sql'])
        try:
            got = {'ast': json.loads(dumps(dialect.compile(sql)))}
        except SqlError as e:
            got = {'err': str(e)}
        except RecursionError:
            got = {'err': 'python recursion'}
        want = {k: v for k, v in c.items() if k != 'sql'}
        accepted += 'ast' in want
        if dumps(got) != dumps(want):
            bad += 1
            if bad <= 8:
                print('MISMATCH', sql[:300])
                print('   php:', dumps(want)[:600])
                print('   py: ', dumps(got)[:600])
    print(('FAIL' if bad else 'PASS') + f': {len(cases) - bad}/{len(cases)} '
          f'{"SQL-92 entry" if sql92 else "MySQL"} dialect cases match PHP'
          f' ({accepted} accepted, {len(cases) - accepted} rejected)')
    return 1 if bad else 0


sys.exit(main())
