#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Random WHERE clauses that can be answered through the primary key or an index, compared with the stdlib SQLite.

    lookups.py [SEEDS] [QUERIES]

IN lists and subqueries, OR, ranges and lone min()/max() of the rowid, over columns of each affinity with NULLs and
values that compare equal across types, on indexes that are composite, unique or NOCASE, with and without ANALYZE,
including UPDATE and DELETE through the same lookups. An index must never change a result. 3.40 only.
"""
import random
import sqlite3
import sys
import tempfile

import differential

COLUMNS = {'a': 'INTEGER', 'b': 'TEXT', 'c': 'REAL', 'd': '', 'e': 'NUMERIC', 'f': 'TEXT COLLATE NOCASE'}
NAMES = ['id'] + list(COLUMNS)
VALUES = ['NULL', '0', '1', '2', '3', '5', '-1', '1.0', '2.5', "'1'", "'2'", "' 3'", "'1.0'", "'01'", "'a'", "'A'",
          "'ab'", "'b'", "''"]


def value(r):
    return r.choice(VALUES)


def term(r, depth):
    column = r.choice(NAMES)
    kind = r.randrange(12 if depth < 2 else 9)
    if kind < 3:
        return f'{column} = {value(r)}'
    if kind < 5:
        items = ', '.join(value(r) for _ in range(r.choice([0, 1, 2, 3, 5, 20])))
        return f"{column} {'NOT ' if r.random() < 0.08 else ''}IN ({items})"
    if kind == 5:
        inner = r.choice(NAMES)
        return f'{column} IN (SELECT {inner} FROM s WHERE k < {r.randrange(12)})'
    if kind == 6:
        return f"{column} {r.choice(['<', '<=', '>', '>='])} {value(r)}"
    if kind == 7:
        return f'{column} BETWEEN {value(r)} AND {value(r)}'
    if kind == 8:
        return f"{column} COLLATE {r.choice(['NOCASE', 'BINARY'])} {r.choice(['=', 'IN'])} ({value(r)})"
    operator = ' OR ' if kind < 11 else ' AND '
    return '(' + operator.join(term(r, depth + 1) for _ in range(r.choice([2, 2, 3]))) + ')'


def where(r):
    return ' AND '.join(term(r, 0) for _ in range(r.choice([1, 1, 1, 2, 3])))


def schema(r):
    sql = ['CREATE TABLE t(id INTEGER PRIMARY KEY, ' + ', '.join(f'{n} {t}' for n, t in COLUMNS.items()) + ', u INTEGER)',
           'CREATE TABLE s(k INTEGER PRIMARY KEY, ' + ', '.join(f'{n} {t}' for n, t in COLUMNS.items()) + ')']
    for i, columns in enumerate(r.sample(
            ['a', 'b', 'c', 'd', 'e', 'f', 'a, b', 'b, c', 'f, a', 'b COLLATE NOCASE', 'd, e, a'], r.randrange(2, 6))):
        sql.append(f'CREATE INDEX i{i} ON t({columns})')
    if r.random() < 0.5:
        sql.append('CREATE UNIQUE INDEX iu ON t(u)')
    names = ', '.join(COLUMNS)
    for i in range(1, r.choice([8, 40, 120])):
        row = ', '.join(value(r) for _ in COLUMNS)
        sql.append(f'INSERT INTO t(id, {names}, u) VALUES ({i}, {row}, {i if r.random() < 0.8 else "NULL"})')
    for i in range(1, 12):
        sql.append(f'INSERT INTO s(k, {names}) VALUES ({i}, ' + ', '.join(value(r) for _ in COLUMNS) + ')')
    if r.random() < 0.3:
        sql.append('ANALYZE t')
    return sql


def queries(r, count):
    sql = []
    for _ in range(count):
        condition = where(r)
        if r.random() < 0.1:
            condition = condition.replace('a = ', 'u = ').replace('a IN', 'u IN')
        kind = r.randrange(12)
        if kind < 4:
            sql.append(f'SELECT id, a, b FROM t WHERE {condition} ORDER BY id')
        elif kind == 4:
            sql.append(f'SELECT id FROM t WHERE {condition} ORDER BY id DESC LIMIT {r.randrange(1, 4)}')
        elif kind == 5:
            sql.append(f'SELECT id, c, d FROM t WHERE {condition}')
        elif kind in (6, 7):
            sql.append(f"SELECT {r.choice(['max', 'min'])}(id){r.choice(['', ' + 1'])} FROM t WHERE {condition}")
        elif kind == 8:
            sql.append(f'SELECT count(*), sum(a) FROM t WHERE {condition}')
        elif kind == 9:
            sql.append(f'SELECT t.id, s.k FROM t JOIN s ON s.k = t.id % 7 WHERE {condition.replace("id ", "t.id ")}'
                       if 'SELECT' not in condition and 'IN ()' not in condition else f'SELECT id FROM t WHERE {condition}')
        elif kind == 10 and r.random() < 0.4:
            sql.append(f'UPDATE t SET a = {value(r)} WHERE {condition}')
            sql.append('SELECT * FROM t ORDER BY id')
        elif kind == 11 and r.random() < 0.2:
            sql.append(f'DELETE FROM t WHERE {condition}')
            sql.append('SELECT id FROM t ORDER BY id')
        else:
            sql.append(f'SELECT {r.choice(["max", "min"])}(id) FROM t')
    return sql


def main():
    if sqlite3.sqlite_version_info[:2] != (3, 40):
        print(f'index lookups: SKIP SQLite {sqlite3.sqlite_version} is not the 3.40 reference')
        return
    seeds = int(sys.argv[1]) if len(sys.argv) > 1 else 4
    count = int(sys.argv[2]) if len(sys.argv) > 2 else 500
    total = failures = 0
    for seed in range(1, seeds + 1):
        r = random.Random(seed)
        # Several small tables: the choice of index depends on which ones exist.
        for batch in range(max(1, count // 100)):
            sql = schema(r) + queries(r, min(count, 100))
            expected = differential.sqlite_run(sql)
            with tempfile.TemporaryDirectory() as directory:
                got = differential.gruglet_run(sql, directory + '/db' if batch % 2 else None)
            for at, (s, want, have) in enumerate(zip(sql, expected, got, strict=True)):
                total += 1
                if not differential.same(s, want, have):
                    failures += 1
                    if failures <= 8:
                        print(f'FAIL [seed {seed} batch {batch} statement {at}] {s}\n  sqlite : {str(want)[:400]}\n'
                              f'  gruglet: {str(have)[:400]}\n  schema : {[q for q in sql if "INDEX" in q]}')
    print(f'index lookups: {total} comparisons, {failures} differences (SQLite {sqlite3.sqlite_version})')
    sys.exit(1 if failures else 0)


if __name__ == '__main__':
    main()
