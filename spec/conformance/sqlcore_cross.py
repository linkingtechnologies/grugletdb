"""Cross-check of python/grugletdb/sql (values, printf) against the PHP implementation.
Usage: sqlcore_cross.py [--php PATH] [--php-arg ARG]... [--count N]
"""
import json
import os
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.sql import printf, values  # noqa: E402
from grugletdb.sql.values import SqlError  # noqa: E402


def dec(t):
    if t[0] == 'l':
        return [dec(x) for x in t[1]]
    return values.untag(t)


def same(a, b):
    if isinstance(a, list):
        return isinstance(b, list) and len(a) == len(b) and all(same(x, y) for x, y in zip(a, b))
    if type(a) is not type(b):
        return False
    if isinstance(a, float):
        return values.tag(a) == values.tag(b)
    return a == b


def run(op, a, p):
    if op == 'text':
        return values.text(a[0])
    if op == 'number':
        return values.number(a[0], p[0])
    if op == 'apply':
        return values.apply(a[0], p[0])
    if op == 'cast':
        return values.cast(a[0], p[0])
    if op == 'truth':
        return values.truth(a[0])
    if op == 'compare':
        return values.compare(a[0], a[1])
    if op == 'compareWith':
        return values.compare_with(a[0], a[1], p[0])
    if op == 'compareAffinity':
        return list(values.compare_affinity(a[0], a[1], p[0], p[1]))
    if op == 'integerKey':
        return values.integer_key(a[0])
    if op == 'row':
        return values.encode_row(a).hex().encode()
    if op == 'quote':
        return printf.quote(a[0])
    if op == 'round':
        return printf.round(a[0], p[0])
    if op == 'literal':
        return values.literal(p[0], a[0])
    if op == 'printf':
        return printf.format(bytes.fromhex(p[0]), a)
    raise SystemExit('unknown op ' + op)


def main():
    argv = sys.argv[1:]
    php, args, count = os.environ.get('PHP', 'php'), [], '3000'
    while argv:
        a = argv.pop(0)
        if a == '--php':
            php = argv.pop(0)
        elif a == '--php-arg':
            args.append(argv.pop(0))
        elif a == '--count':
            count = argv.pop(0)
    done = subprocess.run([php, *args, str(ROOT / 'spec' / 'conformance' / 'sqlcore_cases.php'), count],
                          capture_output=True)
    if done.returncode:
        print('FAIL: PHP generator failed\n' + done.stdout.decode('utf-8', 'replace') + done.stderr.decode('utf-8', 'replace'))
        return 1
    cases = json.loads(done.stdout)['cases']
    bad = 0
    for c in cases:
        a = [dec(x) for x in c['a']]
        # PHP text results of 'text'/'quote'/'printf'/'row' are plain strings tagged as text.
        try:
            got = run(c['op'], a, c['p'])
            ok = 'err' not in c['r'] and same(got, dec(c['r']))
            shown = got
        except SqlError as e:
            ok = 'err' in c['r'] and str(e) == c['r']['err']
            shown = 'error ' + str(e)
        except (OverflowError, ValueError, ZeroDivisionError) as e:
            ok = False
            shown = 'python exception %r' % e
        if not ok:
            bad += 1
            if bad <= 12:
                print('MISMATCH', c['op'], a, c['p'], '\n   php:', c['r'], '\n   py: ', shown)
    print(('FAIL' if bad else 'PASS') + f': {len(cases) - bad}/{len(cases)} SQL value and printf cases match PHP')
    return 1 if bad else 0


sys.exit(main())
