#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Run pinned upstream SQLLogicTest select1–5 (integer and text query subset)."""
import argparse
import hashlib
import json
import pathlib
import re
import shlex
import sqlite3
import sys
import urllib.request
from sql_corpus import SQL, differential
from stream_adapter import Stream, Deadline
import time

REV = 'c93ac416f05635ff5cc490009add936d9753d01d'
BLOBS = {
    'select1': '3a488f4197395f47b3ab3e8d9da4d0cdcd04bc0b',
    'select2': 'db4c466ac88ed1a30d9dafe13709eceb26feb21c',
    'select3': '480de02e04d2ca5eadb975e809d44b3625add4aa',
    'select4': 'd49a66839cec14e5f45178c3fa03017fd00f5e84',
    'select5': '5c43e179e9f8e78bba3ab7839a49eed4e72349cf',
}


def parse(data):
    for block in re.split(r'\n[ \t]*\n', data.strip()):
        lines = block.splitlines()
        lines = [line for line in lines if not line.startswith('#')]
        if not lines:
            continue
        header = lines.pop(0)
        if re.fullmatch(r'hash-threshold \d+', header) and not lines:
            # Expected output already specifies literal values or a hash.
            continue
        if header == 'statement ok':
            if not lines:
                raise ValueError('empty statement')
            yield ('statement', '\n'.join(lines), None, None, None, None)
        elif re.fullmatch(r'query [IT]+ (nosort|rowsort|valuesort)( \S+)?', header):
            parts = header.split()
            types = parts[1]
            split = lines.index('----')
            yield ('query', '\n'.join(lines[:split]), types, lines[split+1:], parts[2], parts[3] if len(parts) == 4 else None)
        else:
            raise ValueError('unsupported directive: ' + header)


def verify(record, result, labels=None):
    kind, sql, types, expected, sort, label = record
    if 'error' in result or result.get('internal'):
        return False
    if kind == 'statement':
        return True
    width = len(types)
    rows = []
    for row in result['rows']:
        if len(row) != width:
            return False
        values = []
        for column, value in zip(types, row, strict=True):
            if value is None:
                values.append('NULL')
            elif column == 'I' and type(value) is int:
                values.append(str(value))
            elif column == 'T' and type(value) in (str, int):
                # Upstream slt_sqlite.c uses sqlite3_column_text(), not a type assertion.
                # This corpus contains integer and text values; other storage classes
                # remain unsupported until their SQLite rendering is implemented.
                raw = str(value).encode('utf-8').split(b'\0', 1)[0]
                values.append(''.join(chr(c) if 32 <= c <= 126 else '@' for c in raw) or '(empty)')
            else:
                return False
        rows.append(values)
    if sort == 'rowsort':
        rows.sort()
    values = [value for row in rows for value in row]
    if sort == 'valuesort':
        values.sort()
    if label is not None and labels is not None:
        signature = (width, tuple(values))
        if label in labels and labels[label] != signature:
            return False
        labels[label] = signature
    if len(expected) == 1:
        m = re.fullmatch(r'(\d+) values hashing to ([0-9a-f]{32})', expected[0])
        if m:
            digest = hashlib.md5(''.join(v + '\n' for v in values).encode(), usedforsecurity=False).hexdigest()
            return len(values) == int(m[1]) and digest == m[2]
    return values == expected


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('--suite', choices=sorted(BLOBS), default='select1')
    p.add_argument('--corpus', type=pathlib.Path, help='optional local copy of pinned file')
    p.add_argument('--adapter', default='php -n ' + shlex.quote(str(SQL / 'runner.php')) + ' --stream')
    p.add_argument('--query-timeout', type=float, default=15)
    p.add_argument('--suite-timeout', type=float, default=300)
    p.add_argument('--report', type=pathlib.Path, required=True)
    p.add_argument('--commit', default='unknown')
    a = p.parse_args()
    if not (0 < a.query_timeout <= a.suite_timeout):
        p.error('require 0 < query timeout <= suite timeout')
    if sqlite3.sqlite_version != '3.40.1':
        p.error('requires SQLite 3.40.1')
    blob = BLOBS[a.suite]
    url = f'https://raw.githubusercontent.com/gregrahn/sqllogictest/{REV}/test/{a.suite}.test'
    if a.corpus:
        raw = a.corpus.read_bytes()
    else:
        with urllib.request.urlopen(url, timeout=60) as response:
            raw = response.read(2_000_001)
    if len(raw) > 2_000_000 or hashlib.sha1(f'blob {len(raw)}\0'.encode() + raw, usedforsecurity=False).hexdigest() != blob:
        raise ValueError('upstream Git blob identity mismatch')
    records = list(parse(raw.decode('ascii')))
    if not records:
        raise ValueError('empty corpus')
    statements = [r[1] for r in records]
    expected = differential.sqlite_run(statements)
    report = {'commit': a.commit, 'upstream_revision': REV, 'upstream_blob': blob, 'suite': a.suite,
              'sha256': hashlib.sha256(raw).hexdigest(), 'sqlite': sqlite3.sqlite_version,
              'records': len(records), 'queries': sum(r[0] == 'query' for r in records),
              'oracle_failures': [], 'adapter_failures': [], 'adapter': a.adapter}
    oracle_labels, adapter_labels = {}, {}
    for i, (record, oracle) in enumerate(zip(records, expected, strict=True), 1):
        if not verify(record, oracle, oracle_labels):
            report['oracle_failures'].append({'record': i, 'sql': record[1]})
    report.update(passed=0, failed=0, timeout=0, not_run=len(records),
                  query_timeout=a.query_timeout, suite_timeout=a.suite_timeout, slowest=[])
    timings = []
    a.report.parent.mkdir(parents=True, exist_ok=True)

    def save():
        report['slowest'] = sorted(timings, key=lambda x: x['seconds'], reverse=True)[:20]
        tmp = a.report.with_suffix(a.report.suffix + '.tmp')
        tmp.write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
        tmp.replace(a.report)

    save()
    started = time.monotonic()
    try:
        with Stream(shlex.split(a.adapter), a.query_timeout, a.suite_timeout) as adapter:
            for i, record in enumerate(records, 1):
                sql = record[1]
                before = time.monotonic()
                try:
                    result, elapsed = adapter.execute(sql)
                except Deadline as exc:
                    report['timeout'] = 1
                    report['not_run'] -= 1
                    report['timeout_record'] = {'record': i, 'sql': sql, 'scope': exc.scope,
                                                'seconds': round(time.monotonic() - before, 3)}
                    print(f'TIMEOUT [{a.suite}/{i}] {exc.scope}: {sql}', flush=True)
                    break
                timings.append({'record': i, 'sql': sql, 'seconds': round(elapsed, 6)})
                report['not_run'] -= 1
                if verify(record, result, adapter_labels):
                    report['passed'] += 1
                else:
                    report['failed'] += 1
                    report['adapter_failures'].append({'record': i, 'sql': sql, 'error': result.get('error')})
                if i % 100 == 0:
                    print(f'{a.suite}: {i}/{len(records)} completed', flush=True)
                    save()
    except Exception as exc:
        report['adapter_error'] = str(exc)
    report['elapsed_seconds'] = round(time.monotonic() - started, 3)
    save()
    print(f"SQLLogicTest {a.suite}: {report['passed']}/{len(records)} passed; "
          f"{report['failed']} failed, {report['timeout']} timeout, {report['not_run']} not run; "
          f"{len(report['oracle_failures'])} upstream oracle mismatches")
    return int(bool(report['oracle_failures'] or report['failed'] or report['timeout']
                    or report['not_run'] or 'adapter_error' in report))


if __name__ == '__main__':
    sys.exit(main())
