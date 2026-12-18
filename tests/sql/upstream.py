#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Statements of SQLite's own tests, run in both engines.

    upstream.py [FILE.test ...]

The files are the originals preserved in reference/sqlite/test/ (public domain). They are Tcl scripts for SQLite's
test harness and are read here, never executed: the SQL of do_execsql_test, execsql, db eval and count_steps, the
expressions of datetest and the calls of sqlite3_mprintf_*() (as printf()) are taken out, simple counting loops are
expanded, and each file's statements run in order on a fresh database. The answers come from the stdlib SQLite, not
from the files: many expectations there depend on the test harness. 3.40 only.
"""
import ast
import json
import operator
import os
import pathlib
import re
import shutil
import sqlite3
import struct
import subprocess
import sys
import time

import differential

HERE = pathlib.Path(__file__).resolve().parent
TESTS = HERE.parents[1] / 'reference' / 'sqlite' / 'test'
FILES = ['date.test', 'printf.test', 'printf2.test', 'where9.test', 'in.test', 'minmax.test']
ESCAPES = {'n': '\n', 't': '\t', 'r': '\r', 'f': '\f', 'v': '\v', 'a': '\a', 'b': '\b'}
OPERATORS = {ast.Add: operator.add, ast.Sub: operator.sub, ast.Mult: operator.mul, ast.LShift: operator.lshift,
             ast.FloorDiv: operator.floordiv, ast.Mod: operator.mod}
# Statements GrugletDB refuses or cannot answer alike, by file: (pattern, reason).
SKIP = {
    '*': [(r"(?i)'now'|current_(time|date|timestamp)|\brandom(blob)?\(|date\(\)|time\(\)|julianday\(\)|unixepoch\(\)|strftime\('[^']*'\)",
           'the clock or random numbers'),
          (r'(?i)^\s*(EXPLAIN|PRAGMA|ANALYZE|ATTACH|DETACH|VACUUM|REINDEX)\b', 'administrative statement'),
          (r'(?i)\bsqlite_(master|schema|stat|sequence|temp)', 'catalog of the SQLite file')],
    'where9.test': [(r'\bINDEXED\b', 'INDEXED BY and NOT INDEXED'),
                    (r'(FROM|JOIN) \((main\.)?t\d+\)', 'parenthesized table name'),
                    (r'CREATE TEMP|\bx9\b', 'TEMP table'),
                    (r'\bUSING\b', 'JOIN ... USING'),
                    (r'UNION ALL .*ORDER BY rowid', 'compound ORDER BY a rowid that is not selected'),
                    (r'LEFT JOIN t2 ON .* ORDER BY 1$', 'order of rows with equal sort keys')],
    'in.test': [(r'"hello"', 'double-quoted string'),
                (r'\bIN t4\b', 'IN table-name'),
                (r"AS '[ab]'", 'string as a table alias'),
                (r'ON t0\(c1 IN', 'index on an expression'),
                (r'ORDER BY \(t0\.c0 IN', 'aggregate ORDER BY an expression')],
}


def backslash(text, at):
    """The character(s) of the Tcl escape at text[at] == '\\' and the position after it."""
    c = text[at + 1:at + 2]
    if c == '\n':
        end = at + 2
        while text[end:end + 1] in (' ', '\t'):
            end += 1
        return ' ', end
    for pattern, base in ((r'x([0-9a-fA-F]{1,2})', 16), (r'u([0-9a-fA-F]{1,4})', 16), (r'([0-7]{1,3})', 8)):
        m = re.compile(pattern).match(text, at + 1)
        if m:
            return chr(int(m[1], base)), m.end()
    return ESCAPES.get(c, c), at + 2


def commands(script):
    """The commands of a Tcl script as lists of (kind, text) words; kind is brace, quote or bare."""
    at, n, words = 0, len(script), []
    while at < n:
        c = script[at]
        if c in ' \t\r':
            at += 1
        elif c == '\\' and script[at + 1:at + 2] == '\n':
            _, at = backslash(script, at)
        elif c in '\n;':
            if words:
                yield words
                words = []
            at += 1
        elif c == '#' and not words:
            while at < n and script[at] != '\n':
                at += 2 if script[at] == '\\' else 1
        elif c == '{':
            depth, start = 0, at + 1
            while at < n:
                if script[at] == '\\':
                    at += 2
                    continue
                depth += {'{': 1, '}': -1}.get(script[at], 0)
                at += 1
                if not depth:
                    break
            words.append(('brace', re.sub(r'\\\n[ \t]*', ' ', script[start:at - 1])))
        else:
            quoted, out, brackets = c == '"', '', 0
            at += quoted
            while at < n:
                c = script[at]
                if c == '\\':
                    if brackets:
                        out += script[at:at + 2]
                        at += 2
                    else:
                        piece, at = backslash(script, at)
                        out += piece
                    continue
                if not brackets and (c == '"' if quoted else c in ' \t\r\n;'):
                    break
                brackets += {'[': 1, ']': -1}.get(c, 0)
                out += c
                at += 1
            at += quoted
            words.append(('quote' if quoted else 'bare', out))
    if words:
        yield words


def arithmetic(expression):
    def walk(node):
        if isinstance(node, ast.Constant) and isinstance(node.value, int):
            return node.value
        if isinstance(node, ast.UnaryOp) and isinstance(node.op, ast.USub):
            return -walk(node.operand)
        if isinstance(node, ast.BinOp) and type(node.op) in OPERATORS:
            return OPERATORS[type(node.op)](walk(node.left), walk(node.right))
        raise ValueError(expression)
    return walk(ast.parse(expression.replace('/', '//'), mode='eval').body)


def literal(value):
    if isinstance(value, float):
        if value != value or value in (float('inf'), float('-inf')):
            return 'NULL' if value != value else ('9e999' if value > 0 else '-9e999')
        s = repr(value)
        return s if ('e' in s or '.' in s) else s + '.0'
    if isinstance(value, int):
        return str(value) if -2**63 < value < 2**63 else repr(float(value))
    return "'" + value.replace("'", "''") + "'"


def number(text):
    for read in (lambda: int(text, 0), lambda: int(text, 10), lambda: float(text)):
        try:
            return read()
        except ValueError:
            pass
    return text


def printf_call(name, args):
    """The SQL printf() for a call of the C test function sqlite3_mprintf_<name>."""
    kind = name.removeprefix('sqlite3_mprintf_')
    fmt, rest = args[0], args[1:]
    if kind in ('int', 'int64', 'long'):
        values = [number(a) for a in rest]
    elif kind == 'double':
        values = [number(rest[0]), number(rest[1]), float(number(rest[2]))]
    elif kind == 'str':
        values = [number(a) for a in rest[:2]] + rest[2:3]
    elif kind == 'stronly':
        values = rest[:1]
    elif kind == 'scaled':
        values = [float(number(rest[0])) * float(number(rest[1]))]
    elif kind == 'hexdouble':
        values = [struct.unpack('>d', bytes.fromhex(rest[0]))[0]]
    else:
        return None
    return 'SELECT printf(' + ', '.join([literal(fmt)] + [literal(v) for v in values]) + ')'


def split(sql):
    """Statements of an SQL script, without their semicolons."""
    out, piece = [], ''
    for part in sql.split(';'):
        piece += part + ';'
        if sqlite3.complete_statement(piece):
            statement = re.sub(r'(?m)^\s*--.*$', '', piece[:-1]).strip()
            if statement:
                out.append(re.sub(r'\s*\n\s*', ' ', re.sub(r'--[^\n\']*(?=\n|$)', '', statement)).strip())
            piece = ''
    return out


def extract(script, out):
    for words in commands(script):
        name, args = words[0][1], words[1:]
        sql = None
        if name == 'datetest' and len(args) >= 2:
            kind, expression = args[1]
            if kind != 'bare' or not re.search(r'[$\[]', expression):
                sql = f"SELECT coalesce({expression}, 'NULL')"
        elif name in ('do_execsql_test', 'do_catchsql_test'):
            body = [a for a in args if a[1] != '-db']
            if len(body) >= 2 and (body[1][0] == 'brace' or '$' not in body[1][1]):
                sql = body[1][1]
        elif name in ('execsql', 'catchsql', 'count_steps') and args:
            sql = args[0][1] if args[0][0] == 'brace' or not re.search(r'[$\[]', args[0][1]) else None
        elif name == 'db' and len(args) >= 2 and args[0][1] == 'eval':
            sql = args[1][1] if args[1][0] == 'brace' or not re.search(r'[$\[]', args[1][1]) else None
        elif name.startswith('sqlite3_mprintf_'):
            call = printf_call(name, [a[1] for a in args])
            if call:
                out.append(call)
        elif name in ('do_test', 'ifcapable') and len(args) >= 2:
            extract(args[1][1], out)
        elif name == 'for' and len(args) == 4:
            start = re.fullmatch(r'\s*set (\w+) (\d+)\s*', args[0][1])
            stop = re.fullmatch(r'\s*\$(\w+)\s*(<=|<)\s*(\d+)\s*', args[1][1])
            if start and stop and start[1] == stop[1] and args[2][1].strip() == 'incr ' + start[1]:
                for i in range(int(start[2]), int(stop[3]) + (stop[2] == '<=')):
                    body = re.sub(r'\$\{?' + start[1] + r'\b\}?', str(i), args[3][1])
                    try:
                        body = re.sub(r'\[expr \{?([-+*/%<() 0-9]+)\}?\]', lambda m: str(arithmetic(m[1])), body)
                    except (ValueError, SyntaxError):
                        break
                    extract(body, out)
        if sql is not None and '$' not in sql:
            out.extend(split(sql))


def statements(path):
    out = []
    extract(path.read_text(encoding='utf-8', errors='surrogateescape'), out)
    skip = SKIP['*'] + SKIP.get(path.name, [])
    return [s for s in out if not any(re.search(pattern, s) for pattern, _ in skip)], len(out)


def main():
    if sqlite3.sqlite_version_info[:2] != (3, 40):
        print(f'upstream statements: SKIP SQLite {sqlite3.sqlite_version} is not the 3.40 reference')
        return
    os.environ['TZ'] = 'UTC'  # PHP's default zone, for 'localtime' and 'utc'
    if hasattr(time, 'tzset'):
        time.tzset()
    wanted = [pathlib.Path(a) for a in sys.argv[1:]] or [TESTS / f for f in FILES]
    total = failures = 0
    for path in wanted:
        sql, found = statements(path)
        expected = differential.sqlite_run(sql)
        run = subprocess.run([shutil.which('php') or 'php', '-n', '-d', 'memory_limit=512M', str(HERE / 'runner.php')],
                             input=json.dumps(sql), capture_output=True, text=True, timeout=900)
        if run.returncode or not run.stdout.startswith('['):
            sys.exit(f'{path.name}: runner failed: ' + run.stdout[-1500:] + run.stderr[-1500:])
        bad = 0
        for s, want, got in zip(sql, expected, json.loads(run.stdout), strict=True):
            if not differential.same(s, want, got):
                bad += 1
                if bad <= int(os.environ.get('GRUGLET_UPSTREAM_SHOW', 8)):
                    print(f'FAIL [{path.name}] {s[:200]}\n  sqlite : {str(want)[:200]}\n  gruglet: {str(got)[:200]}')
        print(f'{path.name}: {len(sql)} statements ({found - len(sql)} skipped), {bad} differences')
        total += len(sql)
        failures += bad
    print(f'upstream statements: {total}, {failures} differences (SQLite {sqlite3.sqlite_version})')
    sys.exit(1 if failures else 0)


if __name__ == '__main__':
    main()
