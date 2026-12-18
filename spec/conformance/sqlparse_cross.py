"""Cross-check of python/grugletdb/sql/parser.py against the PHP Parser.
Usage: sqlparse_cross.py [--php PATH] [--php-arg ARG]... [--mutations N] [--limit N]
Compares the AST as compact JSON, so key order, list/object shape and error messages all have to agree.
"""
import json
import os
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.sql.parser import Parser  # noqa: E402
from grugletdb.sql.values import SqlError  # noqa: E402


def php_json(x):
    """The AST as PHP json_encode writes it: an empty array is [], whatever it was."""
    if isinstance(x, dict):
        return [] if not x else {k: php_json(v) for k, v in x.items()}
    if isinstance(x, (list, tuple)):
        return [php_json(v) for v in x]
    if isinstance(x, str):
        # invalid UTF-8 bytes (surrogateescape) are written by PHP as U+FFFD
        return ''.join('\ufffd' if '\udc80' <= c <= '\udcff' else c for c in x)
    return x


def dumps(x):
    return json.dumps(php_json(x), separators=(',', ':'), ensure_ascii=True)


def main():
    argv = sys.argv[1:]
    php, args, mutations, limit = os.environ.get('PHP', 'php'), [], '3', 0
    while argv:
        a = argv.pop(0)
        if a == '--php':
            php = argv.pop(0)
        elif a == '--php-arg':
            args.append(argv.pop(0))
        elif a == '--mutations':
            mutations = argv.pop(0)
        elif a == '--limit':
            limit = int(argv.pop(0))
    done = subprocess.run([php, *args, str(ROOT / 'spec' / 'conformance' / 'sqlparse_cases.php'), mutations],
                          capture_output=True)
    if done.returncode:
        print('FAIL: PHP generator failed\n' + done.stdout.decode('utf-8', 'replace')[:2000]
              + done.stderr.decode('utf-8', 'replace')[:2000])
        return 1
    cases = json.loads(done.stdout)['cases']
    if limit:
        cases = cases[:limit]
    bad = 0
    for c in cases:
        sql = bytes.fromhex(c['sql'])
        try:
            got = {'ast': json.loads(dumps(Parser(sql).parse()))}
        except SqlError as e:
            got = {'err': str(e)}
        except RecursionError:
            got = {'err': 'python recursion'}
        want = {k: v for k, v in c.items() if k != 'sql'}
        if dumps(got) != dumps(want):
            bad += 1
            if bad <= 8:
                print('MISMATCH', sql[:300])
                print('   php:', dumps(want)[:600])
                print('   py: ', dumps(got)[:600])
    print(('FAIL' if bad else 'PASS') + f': {len(cases) - bad}/{len(cases)} parser cases match PHP')
    return 1 if bad else 0


sys.exit(main())
