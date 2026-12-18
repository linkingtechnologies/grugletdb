#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Cross-language SQL check: PHP writes tables, indexes and views; the independent Python reader must see
identical rows and must be able to rebuild every O1 index entry byte for byte.

Usage: cross_sql_read.py [--php PATH_TO_PHP] [--php-arg ARG]...
"""
import argparse
import json
import os
import shutil
import struct
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.storage import reader  # noqa: E402
from grugletdb.storage import sqlreader  # noqa: E402


def untag(t):
    if t[0] == 'n':
        return None
    if t[0] == 'i':
        return int(t[1])
    if t[0] == 'r':
        return struct.unpack('>d', bytes.fromhex(t[1]))[0]
    if t[0] == 'b':
        return sqlreader.Blob(bytes.fromhex(t[1]))
    return bytes.fromhex(t[1])


def same(a, b):
    if isinstance(a, float) and isinstance(b, float):
        return struct.pack('>d', a) == struct.pack('>d', b)  # also tells 0.0 from -0.0
    return a == b and type(a) is type(b)


def fail(msg):
    print('FAIL', msg)
    sys.exit(1)


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--php', default=os.environ.get('PHP', 'php'))
    p.add_argument('--php-arg', action='append', default=[])
    args = p.parse_args()
    php_args = args.php_arg or ['-n', *([] if subprocess.Popen.__init__.__name__ == '_with_flags' else json.loads(os.environ.get('GRUGLETDB_PHP_FLAGS', '[]')))]
    work = Path(tempfile.mkdtemp(prefix='gdb-sql-'))
    try:
        out = work / 'expected.json'
        done = subprocess.run([args.php, *php_args, str(ROOT / 'spec' / 'conformance' / 'cross_sql_generate.php'),
                               str(work / 'db'), str(out)], capture_output=True, text=True)
        if done.returncode:
            fail('PHP generator failed\n' + done.stdout + done.stderr)
        doc = json.loads(out.read_text())
        snap = reader.open_head(work / 'db')
        if snap.manifest_id != doc['head']:
            fail('head mismatch')
        sql = sqlreader.SqlReader(snap)
        tables = sql.tables()
        if sorted(tables) != sorted(doc['tables']):
            fail('table list %r' % sorted(tables))
        checked = 0
        for name, expected in doc['tables'].items():
            schema = tables[name]
            got = list(sql.rows(schema))
            if len(got) != len(expected):
                fail('%s: %d rows, expected %d' % (name, len(got), len(expected)))
            for (rowid, row), exp in zip(got, expected):
                want = [untag(t) for t in exp]
                if not all(same(a, b) for a, b in zip([rowid] + row, want)) or len(row) + 1 != len(want):
                    fail('%s: row %d differs: %r vs %r' % (name, rowid, row, want))
            problems = sql.check_indexes(schema)
            if problems:
                fail('%s: %s' % (name, '; '.join(problems)))
            checked += len(got)
        names = {i['name'] for s in tables.values() for i in s['indexes']}
        for n in doc['indexes']:
            if n not in names:
                fail('missing index ' + n)
        if sorted(sql.views()) != sorted(doc['views']):
            fail('views')
        print('PASS sql: %d rows in %d tables, %d indexes rebuilt identically' % (
            checked, len(tables), sum(len(s['indexes']) for s in tables.values())))
    finally:
        shutil.rmtree(work, ignore_errors=True)


if __name__ == '__main__':
    main()
