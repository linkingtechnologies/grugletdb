#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Garbage collection: Python and PHP must keep and delete the same objects, and each must accept the other's result.

For a store written by Python and for one written by PHP (compactions included), the store is copied, PHP collects one
copy and Python the other, with stray temporary files and group queue files planted. The reports (deleted, bytes,
retained, temps) and the surviving files must be identical; PHP Integrity::check must accept both and both must still
hold the same data. A store written by Python with automatic GC on is also checked.

Usage: gc_cross.py [--php PATH] [--php-arg ARG]...
"""
import argparse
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
from grugletdb.storage import writer  # noqa: E402


def php(cmd, *args):
    r = subprocess.run([*cmd, str(HERE / 'gc_php.php'), *map(str, args)], capture_output=True, text=True)
    if r.returncode:
        raise RuntimeError('gc_php %s failed: %s%s' % (args[:1], r.stdout[-500:], r.stderr[-1500:]))
    return r.stdout.strip().splitlines()[-1]


def python_store(path, auto=0):
    db = writer.open_database(path, clock=writer.DeterministicClock(), collect_every=auto, retain=5)
    for i in range(30):
        t = db.begin()
        for j in range(20):
            t.put(b'k%03d' % ((i * 7 + j) % 60), b'v%d-%d' % (i, j) + b'x' * 200)
        t.delete(b'k%03d' % i)
        t.commit()
        if i % 9 == 8:
            db.compact(2)
    return db


def listing(path):
    return sorted(str(p.relative_to(path)).replace(os.sep, '/') for p in Path(path).rglob('*') if p.is_file()
                  and p.name not in ('GC_PENDING', 'GC_LIVE') and not p.name.endswith('.lock'))


def plant(path):
    path = Path(path)
    (path / 'group').mkdir(exist_ok=True)
    for name in ('.tmp-' + 'a' * 32, 'objects/.tmp-' + 'b' * 32, 'group/request-' + 'c' * 32, 'group/.result-' + 'd' * 32):
        (path / name).write_bytes(b'stray')
    (path / 'group/keepme').write_bytes(b'x')


def scenario(label, base, cmd, retain):
    a, b = '%s-%d-php' % (base, retain), '%s-%d-py' % (base, retain)
    shutil.copytree(base, a)
    shutil.copytree(base, b)
    plant(a)
    plant(b)
    before = json.loads(php(cmd, 'verify', base))
    reported = json.loads(php(cmd, 'collect', a, retain))
    mine = writer.open_database(b, collect_every=0).collect(retain)
    if reported != mine:
        raise SystemExit('FAIL %s: PHP reported %s, Python %s' % (label, reported, mine))
    if listing(a) != listing(b):
        raise SystemExit('FAIL %s: surviving files differ: %s' % (label, set(listing(a)) ^ set(listing(b))))
    for p in (a, b):
        if json.loads(php(cmd, 'verify', p)) != before:
            raise SystemExit('FAIL %s: data changed in %s' % (label, p))
    print('ok %s retain %d: deleted %d objects, %d temps, kept %d' % (label, retain, mine['deleted'], mine['temps'],
                                                                      mine['retained']))
    return mine


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--php', default='php')
    ap.add_argument('--php-arg', action='append', default=[])
    args = ap.parse_args()
    cmd = [args.php, *args.php_arg]
    tmp = tempfile.mkdtemp(prefix='gdbgc')
    try:
        py = os.path.join(tmp, 'py')
        python_store(py)
        pp = os.path.join(tmp, 'php')
        php(cmd, 'make', pp)
        for retain in (1, 5, 64):
            scenario('python-written', py, cmd, retain)
            scenario('php-written', pp, cmd, retain)
        auto = os.path.join(tmp, 'auto')
        db = python_store(auto, auto=4)
        if db.maintenance_error:
            raise SystemExit('FAIL automatic GC: ' + db.maintenance_error)
        count = len([p for p in (Path(auto) / 'objects').iterdir()])
        plain = os.path.join(tmp, 'plain')
        python_store(plain)
        if count >= len(list((Path(plain) / 'objects').iterdir())):
            raise SystemExit('FAIL automatic GC deleted nothing')
        if json.loads(php(cmd, 'verify', auto)) != json.loads(php(cmd, 'verify', plain)):
            raise SystemExit('FAIL automatic GC changed data')
        print('ok automatic GC: %d objects instead of %d, PHP accepts the store' % (
            count, len(list((Path(plain) / 'objects').iterdir()))))
        print('PASS gc cross: Python and PHP collect identically')
    finally:
        shutil.rmtree(tmp, ignore_errors=True)


if __name__ == '__main__':
    main()
