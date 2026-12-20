#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Archives and checkpoints: bin/backup.php and python -m grugletdb.cli.backup must agree and read each other's work.

For a store written by Python (with SQL data and compactions) and one written by PHP, a full and an incremental
backup are made by each runtime. The archives must hold the same objects and the same catalog (except the capture
time), every command must print the same JSON and exit code on either runtime's archive, restores (latest, by
snapshot, at a time) must produce identical stores, and retain, gc and the checkpoint commands must leave identical
files. Archives made by one runtime are restored and collected by the other.

Usage: backup_cross.py
"""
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
from grugletdb.sql.connection import Connection  # noqa: E402
from grugletdb.storage import writer  # noqa: E402

ENV = dict(os.environ, PYTHONPATH=str(ROOT / 'python'), PYTHONUTF8='1')
for key in [k for k in ENV if k.startswith('GRUGLETDB_')]:
    del ENV[key]
RUNTIMES = {'php': lambda *a: ['php', '-n', str(ROOT / 'bin/backup.php'), *a],
            'py': lambda *a: [sys.executable, '-m', 'grugletdb.cli.backup', *a]}


def run(runtime, *args):
    r = subprocess.run(RUNTIMES[runtime](*map(str, args)), capture_output=True, text=True, env=ENV, timeout=300)
    return r.returncode, r.stdout.replace('\r\n', '\n'), r.stderr.strip()


def ok(runtime, *args):
    code, out, err = run(runtime, *args)
    if code:
        raise SystemExit('FAIL %s %s: exit %d %s' % (runtime, args, code, err))
    return json.loads(out)


def strip(v, keys):
    if isinstance(v, dict):
        return {k: strip(i, keys) for k, i in v.items() if k not in keys}
    return [strip(i, keys) for i in v] if isinstance(v, list) else v


def same(label, *args, volatile=('elapsed_ms',)):
    """Both runtimes on the same arguments: same exit code, same stderr, same output up to the volatile keys."""
    a, b = run('php', *args), run('py', *args)
    if a[0] != b[0] or a[2] != b[2]:
        raise SystemExit('FAIL %s: php %s, python %s' % (label, a[:1] + a[2:], b[:1] + b[2:]))
    if a[0] == 0:
        x, y = json.loads(a[1]), json.loads(b[1])
        for v in (x, y):
            for key in volatile:
                if isinstance(v, dict):
                    v.pop(key, None)
        if x != y:
            raise SystemExit('FAIL %s: php %s python %s' % (label, a[1], b[1]))
        if a[1].count('\n') != b[1].count('\n') or [k for k in a[1] if k in '{}[]'] != [k for k in b[1] if k in '{}[]']:
            raise SystemExit('FAIL %s: layout differs:\n%s\n%s' % (label, a[1], b[1]))
    return a[0], json.loads(a[1]) if a[0] == 0 else None


def files(path, skip=()):
    path = Path(path)
    return {str(p.relative_to(path)).replace(os.sep, '/'): p.read_bytes() for p in path.rglob('*')
            if p.is_file() and not p.name.endswith('.lock') and p.name not in skip}


def catalog(path):
    head = (Path(path) / 'HEAD').read_text().strip()
    c = json.loads((Path(path) / 'objects' / head).read_bytes())
    c.pop('captured_us', None)
    return c


def archive_equal(label, a, b):
    ca, cb = catalog(a), catalog(b)
    if ca != cb:
        raise SystemExit('FAIL %s: catalogs differ' % label)
    objs = lambda p: {k: v for k, v in files(p, ('HEAD', 'INITIALIZED', 'STORAGE_MODE')).items()
                      if not v.startswith(b'{"format":"grugletdb-archive-v1"')}  # catalogs carry the capture time
    if objs(a) != objs(b):
        raise SystemExit('FAIL %s: objects differ: %s' % (label, set(objs(a)) ^ set(objs(b))))


def store_equal(label, a, b):
    if files(a, ('INITIALIZED', 'STORAGE_MODE')) != files(b, ('INITIALIZED', 'STORAGE_MODE')):
        raise SystemExit('FAIL %s: stores differ' % label)


def php_helper(*args):
    r = subprocess.run(['php', '-n', str(HERE / 'backup_php.php'), *map(str, args)], capture_output=True, text=True)
    if r.returncode:
        raise SystemExit('backup_php failed: %s%s' % (r.stdout[-500:], r.stderr[-1500:]))


def python_source(path, first, count):
    db = writer.open_database(path, clock=writer.DeterministicClock(1700000000000000 + first * 1000000, 1000))
    sql = Connection(db)
    if first == 0:
        sql.execute(b'CREATE TABLE t (a INTEGER PRIMARY KEY, b TEXT)')
        sql.execute(b'CREATE INDEX tb ON t (b)')
    for i in range(first, first + count):
        sql.execute(b'INSERT INTO t (b) VALUES (?)', [b'row %d ' % i + b'y' * 120])
        if i % 5 == 4:
            db.compact(2)


def phpsource(path, first, count):
    php_helper('make' if first == 0 else 'more', path, count, first)


def scenario(tmp, label, make, source_runtime_first=None):
    src = os.path.join(tmp, label + '-src')
    make(src, 0, 12)
    full = {r: os.path.join(tmp, '%s-full-%s' % (label, r)) for r in RUNTIMES}
    results = {r: ok(r, 'full', src, full[r]) for r in RUNTIMES}
    for r in results:
        results[r].pop('elapsed_ms')
    if results['php'] != results['py']:
        raise SystemExit('FAIL %s full: %s' % (label, results))
    archive_equal(label + ' full', full['php'], full['py'])
    if run('php', 'full', src, full['php'])[0] != 1 or run('py', 'full', src, full['py'])[0] != 1:
        raise SystemExit('FAIL %s: full into a used archive must fail' % label)
    same(label + ' full again', 'full', src, full['py'])
    if run('py', 'incremental', src, os.path.join(tmp, 'nothing'))[0] != 1:
        raise SystemExit('FAIL incremental without archive')
    print('ok %s: full backups identical (%d objects)' % (label, results['php']['copied_objects']))

    # a second capture with no new snapshot reports zero, then new commits arrive
    for r in RUNTIMES:
        none = ok(r, 'incremental', src, full[r])
        if none['new_snapshots'] != 0 or none['copied_objects'] != 0:
            raise SystemExit('FAIL %s: unchanged incremental %s' % (label, none))
    make(src, 12, 13)
    for r in RUNTIMES:
        # PHP captures the archive the Python run made and the other way round
        other = 'py' if r == 'php' else 'php'
        shutil.copytree(full[r], full[r] + '-x')
        inc = ok(other, 'incremental', src, full[r] + '-x')
        inc.pop('elapsed_ms')
        direct = ok(r, 'incremental', src, full[r])
        direct.pop('elapsed_ms')
        if inc != direct:
            raise SystemExit('FAIL %s incremental: %s vs %s' % (label, inc, direct))
    archive_equal(label + ' incremental', full['php'], full['py'])
    if inc['new_snapshots'] < 13:
        raise SystemExit('FAIL %s: incremental saw %s' % (label, inc))
    print('ok %s: incremental backups identical, %d new snapshots, %d reused objects' % (
        label, inc['new_snapshots'], inc['reused_objects']))
    return src, full['php'], full['py']


def inspect_archives(label, a, b):
    for archive in (a, b):
        entries = same(label + ' list', 'list', archive)[1]
        same(label + ' verify', 'verify', archive)
    times = [e['time_us'] for e in entries]
    cases = [(), ('--snapshot', entries[3]['snapshot']), ('--snapshot', entries[0]['snapshot']),
             ('--at', iso(times[5])), ('--at', iso(times[5] + 1)), ('--at', iso(times[-1]))]
    for n, extra in enumerate(cases):
        dests = {}
        for runtime in RUNTIMES:
            for archive_name, archive in (('a', a), ('b', b)):
                dest = os.path.join(os.path.dirname(a), '%s-restore%d-%s-%s' % (label, n, runtime, archive_name))
                result = ok(runtime, 'restore', archive, dest, *extra)
                result.pop('elapsed_ms')
                dests[runtime, archive_name] = (dest, result)
        base = dests['php', 'a']
        for key, (dest, result) in dests.items():
            if result != base[1]:
                raise SystemExit('FAIL %s restore %s: %s vs %s' % (label, extra, result, base[1]))
            store_equal('%s restore %s %s' % (label, extra, key), base[0], dest)
    print('ok %s: %d restores identical from both runtimes and both archives' % (label, len(cases) * 4))
    # restored stores are complete databases
    restored = os.path.join(os.path.dirname(a), label + '-restore0-py-a')
    db = writer.open_database(restored)
    from grugletdb.sql import integrity
    integrity.check(db, True)
    first = os.path.join(os.path.dirname(a), label + '-restore2-py-a')
    for n, bad in enumerate((('--snapshot', 'f' * 64), ('--at', '2000-01-01T00:00:00Z'), ('--at', 'yesterday'),
                             ('--at', '2024-02-30T00:00:00Z'), ('--at', '2024-01-01T24:00:00Z'),
                             ('--at', '2024-01-01T00:00:00+23:59'), ('--at', '2999-01-01T00:00:00Z'))):
        # each runtime gets its own destination: the command creates it before it rejects the arguments
        answers = [run(r, 'restore', a, os.path.join(os.path.dirname(a), 'bad%d-%s' % (n, r)), *bad) for r in RUNTIMES]
        if answers[0][0] != 1 or answers[0][::2] != answers[1][::2]:
            raise SystemExit('FAIL %s restore %s: %s' % (label, bad, answers))
    for bad in (('restore', a, os.path.join(os.path.dirname(a), 'x'), '--bogus', 'x'),
                ('restore', a), ('list',), ('verify', a, a), ('retain', a, '0'), ('retain', a, 'x'), ('gc',),
                ('checkpoint-delete', a), ('checkpoint-list', os.path.join(os.path.dirname(a), 'nowhere')),
                ('list', os.path.join(os.path.dirname(a), 'nowhere')), ('bogus',), ()):
        same(label + ' error ' + ' '.join(map(str, bad)), *bad)
    used = os.path.join(os.path.dirname(a), label + '-used')
    Path(used).mkdir(exist_ok=True)
    (Path(used) / 'f').write_bytes(b'x')
    same(label + ' used destination', 'restore', a, used)
    return entries


def iso(us):
    import datetime
    d = datetime.datetime.fromtimestamp(us // 1000000, datetime.timezone.utc)
    return d.strftime('%Y-%m-%dT%H:%M:%S') + '.%06dZ' % (us % 1000000)


def maintenance(label, tmp, a):
    pair = {}
    for runtime in RUNTIMES:
        for step in ('retain', 'gc'):
            pair[runtime, step] = os.path.join(tmp, '%s-%s-%s' % (label, step, runtime))
            shutil.copytree(a, pair[runtime, step])
    total = len(ok('py', 'list', a))
    for runtime in RUNTIMES:
        other = 'py' if runtime == 'php' else 'php'
        r = ok(runtime, 'retain', pair[runtime, 'retain'], 4)
        if r != {'removed': total - 4}:
            raise SystemExit('FAIL %s retain: %s' % (label, r))
        if ok(runtime, 'retain', pair[runtime, 'retain'], 4) != {'removed': 0}:
            raise SystemExit('FAIL %s retain twice' % label)
        shutil.copytree(pair[runtime, 'retain'], pair[runtime, 'retain'] + '-gc')
        ok(other, 'verify', pair[runtime, 'retain'])
    archive_equal(label + ' retain', pair['php', 'retain'], pair['py', 'retain'])
    reports = {}
    for runtime in RUNTIMES:
        reports[runtime] = ok(runtime, 'gc', pair[runtime, 'retain'] + '-gc')
        ok('py' if runtime == 'php' else 'php', 'verify', pair[runtime, 'retain'] + '-gc')
    if reports['php'] != reports['py'] or not reports['php']['deleted']:
        raise SystemExit('FAIL %s gc: %s' % (label, reports))
    if files(pair['php', 'retain'] + '-gc', ('INITIALIZED',)) != files(pair['py', 'retain'] + '-gc', ('INITIALIZED',)):
        raise SystemExit('FAIL %s gc: surviving objects differ' % label)
    for runtime in RUNTIMES:
        ok(runtime, 'gc', pair[runtime, 'gc'])  # superseded catalogs are garbage; a second pass finds nothing
        code, out, err = run(runtime, 'gc', pair[runtime, 'gc'])
        if code or json.loads(out)['deleted']:
            raise SystemExit('FAIL %s second gc deleted objects' % label)
    print('ok %s: retain removed %d, gc deleted %d objects, files identical' % (label, total - 4,
                                                                             reports['php']['deleted']))


def checkpoints(label, tmp, src):
    mine = {}
    for runtime in RUNTIMES:
        mine[runtime] = os.path.join(tmp, '%s-cp-%s' % (label, runtime))
        shutil.copytree(src, mine[runtime])
    if same(label + ' empty list', 'checkpoint-list', mine['py'])[1] != []:
        raise SystemExit('FAIL empty checkpoint list')
    head = (Path(src) / 'HEAD').read_text().strip()
    for runtime in RUNTIMES:
        other = 'py' if runtime == 'php' else 'php'
        r = ok(runtime, 'checkpoint-create', mine[runtime], 'one')
        if r != {'snapshot': head}:
            raise SystemExit('FAIL %s checkpoint-create: %s' % (label, r))
        for second in ('b_2', 'x' * 64):
            ok(other, 'checkpoint-create', mine[runtime], second, 'one')
    for name in ('', 'bad name', 'x' * 65, 'a/b'):
        same(label + ' bad name', 'checkpoint-create', mine['py'], name)
    same(label + ' duplicate', 'checkpoint-create', mine['py'], 'one')
    same(label + ' missing source', 'checkpoint-create', mine['py'], 'new', 'nope')
    same(label + ' delete unknown', 'checkpoint-delete', mine['py'], 'nope')
    lists = {}
    for runtime in RUNTIMES:
        lists[runtime] = ok(runtime, 'checkpoint-list', mine[runtime])
        if sorted(lists[runtime]) != sorted(['cp:one', 'cp:b_2', 'cp:' + 'x' * 64]):
            raise SystemExit('FAIL %s checkpoint-list: %s' % (label, lists[runtime]))
        if {v['manifest_id'] for v in lists[runtime].values()} != {head}:
            raise SystemExit('FAIL %s checkpoint manifest ids' % label)
    # the catalogs differ only in the creation times; each runtime reads the other's
    for runtime in RUNTIMES:
        other = 'py' if runtime == 'php' else 'php'
        if same(label + ' cross list', 'checkpoint-list', mine[other], volatile=('created_us',))[0]:
            raise SystemExit('FAIL cross list')
    for runtime in RUNTIMES:
        other = 'py' if runtime == 'php' else 'php'
        for name in ('one', 'b_2', 'x' * 64):
            if ok(other, 'checkpoint-delete', mine[runtime], name) != {'deleted': True}:
                raise SystemExit('FAIL delete')
        if ok(runtime, 'checkpoint-list', mine[runtime]) != []:
            raise SystemExit('FAIL list after deleting everything')
    # a store left with an empty catalog by PHP must still be usable from Python
    db = writer.open_database(mine['php'])
    if db.store.checkpoints() != {}:
        raise SystemExit('FAIL empty catalog')
    print('ok %s: checkpoints created, listed and deleted across runtimes' % label)


def main():
    tmp = tempfile.mkdtemp(prefix='gdbbk')
    try:
        for label, make in (('python-source', python_source), ('php-source', phpsource)):
            src, a, b = scenario(tmp, label, make)
            inspect_archives(label, a, b)
            maintenance(label, tmp, a)
            checkpoints(label, tmp, src)
        print('PASS backup cross: PHP and Python archive, restore, retain, collect and checkpoint identically')
    finally:
        shutil.rmtree(tmp, ignore_errors=True)


if __name__ == '__main__':
    main()
