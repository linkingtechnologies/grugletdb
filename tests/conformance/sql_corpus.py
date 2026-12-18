#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Shared SQL case corpus and JSON subprocess adapter contract."""
import argparse
import hashlib
import json
import pathlib
import shlex
import sqlite3
import subprocess
import sys
import time
import platform

SQL = pathlib.Path(__file__).resolve().parents[1] / 'sql'
sys.path.insert(0, str(SQL))
import differential


def compare(command, statements):
    run = subprocess.run(command, input=json.dumps(statements), capture_output=True,
                         encoding='utf-8', timeout=300)
    if run.returncode:
        raise RuntimeError(f'adapter exit {run.returncode}: {run.stderr[-2000:]}')
    results = json.loads(run.stdout)
    if not isinstance(results, list) or len(results) != len(statements):
        raise ValueError('adapter must return one outcome per statement')
    for item in results:
        if not isinstance(item, dict):
            raise ValueError('invalid adapter outcome')
        if 'error' not in item and not (
            isinstance(item.get('rows'), list) and isinstance(item.get('columns'), list)
        ):
            raise ValueError('invalid adapter success outcome')
    return results


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--adapter', action='append', metavar='NAME=COMMAND',
                        help='repeatable JSON stdin/stdout adapter; default is native PHP')
    parser.add_argument('--report', type=pathlib.Path, required=True)
    parser.add_argument('--commit', default='unknown')
    args = parser.parse_args()
    if sqlite3.sqlite_version != '3.40.1':
        parser.error('expected pinned SQLite 3.40.1, got ' + sqlite3.sqlite_version)
    adapters = {}
    for entry in args.adapter or ['php-original=php -n ' + shlex.quote(str(SQL / 'runner.php'))]:
        name, sep, command = entry.partition('=')
        if not sep or not name or not command or name in adapters:
            parser.error('invalid or duplicate adapter: ' + entry)
        adapters[name] = shlex.split(command)
    cases = sorted((SQL / 'cases').glob('*.sql'))
    if not cases:
        parser.error('empty SQL corpus')
    report = {'schema': 1, 'commit': args.commit, 'sqlite': sqlite3.sqlite_version,
              'python': platform.python_version(), 'platform': platform.platform(),
              'profile': 'memory', 'corpus': [], 'adapters': {}}
    for name in adapters:
        report['adapters'][name] = {'pass': 0, 'fail': 0, 'errors': [], 'cases': []}
    for path in cases:
        statements = list(differential.statements(path))
        if not statements:
            parser.error('empty case: ' + path.name)
        report['corpus'].append({'file': path.name, 'sha256': hashlib.sha256(path.read_bytes()).hexdigest(),
                                 'statements': len(statements)})
        expected = differential.sqlite_run(statements)
        for name, command in adapters.items():
            summary = report['adapters'][name]
            start = time.monotonic()
            passed = failed = 0
            try:
                actual = compare(command, statements)
                for index, (sql, want, have) in enumerate(zip(statements, expected, actual, strict=True), 1):
                    if differential.same(sql, want, have):
                        passed += 1
                    else:
                        failed += 1
                        summary['errors'].append({'file': path.name, 'statement': index,
                                                  'sql': sql, 'kind': 'mismatch'})
            except (OSError, RuntimeError, ValueError, TypeError, KeyError, subprocess.TimeoutExpired) as exc:
                failed = len(statements)
                summary['errors'].append({'file': path.name, 'kind': 'adapter-error', 'detail': str(exc)})
            summary['pass'] += passed
            summary['fail'] += failed
            summary['cases'].append({'file': path.name, 'pass': passed, 'fail': failed,
                                     'seconds': round(time.monotonic() - start, 3)})
    args.report.parent.mkdir(parents=True, exist_ok=True)
    args.report.write_text(json.dumps(report, indent=2, ensure_ascii=False) + '\n', encoding='utf-8')
    for name, summary in report['adapters'].items():
        print(f"{name}: {summary['pass']} passed, {summary['fail']} failed")
    return int(any(s['fail'] or not s['pass'] for s in report['adapters'].values()))


if __name__ == '__main__':
    sys.exit(main())
