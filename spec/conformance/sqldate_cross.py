"""Cross-check of python/grugletdb/sql/sqldate.py against the PHP SqlDate.
Usage: sqldate_cross.py [--php PATH] [--php-arg ARG]... [--count N]
"""
import json
import os
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.sql import sqldate, values  # noqa: E402
from grugletdb.sql.values import SqlError  # noqa: E402


def dec(t):
    if t[0] == 'l':
        return [dec(x) for x in t[1]]
    return values.untag(t)


def same(a, b):
    if type(a) is not type(b):
        return False
    if isinstance(a, float):
        return values.tag(a) == values.tag(b)
    return a == b


def run(op, a, p):
    if op == 'strftime':
        return sqldate.strftime(bytes.fromhex(p[0]), a)
    return getattr(sqldate, op)(a)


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
    done = subprocess.run([php, *args, str(ROOT / 'spec' / 'conformance' / 'sqldate_cases.php'), count],
                          capture_output=True)
    if done.returncode:
        print('FAIL: PHP generator failed\n' + done.stdout.decode('utf-8', 'replace') + done.stderr.decode('utf-8', 'replace'))
        return 1
    out = json.loads(done.stdout)
    cases = out['cases']
    sqldate.timezone = out['tz']
    sqldate.now = 1700000000123 + 210866760000000
    bad = 0
    for c in cases:
        a = [dec(x) for x in c['a']]
        try:
            got = run(c['op'], a, c['p'])
            ok = 'err' not in c['r'] and 'fatal' not in c['r'] and same(got, dec(c['r']))
            shown = got
        except SqlError as e:
            ok = 'err' in c['r'] and str(e) == c['r']['err']
            shown = 'error ' + str(e)
        except TypeError as e:
            ok = c['r'].get('fatal') == 'TypeError'
            shown = 'TypeError %s' % e
        except (OverflowError, ValueError, ZeroDivisionError) as e:
            ok = False
            shown = 'python exception %r' % e
        if not ok:
            bad += 1
            if bad <= 12:
                print('MISMATCH', c['op'], a, c['p'], '\n   php:', c['r'], '\n   py: ', shown)
    print(('FAIL' if bad else 'PASS') + f': {len(cases) - bad}/{len(cases)} SQL date cases match PHP (tz {out["tz"]})')
    return 1 if bad else 0


sys.exit(main())
