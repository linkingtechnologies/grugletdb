#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Functions GrugletDB offers beyond SQLite 3.40.1: CONCAT(), with the semantics of SQLite 3.44 and later.

The expected answers are written here; with a stdlib SQLite that has concat() they are checked against it too.
"""
import json
import pathlib
import shutil
import sqlite3
import subprocess
import sys

HERE = pathlib.Path(__file__).resolve().parent
SETUP = [
    'CREATE TABLE people(id INTEGER PRIMARY KEY, cognome TEXT, nome TEXT, n INTEGER)',
    "INSERT INTO people VALUES(1, 'Rossi', 'Anna', 7), (2, 'Verdi', NULL, 0), (3, NULL, NULL, NULL), (4, 'D''Angelo', '', 2)",
    'CREATE TABLE moves(resource TEXT)',
    "INSERT INTO moves VALUES('Rossi Anna'), ('Verdi '), (' '), ('D''Angelo ')",
]
CASES = [
    ("SELECT concat(cognome, ' ', nome) FROM people ORDER BY id", [['Rossi Anna'], ['Verdi '], [' '], ["D'Angelo "]]),
    ('SELECT concat(cognome), concat(n, nome), typeof(concat(n)) FROM people ORDER BY id',
     [['Rossi', '7Anna', 'text'], ['Verdi', '0', 'text'], ['', '', 'text'], ["D'Angelo", '2', 'text']]),
    ("SELECT concat(NULL), concat(NULL, NULL), concat('a', NULL, 'b'), concat(1, 2.5, x'41'), concat(1.0, 1e20)",
     [['', '', 'ab', '12.5A', '1.01.0e+20']]),
    # The join of a Camila report: the movement holds "surname name".
    ("SELECT p.id FROM moves m JOIN people p ON concat(p.cognome, ' ', p.nome) = m.resource ORDER BY p.id",
     [[1], [2], [3], [4]]),
]
REJECTED = ['SELECT concat()']


def main():
    statements = SETUP + [sql for sql, _ in CASES] + REJECTED
    run = subprocess.run([shutil.which('php') or 'php', '-n', str(HERE / 'runner.php')], input=json.dumps(statements),
                         capture_output=True, text=True, encoding='utf-8', timeout=60)
    if run.returncode or not run.stdout.startswith('['):
        sys.exit('runner failed: ' + run.stdout[-2000:] + run.stderr[-2000:])
    got = json.loads(run.stdout)[len(SETUP):]
    if sqlite3.sqlite_version_info >= (3, 44):
        lite = sqlite3.connect(':memory:', isolation_level=None)
        for sql in SETUP:
            lite.execute(sql)
        for sql, expected in CASES:
            assert [list(r) for r in lite.execute(sql)] == expected, ('the expected answer is wrong', sql)
    for (sql, expected), result in zip(CASES, got):
        assert result.get('rows') == expected, (sql, result)
    for sql, result in zip(REJECTED, got[len(CASES):]):
        assert 'error' in result and not result.get('internal'), (sql, result)
    print(f'CONCAT extension: {len(CASES) + len(REJECTED)} statements PASS'
          + (f', answers confirmed by SQLite {sqlite3.sqlite_version}' if sqlite3.sqlite_version_info >= (3, 44) else ''))


if __name__ == '__main__':
    main()
