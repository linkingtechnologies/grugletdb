#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Random differential test of the SQL layer against the stdlib SQLite.

A seed builds a small random schema, fills it with values of mixed types (NULLs included) and then
runs random read-only statements on both engines: expressions with affinities and collations, joins,
aggregates, correlated subqueries, CTEs and compound selects. Results are compared like
differential.py does. A statement SQLite rejects must be rejected by GrugletDB and the other way round.

    fuzz.py [--seeds N] [--first S] [--queries Q] [--keep]
"""
import argparse
import random
import re
import sys

import differential as d

TYPES = ['INTEGER', 'TEXT', 'REAL', 'NUMERIC', '', 'VARCHAR(10)', 'BOOLEAN']
WORDS = ['a', 'B', 'abc', 'ABC', 'Abc', 'x y', '', '10', '2.5', ' 7', 'zeta', 'é', '0x10', '1e2']


class Gen:
    def __init__(self, seed):
        self.r = random.Random(seed)
        self.tables = {}
        self.in_compound = False

    def pick(self, seq):
        return self.r.choice(seq)

    def chance(self, p):
        return self.r.random() < p

    # ---- data ----
    def literal(self, kind=None):
        r = self.r
        kind = kind or self.pick(['int', 'int', 'real', 'text', 'text', 'null'])
        if kind == 'int':
            return str(self.pick([0, 1, 2, 3, -1, 5, 10, 100, 2 ** 31, -7, r.randint(-20, 20)]))
        if kind == 'real':
            return self.pick(['0.5', '1.5', '-2.25', '3.0', '1e3', '0.1', str(round(r.uniform(-9, 9), 2))])
        if kind == 'text':
            return "'" + self.pick(WORDS).replace("'", "''") + "'"
        return 'NULL'

    def schema(self):
        out = []
        for t in range(self.r.randint(2, 3)):
            name = f't{t}'
            cols = []
            for c in range(self.r.randint(2, 4)):
                cols.append((f'c{c}', self.pick(TYPES), self.pick(['', '', '', ' COLLATE NOCASE', ' COLLATE RTRIM'])))
            pk = self.chance(0.5)
            defs = []
            for i, (n, ty, co) in enumerate(cols):
                extra = ''
                if i == 0 and pk:
                    ty, co, extra = 'INTEGER', '', ' PRIMARY KEY'
                defs.append(f'{n} {ty}{co}{extra}'.replace('  ', ' '))
            self.tables[name] = [c[0] for c in cols]
            out.append(f'CREATE TABLE {name}({", ".join(defs)})')
            for i in range(self.r.randint(0, 10)):
                vals = []
                for j, c in enumerate(cols):
                    if j == 0 and pk:
                        vals.append(str(i + 1))
                    else:
                        vals.append(self.literal())
                out.append(f'INSERT INTO {name} VALUES({", ".join(vals)})')
            if self.chance(0.3):
                out.append(f'CREATE INDEX i_{name} ON {name}({cols[-1][0]})')
        return out

    # ---- expressions ----
    def column(self, scope):
        alias = self.pick(list(scope))
        col = self.pick(scope[alias])
        return f'{alias}.{col}' if self.chance(0.5) or len(scope) > 1 else col

    def expr(self, scope, depth=0):
        r = self.r
        if depth > 3 or self.chance(0.25):
            return self.column(scope) if scope and self.chance(0.7) else self.literal()
        e = lambda: self.expr(scope, depth + 1)
        kinds = ['arith', 'cmp', 'cmp', 'logic', 'func', 'case', 'in', 'between', 'like', 'isnull', 'cast',
                 'concat', 'coalesce', 'not', 'subq']
        # A COLLATE inside a branch of a compound select changes the collation of the whole column in ways
        # that depend on which branch SQLite looks at first; the curated cases cover that.
        if not self.in_compound:
            kinds.append('collate')
        kind = self.pick(kinds)
        if kind == 'arith':
            return f'({e()} {self.pick(["+", "-", "*", "/", "%"])} {e()})'
        if kind == 'cmp':
            return f'({e()} {self.pick(["=", "<>", "<", "<=", ">", ">=", "IS", "IS NOT"])} {e()})'
        if kind == 'logic':
            return f'({e()} {self.pick(["AND", "OR"])} {e()})'
        if kind == 'not':
            return f'(NOT {e()})'
        if kind == 'func':
            f = self.pick([('abs', 1), ('length', 1), ('upper', 1), ('lower', 1), ('typeof', 1), ('round', 1), ('round', 3),
                           ('substr', 2), ('substr', 3), ('ifnull', 2), ('nullif', 2), ('trim', 1), ('max', 2), ('min', 2),
                           ('instr', 2), ('replace', 3), ('hex', 1), ('sign', 1), ('coalesce', 3),
                           ('printf', 2), ('unicode', 1), ('ltrim', 2), ('rtrim', 1)])
            if f[0] == 'round' and f[1] == 3:
                # SQLite formats with at most 16 significant digits (and long double), so keep the precision small.
                return f"round({e()}, {self.pick([0, 1, 2, 3])})"
            if f[0] == 'printf':
                return f"printf({self.pick(['%d', '%s', '%5.2f', '%x', '%05d', '%-4s|', '%q'])}, {e()})"
            return f'{f[0]}({", ".join(e() for _ in range(f[1]))})'
        if kind == 'case':
            if self.chance(0.5):
                return f'(CASE WHEN {e()} THEN {e()} WHEN {e()} THEN {e()} ELSE {e()} END)'
            return f'(CASE {e()} WHEN {e()} THEN {e()} ELSE {e()} END)'
        if kind == 'in':
            items = ', '.join(e() for _ in range(r.randint(1, 3)))
            return f'({e()} {self.pick(["IN", "NOT IN"])} ({items}))'
        if kind == 'between':
            return f'({e()} {self.pick(["", "NOT "])}BETWEEN {e()} AND {e()})'
        if kind == 'like':
            pat = "'" + self.pick(['a%', '%b%', '_bc', 'A%', '%', '1%', '']) + "'"
            # The reference SQLite here is built with LIKE_DOESNT_MATCH_BLOBS; stock SQLite (and GrugletDB)
            # compare a blob with LIKE as text, so the operand is cast to text first.
            return f'(CAST({e()} AS TEXT) {self.pick(["LIKE", "NOT LIKE", "GLOB"])} {pat})'
        if kind == 'isnull':
            return f'({e()} IS {self.pick(["", "NOT "])}NULL)'
        if kind == 'cast':
            return f'CAST({e()} AS {self.pick(["INTEGER", "REAL", "TEXT", "NUMERIC", "BLOB"])})'
        if kind == 'concat':
            return f'({e()} || {e()})'
        if kind == 'coalesce':
            return f'coalesce({e()}, {e()})'
        if kind == 'collate':
            return f'({e()} {self.pick(["=", "<", ">"])} {e()} COLLATE {self.pick(["NOCASE", "BINARY", "RTRIM"])})'
        if kind == 'subq' and depth < 2:
            return self.subquery(scope)
        return self.literal()

    def subquery(self, outer):
        t = self.pick(list(self.tables))
        alias = f's{self.r.randint(0, 99)}'
        inner = {alias: self.tables[t]}
        scope = dict(outer)
        scope.update(inner)
        where = f' WHERE {self.expr(scope, 3)}' if self.chance(0.7) else ''
        kind = self.pick(['scalar', 'in', 'exists', 'count'])
        col = self.pick(self.tables[t])
        if kind == 'exists':
            return f'EXISTS(SELECT 1 FROM {t} {alias}{where})'
        if kind == 'in':
            return f'({self.expr(outer, 3)} IN (SELECT {alias}.{col} FROM {t} {alias}{where}))'
        if kind == 'count':
            return f'(SELECT count(*) FROM {t} {alias}{where})'
        return f'(SELECT {alias}.{col} FROM {t} {alias}{where} ORDER BY 1 LIMIT 1)'

    def aggregate(self, scope):
        # Sums of reals depend on the order the rows are added; with a join the two engines may differ in it.
        pool = ['count(*)', 'count({c})', 'count(DISTINCT {c})', 'min({c})', 'max({c})']
        if len(scope) == 1:
            pool += ['sum({c})', 'total({c})', 'avg({c})']
        f = self.pick(pool)  # group_concat without ORDER BY follows the scan order: unspecified
        return f.format(c=self.column(scope))

    # ---- statements ----
    def source(self):
        names = list(self.tables)
        t = self.pick(names)
        scope = {t: self.tables[t]}
        sql = f'{t}'
        if self.chance(0.3):
            u = self.pick(names)
            a = 'u1' if u == t else u
            scope[a] = self.tables[u]
            on = f'{self.column(scope)} = {self.column(scope)}'
            sql = f'{t} {self.pick(["JOIN", "LEFT JOIN", "CROSS JOIN"])} {u}{" " + a if a != u else ""}'
            sql += f' ON {on}' if 'CROSS' not in sql else ''
        return sql, scope

    def select(self):
        sql, scope = self.source()
        shape = self.pick(['plain', 'plain', 'plain', 'agg', 'group', 'distinct', 'compound', 'cte'])
        n = self.r.randint(1, 3)
        if shape == 'agg':
            cols = ', '.join(self.aggregate(scope) for _ in range(n))
            return f'SELECT {cols} FROM {sql}' + self.where(scope)
        if shape == 'group':
            g = self.column(scope)
            cols = f'{g}, ' + ', '.join(self.aggregate(scope) for _ in range(n))
            having = f' HAVING {self.aggregate(scope)} {self.pick([">", "<", "="])} {self.literal("int")}' if self.chance(0.3) else ''
            return f'SELECT {cols} FROM {sql}{self.where(scope)} GROUP BY {g}{having} ORDER BY {", ".join(str(i + 1) for i in range(n + 1))}'
        cols = ', '.join(self.expr(scope) for _ in range(n))
        order = f' ORDER BY {", ".join(str(i + 1) for i in range(n))}' if self.chance(0.5) else ''
        limit = f' LIMIT {self.r.randint(0, 5)} OFFSET {self.r.randint(0, 3)}' if order and self.chance(0.4) else ''
        if shape == 'distinct':
            return f'SELECT DISTINCT {cols} FROM {sql}{self.where(scope)}{order}{limit}'
        if shape == 'compound':
            self.in_compound = True
            cols = ', '.join(self.expr(scope) for _ in range(n))
            sql2, scope2 = self.source()
            cols2 = ', '.join(self.expr(scope2) for _ in range(n))
            op = self.pick(['UNION', 'UNION ALL', 'INTERSECT', 'EXCEPT'])
            self.in_compound = False
            return (f'SELECT {cols} FROM {sql}{self.where(scope)} {op} SELECT {cols2} FROM {sql2}{self.where(scope2)}'
                    f' ORDER BY {", ".join(str(i + 1) for i in range(n))}')
        if shape == 'cte':
            inner = f'SELECT {cols} FROM {sql}{self.where(scope)}'
            names = ', '.join(f'k{i}' for i in range(n))
            return f'WITH w({names}) AS ({inner}) SELECT * FROM w ORDER BY {", ".join(str(i + 1) for i in range(n))}'
        return f'SELECT {cols} FROM {sql}{self.where(scope)}{order}{limit}'

    def where(self, scope):
        return f' WHERE {self.expr(scope)}' if self.chance(0.6) else ''


def ordered(statement):
    return re.search(r'ORDER BY [0-9, ]+(?: LIMIT \d+ OFFSET \d+)?\Z', statement) is not None


def loose(rows, fold_text):
    """Rows with int/real told apart no more and, when asked, text without case: for statements whose result
    depends on which of several equal rows is kept, or on the order of rows that compare equal."""
    def one(kind, v):
        if kind in ('int', 'float'):
            if kind == 'float' and abs(v) < 1e18 and v == int(v):
                v = int(v)
            elif kind == 'float':
                v = float('%.10g' % v)  # sums of reals depend on the order the rows are read
            return ('num', v)
        if kind == 'str' and fold_text:
            return ('str', v.lower())
        return (kind, v)
    return [[one(*v) for v in row] for row in rows]


def same(statement, want, have):
    if have.get('internal'):
        return False
    if 'error' in want or 'error' in have:
        return ('error' in want) == ('error' in have)
    a, b = d.typed(want['rows']), d.typed(have['rows'])
    picks = re.search(r'DISTINCT|GROUP BY|UNION|INTERSECT|EXCEPT|JOIN', statement) is not None
    sums = re.search(r'sum\(|total\(|avg\(', statement) is not None
    if picks or sums or ordered(statement):
        a, b = loose(a, picks), loose(b, picks)
    if not ordered(statement):
        a, b = sorted(a, key=repr), sorted(b, key=repr)
    return a == b


def run_seed(seed, queries):
    g = Gen(seed)
    setup = g.schema()
    sql = setup + [g.select() for _ in range(queries)]
    expected = d.sqlite_run(sql)
    got = d.gruglet_run(sql)
    bad = []
    for s, want, have in zip(sql, expected, got, strict=True):
        if not same(s, want, have):
            bad.append((s, want, have))
    return len(sql), bad


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--seeds', type=int, default=20)
    p.add_argument('--first', type=int, default=1)
    p.add_argument('--queries', type=int, default=60)
    p.add_argument('--show', type=int, default=8, help='differences to print per seed')
    a = p.parse_args()
    total = failures = 0
    for seed in range(a.first, a.first + a.seeds):
        n, bad = run_seed(seed, a.queries)
        total += n
        failures += len(bad)
        for s, want, have in bad[:a.show]:
            print(f'FAIL [seed {seed}] {s}\n  sqlite : {str(want)[:300]}\n  gruglet: {str(have)[:300]}')
    print(f'M12.8 SQL fuzz: {total} statements, {failures} differences (SQLite {d.sqlite3.sqlite_version})')
    sys.exit(1 if failures else 0)


if __name__ == '__main__':
    main()
