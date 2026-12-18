#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Cross-language write check: the Python writer and PHP apply the same operations with a deterministic clock
and must produce identical bytes (same HEAD, same object set); each must then be able to continue the
other's store, and PHP Integrity::check must accept the result.

Usage: cross_write.py [--php PATH_TO_PHP] [--php-arg ARG]...
"""
import argparse
import json
import os
import random
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.storage import reader  # noqa: E402
from grugletdb.storage import writer  # noqa: E402


def fail(msg):
    print('FAIL', msg)
    sys.exit(1)


def make_script(seed, rounds, start):
    rnd = random.Random(seed)
    keys = [b'k%05d' % i for i in range(400)] + [b'', b'\xff\x00', 'é€\U0001f600'.encode(), b'big']
    ops = []
    for r in range(rounds):
        puts, dels = {}, set()
        for _ in range(rnd.randint(1, 60)):
            k = rnd.choice(keys)
            size = rnd.choice([0, 1, 10, 40, 200, 3000, 70000]) if k == b'big' else rnd.choice([0, 3, 12, 50, 300])
            puts[k] = bytes(rnd.randrange(256) for _ in range(min(size, 64))) * (max(1, size // 64) if size else 1) \
                if size else b''
        for _ in range(rnd.randint(0, 10)):
            k = rnd.choice(keys)
            if k not in puts:
                dels.add(k)
        ops.append({'op': 'commit', 'puts': [[k.hex(), v.hex()] for k, v in sorted(puts.items())],
                    'deletes': sorted(k.hex() for k in dels)})
        if r == start:
            ops.append({'op': 'compact'})
        elif r % 5 == 4:
            ops.append({'op': 'slice', 'offset': 1, 'length': 2})
    return ops


def apply_python(path, script, mode):
    db = writer.open_database(path, 256, 4096 if mode == 'packed' else 0, writer.DeterministicClock())
    for op in script:
        if op['op'] == 'commit':
            t = db.begin()
            for k, v in op['puts']:
                t.put(bytes.fromhex(k), bytes.fromhex(v))
            for k in op['deletes']:
                t.delete(bytes.fromhex(k))
            t.commit()
        elif op['op'] == 'compact':
            db.compact(2)
        else:
            db.compact(2, op['offset'], op['length'])
    return db.store.head()


def object_names(path):
    return sorted(p.name for p in (Path(path) / 'objects').iterdir())


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--php', default=os.environ.get('PHP', 'php'))
    p.add_argument('--php-arg', action='append', default=[])
    args = p.parse_args()
    php_args = args.php_arg or ['-n', *([] if subprocess.Popen.__init__.__name__ == '_with_flags' else json.loads(os.environ.get('GRUGLETDB_PHP_FLAGS', '[]')))]

    def run_php(path, script_file, mode):
        done = subprocess.run([args.php, *php_args, str(ROOT / 'spec' / 'conformance' / 'cross_write_apply.php'),
                               str(path), str(script_file), mode], capture_output=True, text=True)
        if done.returncode:
            fail('PHP failed\n' + done.stdout + done.stderr)
        return done.stdout.strip()

    work = Path(tempfile.mkdtemp(prefix='gdb-write-'))
    try:
        for mode in ('plain', 'packed'):
            first, second = make_script(1, 14, 6), make_script(2, 6, 99)
            files = []
            for n, s in enumerate((first, second)):
                f = work / ('%s-%d.json' % (mode, n))
                f.write_text(json.dumps(s))
                files.append(f)
            py, ph = work / (mode + '-py'), work / (mode + '-php')
            head_py, head_php = apply_python(py, first, mode), run_php(ph, files[0], mode)
            if head_py != head_php:
                fail('%s: HEAD differs (python %s, php %s)' % (mode, head_py, head_php))
            if object_names(py) != object_names(ph):
                a, b = set(object_names(py)), set(object_names(ph))
                fail('%s: object sets differ (python-only %d, php-only %d)' % (mode, len(a - b), len(b - a)))
            # Each runtime continues the other's store; the results must agree again.
            cont_py = apply_python(ph, second, mode)       # Python appends to the store PHP wrote
            cont_php = run_php(py, files[1], mode)         # PHP appends to the store Python wrote
            if cont_py != cont_php:
                fail('%s: continuation HEAD differs' % mode)
            snap = reader.open_head(py)
            items = dict(snap.items())
            if items != dict(reader.open_head(ph).items()):
                fail('%s: visible data differs after continuation' % mode)
            runs = len(snap.runs)
            print('PASS %s: identical bytes (%d objects), cross-continued, %d keys, %d runs, PHP integrity ok' % (
                mode, len(object_names(py)), len(items), runs))
        # Optimistic concurrency: a transaction that read a key another commit changed must not commit.
        db = writer.open_database(work / 'occ', 256, 0, writer.DeterministicClock())
        a, b = db.begin(), db.begin()
        a.put(b'x', b'1')
        b.put(b'x', b'2')
        a.commit()
        try:
            b.commit()
            fail('conflicting transaction committed')
        except writer.Conflict:
            pass
        c = db.begin()
        c.put(b'y', b'3')
        d = db.begin()
        d.put(b'z', b'4')
        c.commit()
        d.commit()
        if sorted(db.items()) != [(b'x', b'1'), (b'y', b'3'), (b'z', b'4')]:
            fail('disjoint transactions lost data')
        print('PASS occ: conflicting commit rejected, disjoint commits merged')
    finally:
        shutil.rmtree(work, ignore_errors=True)


if __name__ == '__main__':
    main()
