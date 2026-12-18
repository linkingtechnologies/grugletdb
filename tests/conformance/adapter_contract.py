#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Shared adapter admission: batch/stream, typed outcomes and transaction continuity."""
import argparse
import json
import pathlib
import shlex
import sys
from sql_corpus import compare, SQL
from stream_adapter import Stream

# Explicit portable subset: no dependency on SQLite for expected answers.
CASES = [
    ('CREATE TABLE t(id INTEGER PRIMARY KEY, v TEXT UNIQUE)', None),
    (['INSERT INTO t VALUES(?,?)', [1, 'a']], None),
    ('BEGIN', None),
    ("INSERT INTO t VALUES(2,'b')", None),
    ('SELECT id,v FROM t ORDER BY id', [[1, 'a'], [2, 'b']]),
    ('ROLLBACK', None),
    ('SELECT id,v FROM t ORDER BY id', [[1, 'a']]),
    ("INSERT INTO t VALUES(3,'a')", 'error'),
    ('BEGIN', None),
    ("UPDATE t SET v='c' WHERE id=1", None),
    ('COMMIT', None),
    ('SELECT id,v FROM t ORDER BY id', [[1, 'c']]),
    ("SELECT NULL AS n, -42 AS i, 1.25 AS r, 'é' AS s, X'00FF' AS b",
     [[None, -42, 1.25, 'é', {'blob': '00ff'}]]),
    ('SELECT * FROM missing_table', 'error'),
    ('SELECT id,v FROM t ORDER BY id', [[1, 'c']]),
]

def require(ok, message):
    if not ok:
        raise ValueError(message)

def typed(value):
    # JSON booleans are not SQL INTEGERs; preserve int/real distinctions.
    if value is None or type(value) in (str, int, float):
        return (type(value).__name__, value)
    if type(value) is dict and set(value) == {'blob'}:
        raw = value['blob']
        require(type(raw) is str and len(raw) % 2 == 0 and
                all(c in '0123456789abcdef' for c in raw), 'invalid blob')
        return ('blob', raw)
    raise ValueError('unsupported cell in admission subset')

def validate(outcome, expected):
    require(type(outcome) is dict and not outcome.get('internal'), 'internal or malformed outcome')
    if expected == 'error':
        require(type(outcome.get('error')) is str and bool(outcome['error']), 'expected SQL error')
        return
    require('error' not in outcome, 'unexpected SQL error')
    columns, rows = outcome.get('columns'), outcome.get('rows')
    require(type(columns) is list and all(type(c) is str for c in columns), 'invalid columns')
    require(type(rows) is list and all(type(r) is list and len(r) == len(columns) for r in rows),
            'invalid row shape')
    if expected is None:
        require(rows == [], 'unexpected rows')
    else:
        require([[typed(v) for v in r] for r in rows] ==
                [[typed(v) for v in r] for r in expected], 'typed result mismatch')
        if len(expected[0]) == 2:
            require(columns == ['id', 'v'], 'column labels mismatch')
        else:
            require(columns == ['n', 'i', 'r', 's', 'b'], 'column labels mismatch')

def qualify(command, stream_command):
    statements = [s for s, _ in CASES]
    outcomes = compare(command, statements)
    for result, (_, expected) in zip(outcomes, CASES, strict=True):
        validate(result, expected)
    with Stream(stream_command, 15, 120) as adapter:
        for statement, expected in CASES:
            result, _ = adapter.execute(statement)
            validate(result, expected)
    # A new invocation must not inherit the previous database.
    validate(compare(command, ['SELECT * FROM t'])[0], 'error')
    with Stream(stream_command, 15, 30) as adapter:
        validate(adapter.execute('SELECT * FROM t')[0], 'error')
    return {'batch': len(CASES), 'stream': len(CASES), 'fresh_session': 2, 'status': 'PASS'}

def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('--adapter', default='php-original')
    p.add_argument('--batch', default='php -n ' + shlex.quote(str(SQL / 'runner.php')))
    p.add_argument('--stream', default='php -n ' + shlex.quote(str(SQL / 'runner.php')) + ' --stream')
    p.add_argument('--commit', required=True)
    p.add_argument('--report', required=True, type=pathlib.Path)
    a = p.parse_args()
    report = {'schema': 1, 'adapter': a.adapter, 'commit': a.commit, 'status': 'FAIL'}
    try:
        report.update(qualify(shlex.split(a.batch), shlex.split(a.stream)))
    except Exception as e:
        report['error'] = str(e)
    a.report.parent.mkdir(parents=True, exist_ok=True)
    a.report.write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
    print(json.dumps(report))
    return int(report['status'] != 'PASS')

if __name__ == '__main__':
    sys.exit(main())
