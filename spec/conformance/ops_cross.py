#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Operations reports: bin/operations.php and python -m grugletdb.cli.operations must print the same JSON.

Stores written by Python and by PHP (plus an empty one, one without its initialization marker and a damaged one) are
inspected, health-checked, verified and queried by both runtimes. Exit codes, stderr and stdout (except the elapsed
time and the filesystem sizes) must match, including usage errors, missing stores and busy stores.

Usage: ops_cross.py
"""
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(ROOT / 'python'))
sys.path.insert(0, str(ROOT / 'tests'))
from grugletdb.storage import writer  # noqa: E402
import backup_cross as bc  # noqa: E402
import portable  # noqa: E402

ENV = bc.ENV
RUNTIMES = {'php': lambda *a: ['php', '-n', str(ROOT / 'bin/operations.php'), *a],
            'py': lambda *a: [sys.executable, '-m', 'grugletdb.cli.operations', *a]}
VOLATILE = ('elapsed_ms', 'filesystem_free_bytes', 'filesystem_total_bytes')


def run(runtime, *args):
    r = subprocess.run(RUNTIMES[runtime](*map(str, args)), capture_output=True, text=True, env=ENV, timeout=300)
    return r.returncode, r.stdout.replace('\r\n', '\n'), r.stderr.strip()


def strip(v):
    if isinstance(v, dict):
        return {k: strip(i) for k, i in v.items() if k not in VOLATILE}
    return [strip(i) for i in v] if isinstance(v, list) else v


def keys(v):
    if isinstance(v, dict):
        return [(k, keys(i)) for k, i in v.items()]
    return [keys(i) for i in v] if isinstance(v, list) else None


def same(label, *args):
    a, b = run('php', *args), run('py', *args)
    if a[0] != b[0] or a[2] != b[2]:
        raise SystemExit('FAIL %s: php %s, python %s' % (label, a[:1] + a[2:], b[:1] + b[2:]))
    if a[1] or b[1]:
        x, y = json.loads(a[1]), json.loads(b[1])
        if strip(x) != strip(y) or keys(strip(x)) != keys(strip(y)):
            raise SystemExit('FAIL %s:\nphp    %s\npython %s' % (label, a[1], b[1]))
    return a[0], json.loads(a[1]) if a[1] else None


def txids(path):
    code, report = same('txids', 'inspect', path)
    found = set(re.findall(r'"([0-9a-f]{32})"', json.dumps(report)))
    return sorted(found)


def exercise(label, path, expect_ok=True):
    for op in ('health', 'verify', 'verify-quick', 'inspect'):
        code, report = same('%s %s' % (label, op), op, path)
        if expect_ok and op != 'inspect' and code != 0:
            raise SystemExit('FAIL %s %s: exit %d %s' % (label, op, code, report))
    for limit in ('1', '3', '1000000'):
        same('%s inspect limit %s' % (label, limit), 'inspect', path, limit)
        same('%s verify limit %s' % (label, limit), 'verify', path, limit)
    for tx in txids(path)[:4] + ['0' * 32]:
        same('%s tx-status %s' % (label, tx), 'tx-status', path, tx)
        same('%s tx-status %s limit' % (label, tx), 'tx-status', path, tx, '2')


def usage(tmp, path):
    missing = os.path.join(tmp, 'missing')
    cases = [(), ('bogus', path), ('health',), ('health', path, 'x'), ('verify', path, '1', '2'),
             ('inspect', path, '0'), ('inspect', path, '01'), ('inspect', path, '1000001'), ('inspect', path, '-1'),
             ('inspect', path, 'x'), ('inspect', path, '1', '2'), ('tx-status', path), ('tx-status', path, 'abc'),
             ('tx-status', path, 'A' * 32), ('tx-status', path, '0' * 33), ('tx-status', path, '0' * 32, '0'),
             ('tx-status', path, '0' * 32, '1', '2'), ('health', missing), ('inspect', missing),
             ('tx-status', missing, '0' * 32), ('health', 'http://example.com/x'), ('health', tmp)]
    for case in cases:
        code, _ = same('usage ' + ' '.join(case), *case)
        if code == 0:
            raise SystemExit('FAIL usage accepted: %s' % (case,))
    if os.path.exists(missing):
        raise SystemExit('FAIL a missing store was created')


def busy(label, path):
    # Holding the commit lock exclusively: inspection (shared, non-blocking) must report busy on both runtimes.
    for name in ('commit.lock', 'maintenance.lock'):
        target = Path(path) / name
        if not target.exists():
            continue
        with open(target, 'r+b') as handle:
            if not portable.lock(handle):
                raise SystemExit('FAIL could not take %s' % name)
            try:
                for op in ('health', 'verify', 'verify-quick', 'inspect'):
                    same('%s busy %s %s' % (label, name, op), op, path)
                same('%s busy %s tx-status' % (label, name), 'tx-status', path, '0' * 32)
            finally:
                portable.unlock(handle)


def damage(tmp, src):
    cases = {}
    for name, edit in (
            ('no-marker', lambda p: (p / 'INITIALIZED').unlink()),
            ('no-lock', lambda p: (p / 'commit.lock').unlink()),
            ('no-head', lambda p: (p / 'HEAD').unlink()),
            ('bad-head', lambda p: (p / 'HEAD').write_bytes(b'0' * 64)),
            ('missing-object', lambda p: next(q for q in sorted((p / 'objects').iterdir())).unlink()),
            ('corrupt-object', lambda p: _corrupt(next(q for q in sorted((p / 'objects').iterdir())))),
            ('stray-files', lambda p: _stray(p)),
            ('bad-mode', lambda p: (p / 'STORAGE_MODE').write_bytes(b'bogus\n'))):
        path = Path(tmp) / ('damaged-' + name)
        shutil.copytree(src, path)
        edit(path)
        cases[name] = str(path)
    return cases


def _corrupt(p):
    data = bytearray(p.read_bytes())
    data[len(data) // 2] ^= 0xFF
    p.write_bytes(bytes(data))


def _stray(p):
    group = p / 'group'
    group.mkdir(exist_ok=True)
    (group / 'request-1').write_bytes(b'x')
    (group / 'result-1').write_bytes(b'y')
    (group / 'other').write_bytes(b'z')
    (p / 'objects' / 'not-an-object').write_bytes(b'q')


def main():
    tmp = tempfile.mkdtemp(prefix='gdbops')
    try:
        py = os.path.join(tmp, 'py')
        bc.python_source(py, 0, 12)
        php = os.path.join(tmp, 'php')
        bc.phpsource(php, 0, 12)
        empty = os.path.join(tmp, 'empty')
        writer.open_database(empty)
        for label, path in (('python-store', py), ('php-store', php), ('empty-store', empty)):
            exercise(label, path, expect_ok=label != 'empty-store')
            print('ok %s: reports identical' % label)
        usage(tmp, py)
        print('ok usage and missing-store errors identical')
        busy('python-store', py)
        print('ok busy stores identical')
        for name, path in damage(tmp, py).items():
            for op in ('health', 'verify', 'verify-quick', 'inspect'):
                same('damaged %s %s' % (name, op), op, path)
            same('damaged %s tx-status' % name, 'tx-status', path, '0' * 32)
        print('ok damaged stores identical')
        # inspection must not modify a store
        before = bc.files(py)
        for op in ('health', 'verify', 'inspect'):
            run('php', op, py)
            run('py', op, py)
        if bc.files(py) != before:
            raise SystemExit('FAIL inspection changed the store')
        print('PASS operations cross: PHP and Python report identically')
    finally:
        shutil.rmtree(tmp, ignore_errors=True)


if __name__ == '__main__':
    main()
