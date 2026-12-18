#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Cross-language check: PHP writes a store, the independent Python reader must see identical data.

Usage: cross_read.py [--php PATH_TO_PHP] [--php-arg ARG]...   (PHP from $PHP or PATH by default)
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
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.storage import reader  # noqa: E402


def fail(msg):
    print('FAIL', msg)
    sys.exit(1)


def check_mode(php, php_args, mode):
    work = Path(tempfile.mkdtemp(prefix='gdb-cross-'))
    try:
        expected_file = work / 'expected.json'
        cmd = [php, *php_args, str(ROOT / 'spec' / 'conformance' / 'cross_generate.php'),
               str(work / 'db'), str(expected_file), mode]
        done = subprocess.run(cmd, capture_output=True, text=True)
        if done.returncode != 0:
            fail(f'{mode}: PHP generator failed\n{done.stdout}{done.stderr}')
        doc = json.loads(expected_file.read_text())
        expected = {bytes.fromhex(k): bytes.fromhex(v) for k, v in doc['expected'].items()}
        snap = reader.open_head(work / 'db')
        if snap.manifest_id != doc['head']:
            fail(f'{mode}: head mismatch')
        if len(snap.runs) != doc['runs']:
            fail(f'{mode}: run count {len(snap.runs)} != {doc["runs"]}')
        scanned = dict(snap.items())
        if scanned != expected:
            only_py = set(scanned) - set(expected)
            only_php = set(expected) - set(scanned)
            fail(f'{mode}: scan differs (python-only {len(only_py)}, php-only {len(only_php)}, '
                 f'value diffs {sum(1 for k in set(scanned) & set(expected) if scanned[k] != expected[k])})')
        if list(scanned) != sorted(scanned):
            fail(f'{mode}: scan order')
        for k, v in expected.items():
            if snap.get(k) != v:
                fail(f'{mode}: point read {k!r}')
        for k in doc['missing']:
            if snap.get(bytes.fromhex(k)) is not None:
                fail(f'{mode}: missing key found {k}')
        keys = sorted(expected)
        lo, hi = keys[len(keys) // 4], keys[3 * len(keys) // 4]
        if [k for k, _ in snap.items(lo, hi)] != [k for k in keys if lo <= k < hi]:
            fail(f'{mode}: range scan')
        packed = any('offset' in b for r in snap.runs for b in r.blocks)
        if mode == 'packed' and not packed:
            fail('packed mode produced no packed blocks')
        print(f'PASS {mode}: {len(expected)} keys, {len(snap.runs)} runs, format v{snap.manifest["format"]}'
              f'{", packed" if packed else ""}, bloom skips {snap.store.metrics["bloom_skips"]}')
    finally:
        shutil.rmtree(work, ignore_errors=True)


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--php', default=os.environ.get('PHP', 'php'))
    p.add_argument('--php-arg', action='append', default=[])
    args = p.parse_args()
    php_args = args.php_arg or ['-n', *([] if subprocess.Popen.__init__.__name__ == '_with_flags' else json.loads(os.environ.get('GRUGLETDB_PHP_FLAGS', '[]')))]
    for mode in ('plain', 'packed', 'o1'):
        check_mode(args.php, php_args, mode)
    print('cross-language read PASS')


if __name__ == '__main__':
    main()
