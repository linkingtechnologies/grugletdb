#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Python grugletdb.sql.integrity.check against PHP Integrity::check on the same local stores.

A healthy store must give the same report (tables, rows, indexes, entries, guards, visible keys) and every injected
logical fault must be rejected by both with an error containing the same reason.

Usage: integrity_cross.py [--php PATH] [--php-arg ARG]...
"""
import argparse
import base64
import json
import os
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.sql import integrity  # noqa: E402
from grugletdb.sql import values as Values  # noqa: E402
from grugletdb.sql.connection import Connection  # noqa: E402
from grugletdb.storage import canonical_json, writer  # noqa: E402

FAULTS = [('missing_entry', 'Missing index entry'), ('missing_guard', 'Missing index entry'),
          ('orphan', 'Orphan row'), ('mapping', 'Missing index name'), ('bad_tuple', 'Index tuple mismatch'),
          ('rowid', 'Primary key/ROWID mismatch'), ('dangling', 'Dangling index entry'),
          ('notnull', 'NOT NULL violated')]


def fixture(path):
    c = Connection(writer.open_database(path))
    c.execute(b'CREATE TABLE t(id INTEGER PRIMARY KEY, v TEXT UNIQUE, n INTEGER NOT NULL)')
    c.execute(b'CREATE INDEX ix ON t(n,v)')
    c.execute(b"INSERT INTO t VALUES(1,'01',1),(2,'1',2),(3,NULL,3)")
    c.execute(b'UPDATE t SET n=4 WHERE id=2')
    c.execute(b'DELETE FROM t WHERE id=3')
    c.execute(b'CREATE TABLE p(id INTEGER PRIMARY KEY)')
    c.execute(b'CREATE TABLE c(id INTEGER PRIMARY KEY, p INTEGER REFERENCES p(id), CHECK(id>0))')
    c.execute(b'INSERT INTO p VALUES(7)')
    c.execute(b'INSERT INTO c VALUES(1,7),(2,NULL)')
    c.execute(b'CREATE TABLE a(id INTEGER PRIMARY KEY AUTOINCREMENT, x)')
    c.execute(b'INSERT INTO a(x) VALUES(1),(2)')
    return writer.open_database(path)


def inject(db, fault):
    t = db.begin()
    rows = dict(t.rows())
    pick = lambda pre: next(k for k in rows if k.startswith(pre))  # noqa: E731
    x, u, r = pick(b'sql:o1:'), pick(b'sql:u:'), next(k for k in rows if k.startswith(b'sql:r:') and rows[k].count(b'\x01') >= 2 and b'\x03' in rows[k])
    if fault == 'missing_entry':
        t.delete(x)
    elif fault == 'missing_guard':
        t.delete(u)
    elif fault == 'orphan':
        t.put(b'sql:r:' + b'f' * 32 + b':8000000000000001', rows[r])
    elif fault == 'mapping':
        t.delete(b'sql:i:' + b'ix'.hex().encode())
    elif fault == 'bad_tuple':
        t.delete(x)
        t.put(x[:40] + b'ff:' + x[-16:], b'')
    elif fault == 'rowid':
        row = Values.decode_row(rows[r])
        row[0] = 999
        t.put(r, Values.encode_row(row))
    elif fault == 'dangling':
        t.put(x[:-16] + b'f' * 16, b'')
    elif fault == 'notnull':
        row = Values.decode_row(rows[r])
        row[2] = None
        t.put(r, Values.encode_row(row))
    t.commit()


def corrupt_run(db, fault):
    """Rewrite the first run descriptor of HEAD with one physical fault (the PHP test's rewrite())."""
    store = db.store
    head = store.head()
    m = json.loads(store.get(head))
    desc = json.loads(store.get(m['state']['run_refs'][0]))
    r = desc['run']
    if fault == 'count':
        r['count'] += 1
    elif fault == 'bounds':
        r['min'] = '00'
    elif fault == 'bloom':
        r['bloom'] = base64.b64encode(b'\0' * 8).decode()
    elif fault == 'block_bounds':
        r['blocks'][0]['max'] = 'ff'
    elif fault == 'block_magic':
        r['blocks'][0]['id'] = store.put(b'BROKEN')
    m['state']['run_refs'][0] = store.put(canonical_json.encode_bytes(desc))
    store.compare_and_swap(head, store.put(canonical_json.encode_bytes(m)))


PHYSICAL = [('count', 'Run bounds/count'), ('bounds', 'Run bounds/count'), ('bloom', 'Bloom false negative'),
            ('block_bounds', 'Block bounds'), ('block_magic', 'Block magic')]


def php_report(php, path):
    out = subprocess.run([*php, str(HERE / 'integrity_php.php'), path], capture_output=True, text=True, check=True)
    return json.loads(out.stdout.strip().splitlines()[-1])


def py_report(db):
    try:
        r = integrity.check(db, True)
    except writer.StorageError as e:
        return {'ok': False, 'error': str(e)}
    r.pop('seconds')
    return r


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--php', default=os.environ.get('PHP', 'php'))
    p.add_argument('--php-arg', action='append', default=[])
    a = p.parse_args()
    php = [a.php, *(a.php_arg or ['-n', *json.loads(os.environ.get('GRUGLETDB_PHP_FLAGS', '[]'))])]
    work = Path(tempfile.mkdtemp(prefix='gdb-integrity-'))
    try:
        path = str(work / 'ok')
        db = fixture(path)
        got, want = py_report(db), php_report(php, path)
        if got != want or not got['ok'] or got['rows'] < 6:
            raise AssertionError('healthy store: python %s != php %s' % (got, want))
        print('PASS healthy store', got)
        for fault, reason in FAULTS + PHYSICAL:
            path = str(work / fault)
            db = fixture(path)
            (inject if (fault, reason) in FAULTS else corrupt_run)(db, fault)
            got, want = py_report(db), php_report(php, path)
            if got['ok'] or want['ok'] or reason not in got['error'] or reason not in want['error']:
                raise AssertionError('%s: python %s, php %s' % (fault, got, want))
            print('PASS rejects', fault, '-', got['error'])
    except Exception as e:  # noqa: BLE001
        print('FAIL', type(e).__name__, e)
        sys.exit(1)
    finally:
        shutil.rmtree(work, ignore_errors=True)
    print('PASS integrity cross: python and php agree on %d scenarios' % (len(FAULTS) + len(PHYSICAL) + 1))


if __name__ == '__main__':
    main()
