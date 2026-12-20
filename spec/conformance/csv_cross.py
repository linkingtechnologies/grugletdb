#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""grugletdb-csv-v1: PHP Csv and Python csvcodec must encode byte-identically and decode identically.

Fixed edge values (reals such as 1.0, 1e25, 5e-324, -0.0, 0.1, text that looks like numbers or blobs, binary, unicode,
newlines, huge integers) plus a seeded fuzz; every encoded row must round trip in both runtimes; malformed unquoted fields
must be rejected by both.

Usage: csv_cross.py [--php PATH] [--php-arg ARG]...
"""
import argparse
import base64
import json
import os
import random
import shutil
import struct
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb import csvcodec  # noqa: E402
from grugletdb.sql.values import Blob  # noqa: E402

REALS = [1.0, -1.0, 0.0, -0.0, 0.1, 0.2 + 0.1, 1e25, 1e16, 1e15, 123456789012345680.0, 1e-4, 1e-5, 5e-324, 2.2250738585072014e-308,
         1.7976931348623157e308, 1e22, 1e23, 4.35, 100.0, 0.5, 3.141592653589793, -2.5e-10, 9007199254740993.0, 1e300]
INTS = [0, 1, -1, 9223372036854775807, -9223372036854775808, 42, 1000000, -17]
TEXTS = [b'', b' ', b'a', b'a b', b' a', b'a ', b'a,b', b'a"b', b'"', b'a\nb', b'a\r\nb', b'\r', b'1', b'-1', b'+1', b'1.5',
         b'1e5', b'.5', b'-.5', b'x\'00\'', b'x\'zz\'', b'X\'00\'', b'abc', b'NULL', b'\xc3\xa9\xe2\x82\xac\xf0\x9f\x98\x80',
         b'\xff\xfe\x00\x01', b'0', b'007', b'12345678901234567890', b'1_000', b'inf', b'nan', b'-', b'+', b'.', b'e5', b'\t']


def typed(v):
    if v is None:
        return ['n']
    if isinstance(v, bool):
        raise TypeError
    if isinstance(v, int):
        return ['i', str(v)]
    if isinstance(v, float):
        return ['r', struct.pack('>d', v).hex()]
    if isinstance(v, Blob):
        return ['b', v.bytes.hex()]
    return ['s', bytes(v).hex()]


def php_run(php, mode, data):
    fd, name = tempfile.mkstemp(dir=os.environ.get('GDB_TMP'))
    os.close(fd)
    f = Path(name)
    try:
        f.write_bytes(data)
        out = subprocess.run([*php, str(HERE / 'csv_php.php'), mode, str(f)], capture_output=True, check=True).stdout
        return json.loads(out.decode().strip().splitlines()[-1])
    finally:
        f.unlink()


def fuzz(rng, n):
    rows = []
    for _ in range(n):
        row = []
        for _ in range(rng.randint(1, 5)):
            k = rng.randint(0, 6)
            if k == 0:
                row.append(None)
            elif k == 1:
                row.append(rng.choice([rng.randint(-2**63, 2**63 - 1), rng.randint(-1000, 1000)]))
            elif k == 2:
                row.append(struct.unpack('>d', bytes(rng.randrange(256) for _ in range(8)))[0])
            elif k == 3:
                row.append(rng.choice(REALS) * rng.choice([1, 10, 1e-7, 1e9]))
            elif k == 4:
                row.append(Blob(bytes(rng.randrange(256) for _ in range(rng.randint(0, 12)))))
            elif k == 5:
                row.append(rng.choice(TEXTS))
            else:
                alphabet = b'ab ,"\r\n01x\'.-+e\xc3\xa9\x00\xff'
                row.append(bytes(rng.choice(alphabet) for _ in range(rng.randint(0, 10))))
        rows.append([v for v in row if not (isinstance(v, float) and v != v)] or [None])
    return rows


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--php', default=os.environ.get('PHP', 'php'))
    p.add_argument('--php-arg', action='append', default=[])
    a = p.parse_args()
    php = [a.php, *(a.php_arg or ['-n', *json.loads(os.environ.get('GRUGLETDB_PHP_FLAGS', '[]'))])]
    work = tempfile.mkdtemp(prefix='gdb-csv-')
    os.environ['GDB_TMP'] = work
    try:
        rng = random.Random(20240607)
        rows = [[r] for r in REALS] + [[i] for i in INTS] + [[t] for t in TEXTS] + [[Blob(b''), Blob(b'\x00\xffAb'), None, None]]
        rows += [[None], [None, None], [b'', None, b'']] + fuzz(rng, 1500)
        rows = [[(v if not isinstance(v, float) or v - v == 0 else 0.0) for v in r] for r in rows]
        want = [csvcodec.encode_row(r) for r in rows]
        got = php_run(php, 'encode', json.dumps([[typed(v) for v in r] for r in rows]).encode())
        for r, w, g in zip(rows, want, got):
            if base64.b64decode(g) != w:
                raise AssertionError('encode differs for %r: py %r php %r' % (r, w, base64.b64decode(g)))
        if len(got) != len(rows):
            raise AssertionError('row count')
        print('PASS encode byte-identical for %d rows' % len(rows))
        data = b''.join(want)
        decoded = csvcodec.decode(data)
        res = php_run(php, 'decode', data)
        if not res['ok'] or res['rows'] != [[typed(v) for v in r] for r in decoded]:
            raise AssertionError('decode differs')
        if [[typed(v) for v in r] for r in decoded] != [[typed(v) for v in r] for r in rows]:
            raise AssertionError('round trip differs (python)')
        print('PASS decode identical and lossless for %d rows' % len(rows))
        for bad in (b'1.\n', b'01\n', b'x\'0\'\n', b'1,\n2 3\n', b'"a\n', b'+1\n', b'1e5\n', b'-0\n', b'"a"b\n'):
            py_ok = True
            try:
                csvcodec.decode(bad)
            except csvcodec.CsvError:
                py_ok = False
            if py_ok or php_run(php, 'decode', bad)['ok']:
                raise AssertionError('malformed accepted: %r' % bad)
        print('PASS malformed input rejected by both')
    except Exception as e:  # noqa: BLE001
        print('FAIL', type(e).__name__, e)
        sys.exit(1)
    finally:
        shutil.rmtree(work, ignore_errors=True)
    print('PASS csv cross: python and php agree')


if __name__ == '__main__':
    main()
