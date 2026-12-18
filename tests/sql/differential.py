#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Differential test of the SQL layer against the stdlib SQLite.

Each file in cases/ is a script run on a fresh database in both engines: one statement per line,
`--` starts a comment, `@expect-error` before a line states that both engines must reject it.
Rows compare with their types, in order when the statement has ORDER BY and as multisets otherwise.
Column names compare as written, upper and lower case included.
`@reference-only` marks a statement whose answer differs between SQLite releases: it is compared only when
the stdlib SQLite is the reference release 3.40. For a rejected statement only the fact of rejection is compared. Every script runs on a memory
store, on a local store, and again after reopening the local store (persistence).
"""
import json
import pathlib
import shutil
import sqlite3
import subprocess
import sys
import tempfile

HERE = pathlib.Path(__file__).resolve().parent
RUNNER = HERE / 'runner.php'
REFERENCE = sqlite3.sqlite_version_info[:2] == (3, 40)


def statements(path):
    for line in path.read_text(encoding='utf-8').splitlines():
        line = line.strip()
        if line.startswith('@reference-only '):
            if not REFERENCE:
                continue
            line = line.removeprefix('@reference-only ')
        if line and not line.startswith('--'):
            yield line


def typed(rows):
    def one(v):
        if isinstance(v, dict):  # a blob or a non-finite real as the PHP runner prints it
            return ('bytes', v['blob']) if 'blob' in v else ('special', v['special'])
        if isinstance(v, float) and v != v:
            return ('special', 'nan')
        if isinstance(v, float) and v in (float('inf'), float('-inf')):
            return ('special', 'inf' if v > 0 else '-inf')
        return (type(v).__name__, v.hex() if isinstance(v, bytes) else v)
    return [[one(v) for v in row] for row in rows]


def sqlite_run(sql):
    lite = sqlite3.connect(':memory:', isolation_level=None)
    out = []
    for s in sql:
        try:
            cur = lite.execute(s)
            out.append({'rows': [list(r) for r in cur.fetchall()],
                        'columns': [d[0] for d in cur.description] if cur.description else []})
        except (sqlite3.Error, OverflowError) as error:
            out.append({'error': str(error)})
    return out


def gruglet_run(sql, directory=None, reopen=False):
    php = [shutil.which('php') or 'php', '-n', str(RUNNER)]
    args = [directory] if directory else []
    if reopen:
        args.append('--reopen')
    run = subprocess.run(php + args, input=json.dumps(sql), capture_output=True, text=True, timeout=300)
    if run.returncode or not run.stdout.startswith('['):
        sys.exit('runner failed: ' + run.stdout[:2000] + run.stderr[:2000])
    return json.loads(run.stdout)


def same(statement, want, got):
    if got.get('internal'):
        return False
    if 'error' in want or 'error' in got:
        return ('error' in want) == ('error' in got)
    a, b = typed(want['rows']), typed(got['rows'])
    if 'ORDER BY' not in statement.upper() and 'order by' not in statement:
        a, b = sorted(a, key=repr), sorted(b, key=repr)
    # Column names too, with their spelling: applications index rows by them.
    return a == b and (not want['columns'] or want['columns'] == got.get('columns'))


def main():
    wanted = [pathlib.Path(a) for a in sys.argv[1:]] or sorted((HERE / 'cases').glob('*.sql'))
    total = failures = 0
    for path in wanted:
        sql = list(statements(path))
        expected = sqlite_run(sql)
        with tempfile.TemporaryDirectory() as directory:
            runs = [('memory', gruglet_run(sql)), ('local', gruglet_run(sql, directory + '/db'))]
            reopened = gruglet_run(sql, directory + '/db2', reopen=True)
            runs.append(('reopened', reopened))
        for label, got in runs:
            for s, want, have in zip(sql, expected, got, strict=True):
                total += 1
                if not same(s, want, have):
                    failures += 1
                    print(f'FAIL [{path.stem}/{label}] {s}\n  sqlite : {want}\n  gruglet: {have}')
    print(f'SQL differential: {total} comparisons, {failures} differences (SQLite {sqlite3.sqlite_version})')
    sys.exit(1 if failures else 0)


if __name__ == '__main__':
    main()
