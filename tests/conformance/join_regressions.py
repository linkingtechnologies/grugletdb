#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Independent reproductions of observed SQLLogicTest join timeouts."""
import argparse
import hashlib
import json
import pathlib
import re
import shlex
import sqlite3
import time
import urllib.request
from sqllogictest import BLOBS, REV, SQL, parse, verify
from stream_adapter import Stream, Deadline

# Record numbers are one-based, excluding corpus directives.
CASES = {
    'select4-2056': ('select4', 2056, 'join3', 1025),
    'select4-2064': ('select4', 2064, 'join5', 1025),
    'select5-729': ('select5', 729, 'join-6-1', 704),
    'select5-741': ('select5', 741, 'join-7-1', 704),
}


def load(suite, directory):
    if directory:
        raw = (directory / (suite + '.test')).read_bytes()
    else:
        url = f'https://raw.githubusercontent.com/gregrahn/sqllogictest/{REV}/test/{suite}.test'
        with urllib.request.urlopen(url, timeout=60) as response:
            raw = response.read(2_000_001)
    if len(raw) > 2_000_000 or hashlib.sha1(f'blob {len(raw)}\0'.encode() + raw, usedforsecurity=False).hexdigest() != BLOBS[suite]:
        raise ValueError('upstream Git blob identity mismatch: ' + suite)
    return list(parse(raw.decode('ascii')))


def extract(records, index, label, count):
    target = records[index - 1]
    if target[0] != 'query' or target[5] != label:
        raise ValueError('unexpected upstream target')
    # The pinned prefixes contain only CREATE TABLE, CREATE INDEX and INSERT
    # statements plus read-only SELECT queries. Preserve every setup statement,
    # including indexes and original insertion order; omit only read-only queries.
    setup = []
    for record in records[:index - 1]:
        if record[0] == 'statement':
            if not re.match(r'^\s*(CREATE\s+(?:TABLE|INDEX)|INSERT\s+INTO)\b', record[1], re.I):
                raise ValueError('unexpected setup statement: ' + record[1])
            setup.append(record)
        elif not re.match(r'^\s*SELECT\b', record[1], re.I):
            raise ValueError('unexpected non-SELECT query')
    if len(setup) != count:
        raise ValueError('unexpected setup count')
    return setup, target


def run_case(name, records, command, timeout):
    suite, index, label, count = CASES[name]
    setup, target = extract(records, index, label, count)
    sql = target[1]
    report = {'case': name, 'suite': suite, 'record': index, 'label': label,
              'upstream_blob': BLOBS[suite], 'setup_statements': count,
              'sql': sql, 'expected': target[3], 'query_timeout': timeout,
              'status': 'ERROR', 'phase': 'oracle'}
    try:
        with sqlite3.connect(':memory:', isolation_level=None) as db:
            for record in setup:
                db.execute(record[1])
            started = time.monotonic()
            cursor = db.execute(sql)
            oracle = {'rows': [list(row) for row in cursor.fetchall()],
                      'columns': [col[0] for col in cursor.description]}
            report['sqlite_seconds'] = round(time.monotonic() - started, 6)
        if not verify(target, oracle):
            report['status'] = 'ORACLE_MISMATCH'
            return report
        report['sqlite_rows'] = len(oracle['rows'])
        report['phase'] = 'setup'
        started = time.monotonic()
        with Stream(command, timeout, 180 + timeout) as adapter:
            for i, record in enumerate(setup, 1):
                report['setup_record'] = i
                result, _ = adapter.execute(record[1])
                if not verify(record, result):
                    report.update(status='SETUP_FAIL', error=result.get('error'))
                    return report
            report['setup_seconds'] = round(time.monotonic() - started, 6)
            report['phase'] = 'query'
            started = time.monotonic()
            result, elapsed = adapter.execute(sql)
            report['adapter_seconds'] = round(elapsed, 6)
            report['status'] = 'PASS' if verify(target, result) else 'FAIL'
            if report['status'] == 'FAIL':
                report['actual'] = result
    except Deadline as exc:
        report.update(status='TIMEOUT', timeout_scope=exc.scope,
                      elapsed_in_phase=round(time.monotonic() - started, 6))
    except Exception as exc:
        report.update(status='ERROR', error=str(exc))
    return report


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('--case', choices=sorted(CASES), action='append')
    p.add_argument('--corpus-dir', type=pathlib.Path)
    p.add_argument('--adapter', default='php -n ' + shlex.quote(str(SQL / 'runner.php')) + ' --stream')
    p.add_argument('--query-timeout', type=float, default=15)
    p.add_argument('--commit', default='unknown')
    p.add_argument('--report', type=pathlib.Path, required=True)
    a = p.parse_args()
    if not 0 < a.query_timeout <= 300:
        p.error('query timeout must be between 0 and 300 seconds')
    if sqlite3.sqlite_version != '3.40.1':
        p.error('requires SQLite 3.40.1')
    report = {'commit': a.commit, 'sqlite': sqlite3.sqlite_version,
              'upstream_revision': REV, 'adapter': a.adapter, 'cases': []}
    a.report.parent.mkdir(parents=True, exist_ok=True)
    cache = {}
    for name in dict.fromkeys(a.case or CASES):
        suite = CASES[name][0]
        try:
            if suite not in cache:
                cache[suite] = load(suite, a.corpus_dir)
            case = run_case(name, cache[suite], shlex.split(a.adapter), a.query_timeout)
        except Exception as exc:
            case = {'case': name, 'status': 'ERROR', 'phase': 'fixture', 'error': str(exc)}
        report['cases'].append(case)
        tmp = a.report.with_suffix(a.report.suffix + '.tmp')
        tmp.write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
        tmp.replace(a.report)
        print(f"{name}: {case['status']} phase={case.get('phase')} "
              f"sqlite={case.get('sqlite_seconds')}s adapter={case.get('adapter_seconds', case.get('elapsed_in_phase'))}s",
              flush=True)
        if case['status'] != 'PASS':
            print(case.get('sql', case.get('error', '')), flush=True)
    return int(any(case['status'] != 'PASS' for case in report['cases']))


if __name__ == '__main__':
    raise SystemExit(main())
