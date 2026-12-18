#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Random printf(), quote(), round() and text of reals against the stdlib SQLite 3.40.

    printf_differential.py [SEED [COUNT]]

Results compare by type and bytes: a precision counted in bytes can cut a character. SQLite changed how it computes
decimal digits in 3.43, so with another release the comparison is skipped.
"""
import json
import math
import pathlib
import random
import shutil
import sqlite3
import struct
import subprocess
import sys

HERE = pathlib.Path(__file__).resolve().parent
TEXTS = ['', 'a', 'abc', "l'auto", 'say "x"', 'Città', '日本語テキスト', 'é', '12abc', '1e3', '  3.9xyz', 'a b  c']
SPECIAL = [0.0, 0.1, 0.2, 0.30000000000000004, 2.675, 1.005, 0.5, 1.5, 2.5, -0.5, 1e15, 1e16, 1e-5,
           9.999999999999999e22, 100.0, 1 / 3, 2 / 3, 1e100, 1e-100, 5e-324, 1.7976931348623157e308]


class Generator:
    def __init__(self, seed):
        self.rng = random.Random(seed)
        self.lite = sqlite3.connect(':memory:')

    def real(self):
        # Far from 1, SQLite 3.40 can read a literal as a neighbour of the nearest double: draw another one then.
        while True:
            v = self.any_real()
            if self.lite.execute('SELECT ' + literal(v)).fetchone()[0] == v:
                return v

    def any_real(self):
        rng = self.rng
        k = rng.randrange(8)
        if k == 0:
            return round(rng.uniform(-10000, 10000), rng.randrange(5))
        if k == 1:
            return rng.choice(SPECIAL)
        if k == 2:  # halves, where rounding rules differ
            if rng.random() < 0.6:
                return rng.randrange(-10**6, 10**6) + rng.choice([0.5, 0.25, 0.125, 0.05, 0.005, 0.0005])
            return float(rng.randrange(10**15, 9 * 10**15) // 10 * 10 + 5) / 10**rng.randrange(0, 20)
        if k == 3:
            return rng.randrange(1, 10**9) / 10**rng.randrange(0, 12)
        while True:
            v = struct.unpack('d', struct.pack('Q', rng.getrandbits(64)))[0]
            if math.isfinite(v):
                break
        if k == 4 or (k == 5 and abs(v) < 1e30):
            return v
        return rng.uniform(-1, 1) * 10**rng.randrange(-20, 20)

    def integer(self):
        rng = self.rng
        return rng.choice([0, 1, -1, 7, 42, -12345, 1234567, 2**31, -2**31, 2**63 - 1, -2**63,
                           rng.randrange(-10**18, 10**18), rng.randrange(-100, 100)])

    def value(self):
        return self.rng.choice([self.real, self.integer, lambda: self.rng.choice(TEXTS), lambda: None])()

    def conversion(self):
        """One conversion and the arguments it takes."""
        rng = self.rng
        c = rng.choice('dddiuxXofffeeEgggGsssqQwcz%%nrpTk')
        flags = ''.join(f for f in '-+ #!0,' if rng.random() < 0.12)
        width = rng.choice(['', '', '', str(rng.randrange(1, 30)), '*'])
        precision = rng.choice(['', '', '.' + str(rng.randrange(0, 25)), '.*', '.'])
        args = []
        if width == '*':
            args.append(rng.randrange(-20, 20))
        if precision == '.*':
            args.append(rng.randrange(-10, 15))
        if c in 'feEgG':
            args.append(rng.choice([self.real(), self.real(), self.real(), self.value()]))
        elif c in 'diuxXorp':
            args.append(rng.choice([self.integer(), self.integer(), self.value()]))
        elif c in 'sqQwcz':
            args.append(self.value())
        return '%' + flags + width + precision + rng.choice(['', '', 'l', 'll']) + c, args

    def statement(self):
        rng = self.rng
        k = rng.randrange(10)
        if k == 0:
            return exact(f'quote({literal(self.value())})')
        if k == 1:
            decimals = rng.choice(['0', '1', '2', '3', '5', '10', '15', '30', '-1', '99'])
            return f'SELECT round({literal(self.real())}, {decimals}), round({literal(self.real())})'
        if k == 2:
            return f"SELECT '' || {literal(self.real())}, CAST({literal(self.real())} AS TEXT)"
        fmt, args = '', []
        for _ in range(rng.choice([1, 1, 1, 2, 3])):
            text, taken = self.conversion()
            fmt += rng.choice(['', 'x=', ' ']) + text
            args += taken
        if rng.random() < 0.05:
            args = args[:-1]
        return exact('printf(' + ', '.join([literal(fmt)] + [literal(a) for a in args]) + ')')


def literal(v):
    if v is None:
        return 'NULL'
    if isinstance(v, str):
        return "'" + v.replace("'", "''") + "'"
    if isinstance(v, float):
        s = repr(v)
        return s if ('e' in s or '.' in s) else s + '.0'
    return '(-9223372036854775807-1)' if v == -2**63 else str(v)


def exact(expression):
    return f'SELECT typeof({expression}), hex({expression})'


def normalize(v):
    if isinstance(v, float) and math.isinf(v):
        return ('special', 'inf' if v > 0 else '-inf')
    if isinstance(v, dict):
        return ('special', v.get('special'))
    return (type(v).__name__, v)


def main():
    if sqlite3.sqlite_version_info[:2] != (3, 40):
        print(f'printf differential: SKIP SQLite {sqlite3.sqlite_version} is not the 3.40 reference')
        return
    seed = int(sys.argv[1]) if len(sys.argv) > 1 else 1
    count = int(sys.argv[2]) if len(sys.argv) > 2 else 4000
    generator = Generator(seed)
    sql = [generator.statement() for _ in range(count)]
    lite = sqlite3.connect(':memory:')
    want = [list(lite.execute(s).fetchone()) for s in sql]
    run = subprocess.run([shutil.which('php') or 'php', '-n', str(HERE / 'runner.php')], input=json.dumps(sql),
                         capture_output=True, text=True, timeout=600)
    if run.returncode or not run.stdout.startswith('['):
        sys.exit('runner failed: ' + run.stdout[:2000] + run.stderr[:2000])
    failures = limited = 0
    for statement, expected, got in zip(sql, want, json.loads(run.stdout), strict=True):
        if got.get('error', '').startswith('printf width too large'):
            limited += 1  # GrugletDB caps width and precision of numbers at 100000
            continue
        have = None if 'error' in got else [normalize(v) for v in got['rows'][0]]
        if have != [normalize(v) for v in expected]:
            failures += 1
            if failures <= 10:
                print(f'FAIL {statement}\n  sqlite : {str(expected)[:300]}\n  gruglet: {str(got)[:300]}')
    print(f'printf differential seed {seed}: {count} statements, {failures} differences, '
          f'{limited} over the width cap (SQLite {sqlite3.sqlite_version})')
    sys.exit(1 if failures else 0)


if __name__ == '__main__':
    main()
