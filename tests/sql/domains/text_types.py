# SPDX-License-Identifier: LGPL-3.0-only
"""Text operations and SQLite type semantics: concatenation, LIKE, affinity, implicit conversion.

CONCAT() is not part of SQLite 3.40.1 and is tested apart, in tests/sql/cases/extensions.sql.
"""
from .data import Data, q

VALUES = [None, '', ' ', '  x  ', '0', '00', '1', ' 1 ', '1.0', '1e3', '0x10', '12abc', 'abc', 'ABC', 'Abc', 'àbc', 'ÀBC',
          'straße', 'Nicolò', "D'Angelo", '日本語', '50%', 'a_b', 'axb', 'a\\b', '%', '_', '\t', 'due\nrighe', 0, 1, -1, 2.5, 100]


def script(data: Data):
    steps = ['CREATE TABLE t(id INTEGER PRIMARY KEY, s TEXT, i INTEGER, r REAL, n NUMERIC, b BLOB, v VARCHAR(10), d DATE)']
    for k, value in enumerate(VALUES):
        literal = q(value)
        steps.append(f'INSERT INTO t VALUES({k}, {literal}, {literal}, {literal}, {literal}, {literal}, {literal}, {literal})')
    steps += [
        'SELECT id, typeof(s), typeof(i), typeof(r), typeof(n), typeof(b), typeof(v), typeof(d), s, i, r, n, b, v, d FROM t ORDER BY id',
        'SELECT id, TRIM(s), UPPER(s), LOWER(s), LENGTH(s), IFNULL(s, \'vuoto\'), LTRIM(s), RTRIM(s), TRIM(s, \'x \') FROM t ORDER BY id',
        "SELECT id, s || '-' || v || '-' || i, s || NULL, '' || s, i || r, COALESCE(s, '') || ' ' || COALESCE(v, '') FROM t ORDER BY id",
        'SELECT id, i + 1, r * 2, s + 0, s * 1, v - \'1\', n / 2, i % 3, -s, s = 0, s = \'\', i = \'1\', s = 1, i = \' 1 \', d > \'0\' FROM t ORDER BY id',
        'SELECT SUM(s), SUM(i), SUM(r), SUM(n), AVG(s), TOTAL(v), MIN(s), MAX(s), MIN(i), MAX(i), COUNT(s), COUNT(DISTINCT i) FROM t',
        'SELECT a.id, b.id FROM t a JOIN t b ON a.s = b.i ORDER BY a.id, b.id',
        'SELECT a.id, b.id FROM t a JOIN t b ON a.r = b.n ORDER BY a.id, b.id',
        'SELECT id FROM t WHERE s IS NULL ORDER BY id', "SELECT id FROM t WHERE s = '' ORDER BY id",
        "SELECT id FROM t WHERE TRIM(s) = '' ORDER BY id", 'SELECT id FROM t WHERE i = 0 ORDER BY id',
        "SELECT id FROM t WHERE s = '0' ORDER BY id", 'SELECT id FROM t WHERE s < 10 ORDER BY id',
        'SELECT id FROM t WHERE i < \'10\' ORDER BY id', 'SELECT id FROM t WHERE b = 1 ORDER BY id',
        'SELECT id FROM t WHERE b = \'1\' ORDER BY id', 'SELECT s, i, r FROM t ORDER BY s, id', 'SELECT i FROM t ORDER BY i, id',
        "SELECT CAST('12abc' AS INTEGER), CAST(' 3.9 ' AS REAL), CAST(3.9 AS INTEGER), CAST(-3.9 AS INTEGER), CAST(1e20 AS INTEGER), CAST('' AS NUMERIC), CAST(NULL AS TEXT), CAST(2.0 AS TEXT), CAST(1e3 AS NUMERIC)",
        "SELECT '1' + '2', '1.5' + 1, 'a' + 1, '' + 1, 7 / 2, 7 / 2.0, 7 % 0, 1 / 0, '10' > '9', 10 > '9', 10 = '10', 1 = 1.0, 0.1 + 0.2",
        "SELECT UPPER('àèìòù straße'), LOWER('ÀÈ ABC'), LENGTH('日本語'), LENGTH('Nicolò'), SUBSTR('Nicolò', -2), INSTR('perché sì', 'sì')",
        "SELECT 'a' = 'A', 'a' = 'A' COLLATE NOCASE, 'à' = 'À' COLLATE NOCASE, 'a ' = 'a', 'a ' = 'a' COLLATE RTRIM",
    ]
    patterns = ['abc', 'a%', '%c', '%b%', 'A_C', 'à%', 'À%', '%ò', '%日%', '', '%', '_', "D'%", '  x%', '50%', 'a\\b', '1%']
    for p in patterns:
        steps.append(f'SELECT id FROM t WHERE s LIKE {q(p)} ORDER BY id')
        steps.append(f'SELECT id FROM t WHERE s NOT LIKE {q(p)} ORDER BY id')
    for p, e in [('50!%', '!'), ('a!_b', '!'), ('!%', '!'), ('!_', '!'), ('a!!%', '!'), ('a\\_b', '\\'), ('%\\%', '\\'), ('a\\\\b', '\\')]:
        steps.append(f'SELECT id FROM t WHERE s LIKE {q(p)} ESCAPE {q(e)} ORDER BY id')
        steps.append(f'SELECT id FROM t WHERE i NOT LIKE {q(p)} ESCAPE {q(e)} ORDER BY id')
    return steps
