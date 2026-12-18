"""Cross-check of python/grugletdb/storage/canonical_json.py against PHP CanonicalJson.
Usage: canonical_cross.py [--php PATH] [--php-arg ARG]... [--count N]
"""
import json
import os
import struct
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.storage import canonical_json  # noqa: E402


def main():
    argv = sys.argv[1:]
    php, args, count = os.environ.get('PHP', 'php'), [], '20000'
    while argv:
        a = argv.pop(0)
        if a == '--php':
            php = argv.pop(0)
        elif a == '--php-arg':
            args.append(argv.pop(0))
        elif a == '--count':
            count = argv.pop(0)
    done = subprocess.run([php, *args, str(ROOT / 'spec' / 'conformance' / 'canonical_cases.php'), count],
                          capture_output=True, text=True, encoding='utf-8')
    if done.returncode:
        print('FAIL: PHP generator failed\n' + done.stdout + done.stderr)
        return 1
    data = json.loads(done.stdout)
    bad = 0
    for bits, expected in data['floats']:
        got = canonical_json.encode(struct.unpack('>d', bytes.fromhex(bits))[0])
        if got != expected:
            bad += 1
            if bad < 10:
                print('float', bits, 'php', expected, 'python', got)
    for hx, expected in data['strings']:
        got = canonical_json.encode(bytes.fromhex(hx).decode('utf-8'))
        if got != expected:
            bad += 1
            if bad < 10:
                print('string', hx, 'php', expected, 'python', got)
    total = len(data['floats']) + len(data['strings'])
    print(('FAIL' if bad else 'PASS') + f': {total - bad}/{total} canonical JSON cases match PHP')
    return 1 if bad else 0


sys.exit(main())
