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
from grugletdb.sql.statementir import MySQLDialect  # noqa: E402
from grugletdb.sql.values import SqlError  # noqa: E402


def php_json(x):
    if isinstance(x, dict):
        return [] if not x else {k: php_json(v) for k, v in x.items()}
    if isinstance(x, (list, tuple)):
        return [php_json(v) for v in x]
    if isinstance(x, str):
        return ''.join('\ufffd' if '\udc80' <= c <= '\udcff' else c for c in x)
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


def main():
    end_to_end()
    argv = sys.argv[1:]
    php, args, mutations = os.environ.get('PHP', 'php'), [], '4'
    while argv:
        a = argv.pop(0)
        if a == '--php':
            php = argv.pop(0)
        elif a == '--php-arg':
            args.append(argv.pop(0))
        elif a == '--mutations':
            mutations = argv.pop(0)
    done = subprocess.run([php, *args, str(ROOT / 'spec' / 'conformance' / 'sqldialect_cases.php'), mutations],
                          capture_output=True)
    if done.returncode:
        print('FAIL: PHP generator failed\n' + done.stdout.decode('utf-8', 'replace')[:2000]
              + done.stderr.decode('utf-8', 'replace')[:2000])
        return 1
    cases = json.loads(done.stdout)['cases']
    dialect = MySQLDialect()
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
    print(('FAIL' if bad else 'PASS') + f': {len(cases) - bad}/{len(cases)} MySQL dialect cases match PHP'
          f' ({accepted} accepted, {len(cases) - accepted} rejected)')
    return 1 if bad else 0


sys.exit(main())
