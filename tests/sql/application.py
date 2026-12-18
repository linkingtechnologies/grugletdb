#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Differential test of application-shaped workloads (tests/sql/domains/) against the stdlib SQLite.

    application.py [domain ...] [--seed N] [--quick]

Each domain is a script on synthetic data, run on a fresh database. Compared per statement: rows with their value
types (in order when the statement has ORDER BY, as multisets otherwise), column names, the affected rows of
writes, and rejections; a constraint violation must have the same message. After the script every table is read
again by a new process, so what was persisted is compared too, with the rowids and the list of tables and indexes.

GrugletDB runs on a memory store, a local store, a local store reopened before every statement, a durable local
store and, when PHP has OpenSSL, an encrypted one; --quick keeps the first and the reopened store. Set PHP_ARGS to
pass interpreter options. CONCAT() and other extensions are not here: SQLite 3.40.1 cannot answer for them.
"""
import argparse
import hashlib
import time
import importlib
import json
import os
import pathlib
import re
import shlex
import shutil
import sqlite3
import subprocess
import sys
import tempfile

import differential
from domains import NAMES
from domains.data import Data

HERE = pathlib.Path(__file__).resolve().parent
PHP = [shutil.which('php') or 'php', '-n', *shlex.split(os.environ.get('PHP_ARGS', ''))]
WRITES = ('INSERT', 'UPDATE', 'DELETE', 'REPLACE')
# State of a connection: not comparable once the connection has been replaced.
COUNTERS = re.compile(r'\b(changes|total_changes|last_insert_rowid)\s*\(', re.I)


def sql_of(step):
    return step if isinstance(step, str) else step[0]


def sqlite_run(lite, steps):
    out = []
    for step in steps:
        sql, params = (step, []) if isinstance(step, str) else step
        try:
            cur = lite.execute(sql, params)
            rows = [list(r) for r in cur.fetchall()]
            one = {'rows': rows, 'columns': [d[0] for d in cur.description] if cur.description else []}
            if sql.lstrip().upper().startswith(WRITES):
                one['affected'] = cur.rowcount
            out.append(one)
        except sqlite3.IntegrityError as error:
            out.append({'error': str(error), 'constraint': True})
        except (sqlite3.Error, OverflowError) as error:
            out.append({'error': str(error)})
    return out


def dump_statements(lite):
    """Reads of everything the script left behind."""
    out = ["SELECT type, name, tbl_name FROM sqlite_master WHERE name NOT LIKE 'sqlite_%' ORDER BY type, name"]
    for (name,) in lite.execute("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name").fetchall():
        order = 'name' if name == 'sqlite_sequence' else 'rowid'
        out.append(f'SELECT {order}, * FROM {name} ORDER BY {order}')
    return out


def gruglet_run(steps, directory, flags):
    args = ([directory] if directory else []) + flags
    run = subprocess.run(PHP + [str(HERE / 'runner.php')] + args, input=json.dumps(steps), capture_output=True,
                         text=True, encoding='utf-8', timeout=900)
    if run.returncode or not run.stdout.startswith('['):
        sys.exit('runner failed: ' + run.stdout[-2000:] + run.stderr[-2000:])
    return json.loads(run.stdout)


def same(step, want, got):
    if not differential.same(sql_of(step), want, got):
        return False
    if want.get('constraint'):
        return got['error'] == want['error']
    return 'affected' not in want or want['affected'] == got['affected']


def has_openssl():
    probe = subprocess.run(PHP + ['-r', 'echo (int) function_exists("openssl_encrypt");'], capture_output=True, text=True)
    return probe.stdout.strip() == '1'


def modes(quick):
    if quick:
        return [('memory', False, []), ('reopened', True, ['--reopen'])]
    out = [('memory', False, []), ('local', True, []), ('reopened', True, ['--reopen']), ('durable', True, ['--durable'])]
    if has_openssl():
        out.append(('encrypted', True, ['--encrypted', '--reopen']))
    return out


def main():
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument('domains', nargs='*')
    parser.add_argument('--report', type=pathlib.Path)
    parser.add_argument('--commit', default='unknown')
    parser.add_argument('--seed', type=int, default=1)
    parser.add_argument('--quick', action='store_true')
    parser.add_argument('--require-encrypted', action='store_true', help='fail if encrypted profile is unavailable')
    parser.add_argument('--show', type=int, default=8, help='differences printed per domain')
    args = parser.parse_args()
    unknown = set(args.domains) - set(NAMES)
    if unknown:
        parser.error(f'unknown domain: {", ".join(sorted(unknown))}; known: {", ".join(NAMES)}')
    selected, total, failures = modes(args.quick), 0, 0
    if args.require_encrypted and not any(m[0] == 'encrypted' for m in selected):
        parser.error('encrypted profile required but unavailable')
    report = {'schema': 1, 'commit': args.commit, 'sqlite': sqlite3.sqlite_version,
              'seed': args.seed, 'modes': [m[0] for m in selected], 'domains': [], 'sqlite_foreign_keys': True}
    if args.report:
        args.report.parent.mkdir(parents=True, exist_ok=True)
    def save():
        if args.report:
            tmp = args.report.with_suffix(args.report.suffix + '.tmp')
            tmp.write_text(json.dumps(report, indent=2, ensure_ascii=False) + '\n', encoding='utf-8')
            tmp.replace(args.report)
    report['status'] = 'INCOMPLETE'
    save()
    for name in args.domains or NAMES:
        steps = importlib.import_module('domains.' + name).script(Data(args.seed))
        lite = sqlite3.connect(':memory:', isolation_level=None)
        # Match GrugletDB's enforced FKs and the Camila API SQLite init command.
        lite.execute('PRAGMA foreign_keys = ON')
        if lite.execute('PRAGMA foreign_keys').fetchone() != (1,):
            raise RuntimeError('SQLite oracle must enforce foreign keys')
        expected = sqlite_run(lite, steps)
        dump = dump_statements(lite)
        expected_dump = sqlite_run(lite, dump)
        compared = differences = 0
        domain = {'name': name, 'statements': len(steps), 'dump_statements': len(dump),
                  'sha256': hashlib.sha256(json.dumps(steps, sort_keys=True, ensure_ascii=False).encode()).hexdigest(),
                  'modes': []}
        report['domains'].append(domain)
        domain['expected_reopened_counter_skips'] = sum(bool(COUNTERS.search(sql_of(step))) for step in steps + dump)
        for label, stored, flags in selected:
            started = time.monotonic()
            mode = {'name': label, 'comparisons': 0, 'differences': 0, 'skipped_counters': 0, 'errors': []}
            domain['modes'].append(mode)
            with tempfile.TemporaryDirectory() as directory:
                database = directory + '/db' if stored else None
                if database:
                    got = gruglet_run(steps, database, flags)
                    got += gruglet_run(dump, database, [f for f in flags if f != '--reopen'])
                else:
                    got = gruglet_run(steps + dump, database, flags)
            for step, want, have in zip(steps + dump, expected + expected_dump, got, strict=True):
                if '--reopen' in flags and COUNTERS.search(sql_of(step)):
                    mode['skipped_counters'] += 1
                    continue
                compared += 1
                mode['comparisons'] += 1
                if not same(step, want, have):
                    differences += 1
                    mode['differences'] += 1
                    if len(mode['errors']) < args.show:
                        mode['errors'].append({'step': step, 'sqlite': want, 'gruglet': have})
                    if differences <= args.show:
                        print(f'FAIL [{name}/{label}] {str(step)[:400]}\n  sqlite : {str(want)[:400]}\n  gruglet: {str(have)[:400]}')
            mode['seconds'] = round(time.monotonic() - started, 3)
            save()
        rejected = sum('error' in one for one in expected)
        print(f'{name}: {len(steps)} statements ({rejected} rejected by SQLite), {compared} comparisons, {differences} differences', flush=True)
        total += compared
        failures += differences
    print(f'Application SQL differential: {total} comparisons, {failures} differences; seed {args.seed}; '
          f'{", ".join(m[0] for m in selected)}; SQLite {sqlite3.sqlite_version}')
    report.update(status='FAIL' if failures else 'PASS', comparisons=total, differences=failures)
    save()
    sys.exit(1 if failures else 0)


if __name__ == '__main__':
    main()
