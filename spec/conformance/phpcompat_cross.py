#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Differential test of the PHP-compatible helpers the remote Python code uses: strict base64, STS expiry parsing,
json_decode depth, and RunDescriptor/BlockRef validation (same results and same messages as PHP on random cases).

Usage: phpcompat_cross.py [--php PATH] [--cases N] [--seed N]
"""
import argparse
import base64
import json
import random
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.storage.phpcompat import base64_decode_strict, json_decode, utc_timestamp  # noqa: E402
from grugletdb.storage.rundescriptor import RunDescriptor  # noqa: E402
from grugletdb.storage.writer import StorageError  # noqa: E402
import re  # noqa: E402

ID = 'a' * 63 + 'b'


def base_run():
    return {'min': '00', 'max': '20', 'bloom': 'AAAAAAAAAAA=', 'count': 4, 'blocks': [
        {'min': '00', 'max': '10', 'id': ID},
        {'min': '11', 'max': '20', 'id': ID, 'offset': 4, 'length': 40, 'sha256': ID, 'pack_size': 100}]}


POOL = [None, True, False, 0, 1, 2, 3, 4, 5, 8, 40, 100, 1048576, 1048577, -1, 2 ** 63, 1.0, 'x', '', '0', '00', '10', '11',
        '20', '21', 'ff', '0g', 'AB', ID, ID[:-1], ID.upper(), 'AAAAAAAAAAA=', 'AAAAAAA=', 'AAAA AAAAAAA=', '%%%', [], {}, [1]]


def mutate(rng):
    run = base_run()
    blocks = list(run['blocks'])
    for _ in range(rng.choice([0, 1, 1, 2, 3])):
        target = rng.choice([run, run, blocks[0], blocks[1]])
        key = rng.choice(['min', 'max', 'bloom', 'count', 'blocks', 'id', 'offset', 'length', 'sha256', 'pack_size', '_ref'])
        action = rng.random()
        if action < 0.25:
            target.pop(key, None)
        elif action < 0.4 and target is run and key == 'blocks':
            run['blocks'] = blocks[:rng.choice([0, 1, 2])] + (blocks[::-1] if rng.random() < 0.5 else [])
        else:
            target[key] = rng.choice(POOL)
    return run


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--php', default='php')
    ap.add_argument('--php-arg', action='append', default=[])
    ap.add_argument('--cases', type=int, default=4000)
    ap.add_argument('--seed', type=int, default=7)
    args = ap.parse_args()
    rng = random.Random(args.seed)
    alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/=  \n\t-_.'
    b64 = [''.join(rng.choice(alphabet) for _ in range(rng.randint(0, 14))) for _ in range(args.cases)]
    b64 += [base64.b64encode(rng.randbytes(rng.randint(0, 9))).decode() for _ in range(200)]
    expiry = []
    for _ in range(args.cases):
        expiry.append('%04d-%02d-%02dT%02d:%02d:%02d%s%s' % (
            rng.choice([0, 1, 1999, 2000, 2024, 2026, 2100, 9999]), rng.randint(0, 13), rng.randint(0, 32),
            rng.randint(0, 25), rng.randint(0, 61), rng.randint(0, 61),
            rng.choice(['', '.5', '.123456']), rng.choice(['Z', '+00:00'])))
    jsons = []
    for _ in range(300):
        d = rng.randint(0, 40)
        jsons.append('[' * d + ']' * d)
        jsons.append('{"a":' * (d // 2) + '1' + '}' * (d // 2))
    jsons += ['', ' ', 'NaN', '{"a":NaN}', '"\\ud800"', '{"\\ud800":1}', '1e999', "{'a':1}", '[1,]', '\xef\xbb\xbf[]']
    runs = [[mutate(rng), rng.random() < 0.7] for _ in range(args.cases)]
    runs.append([base_run(), True])
    payload = json.dumps({'b64': b64, 'expiry': expiry, 'json': jsons, 'runs': runs})
    r = subprocess.run([args.php, *args.php_arg, str(HERE / 'phpcompat_php.php')], input=payload, capture_output=True,
                       text=True, timeout=600)
    if r.returncode:
        raise SystemExit('PHP failed: ' + r.stdout[-300:] + r.stderr[-1500:])
    php = json.loads(r.stdout)
    bad = 0

    def differ(kind, case, a, b):
        nonlocal bad
        bad += 1
        if bad <= 10:
            print('DIFF', kind, repr(case), 'php=', b, 'python=', a)
    for s, want in zip(b64, php['b64']):
        got = base64_decode_strict(s)
        if (None if got is None else got.hex()) != want:
            differ('base64', s, None if got is None else got.hex(), want)
    pat = re.compile(r'(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?(?:Z|\+00:00)')
    for s, want in zip(expiry, php['expiry']):
        got = utc_timestamp(*map(int, pat.fullmatch(s).groups()))
        if got != want:
            differ('expiry', s, got, want)
    for s, want in zip(jsons, php['json']):
        try:
            json_decode(s.encode('utf-8', 'surrogatepass') if isinstance(s, str) else s, 32)
            got = True
        except ValueError:
            got = False
        if got != want:
            differ('json', s, got, want)
    valid = 0
    for (run, packed), want in zip(runs, php['runs']):
        try:
            got = ['ok', json.dumps(RunDescriptor.from_array(json.loads(json.dumps(run)), packed).to_array(),
                                    separators=(',', ':'), ensure_ascii=False)]
            valid += 1
        except StorageError as e:
            got = ['err', str(e)]
        if got != want:
            differ('run', (run, packed), got, want)
    if bad:
        raise SystemExit('FAIL %d differences' % bad)
    print('PASS %d base64, %d expiry, %d json, %d run descriptors (%d valid) identical to PHP' % (
        len(b64), len(expiry), len(jsons), len(runs), valid))


if __name__ == '__main__':
    main()
