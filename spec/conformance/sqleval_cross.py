"""Cross-check of python/grugletdb/sql/evaluator.py against the PHP Evaluator.
The cases carry the AST the PHP parser produced, so the Python parser is not involved.
Usage: sqleval_cross.py [--php PATH] [--php-arg ARG]... [--count N] [--no-dates]
"""
import json
import os
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.sql import values  # noqa: E402
from grugletdb.sql.evaluator import Evaluator  # noqa: E402
from grugletdb.sql.values import SqlError  # noqa: E402

sys.setrecursionlimit(10000)
CONTEXT = {'last_insert_rowid': 42, 'changes': 3, 'total_changes': 7}


def decode_ast(a):
    if not isinstance(a, list):
        return a
    if a and a[0] == 'resolved':
        return [a[0], values.untag(a[1])] + a[2:]
    return [decode_ast(x) for x in a]


def same(a, b):
    if type(a) is not type(b):
        return False
    if isinstance(a, float):
        return values.tag(a) == values.tag(b)
    return a == b


def query(ev, c):
    a, b = c['ast']
    out = {}
    for name, f in (('column', lambda: ev.column(a)), ('exprAffinity', lambda: ev.expr_affinity(a)),
                    ('decidesCollation', lambda: ev.decides_collation(a)), ('collationOf', lambda: ev.collation_of(a)),
                    ('collationOf2', lambda: ev.collation_of(a, b))):
        try:
            out[name] = f()
        except SqlError as e:
            out[name] = {'err': str(e)}
    out['isAggregate'] = Evaluator.is_aggregate(a)
    return out


def run(c):
    """Returns (matches, shown)."""
    ast = decode_ast(c['ast'])
    params = {int(k): values.untag(v) for k, v in c['p'].items()}
    row = {k: values.untag(v) for k, v in c['row'].items()}
    Evaluator.context = (lambda n: CONTEXT[n]) if c['ctx'] else None
    ev = Evaluator(params, c['aff'], c['table'], c['ex'], c['coll'])
    mode, want = c['mode'], c['r']
    try:
        if mode == 'q':
            got = query(ev, {'ast': ast})
            return got == want, got
        if mode == 'validate':
            ev.validate(ast, c.get('agg', False))
            return want == {'ok': True}, 'ok'
        if mode == 'const':
            got = ev.constant(ast)
            return want == {'b': got}, got
        ev.validate(ast)
        got = ev.value(ast, row)
        return 'err' not in want and same(got, values.untag(want)), got
    except SqlError as e:
        return 'err' in want and str(e) == want['err'], 'error ' + str(e)
    except Exception as e:  # noqa: BLE001 - any Python exception where PHP returned a value is a mismatch
        return False, 'python exception %r' % e


def main():
    argv = sys.argv[1:]
    php, args, count, dates = os.environ.get('PHP', 'php'), [], '6000', (ROOT / 'python' / 'grugletdb' / 'sql' / 'sqldate.py').exists()
    while argv:
        a = argv.pop(0)
        if a == '--php':
            php = argv.pop(0)
        elif a == '--php-arg':
            args.append(argv.pop(0))
        elif a.startswith('--php-arg='):
            args.append(a.split('=', 1)[1])
        elif a == '--count':
            count = argv.pop(0)
        elif a == '--no-dates':
            dates = False
    done = subprocess.run([php, *args, str(ROOT / 'spec' / 'conformance' / 'sqleval_cases.php'), count] + (['dates'] if dates else []),
                          capture_output=True)
    if done.returncode:
        print('FAIL: PHP generator failed\n' + done.stdout.decode('utf-8', 'replace')[:2000] + done.stderr.decode('utf-8', 'replace'))
        return 1
    sys.stderr.write(done.stderr.decode('utf-8', 'replace'))
    data = json.loads(done.stdout)
    cases = data['cases']
    if dates:
        from grugletdb.sql import sqldate
        sqldate.now = data['now']
    bad = 0
    for c in cases:
        ok, shown = run(c)
        if not ok:
            bad += 1
            if bad <= 12:
                print('MISMATCH', c['mode'], json.dumps(c['ast'])[:600], 'params', c['p'], 'row', c['row'],
                      '\n   php:', c['r'], '\n   py: ', shown if not isinstance(shown, (bytes, float)) else values.tag(shown) if not isinstance(shown, bytes) else shown)
    print(('FAIL' if bad else 'PASS') + f': {len(cases) - bad}/{len(cases)} SQL evaluator cases match PHP' + (' (with date functions)' if dates else ''))
    return 1 if bad else 0


sys.exit(main())
