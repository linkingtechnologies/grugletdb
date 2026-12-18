#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Run the same statements on GrugletDB and on the stdlib SQLite and compare.

Rows are compared in order when the statement has ORDER BY, as multisets otherwise.
For a failing statement only the fact that both engines reject it is compared.
"""
import json
import pathlib
import shutil
import sqlite3
import subprocess
import sys
import tempfile

HERE = pathlib.Path(__file__).resolve().parent

SQL = r"""
CREATE TABLE emp(id INTEGER PRIMARY KEY, name TEXT, dept TEXT, salary INTEGER, boss INTEGER)
INSERT INTO emp VALUES(1,'ann','dev',100,NULL),(2,'bob','dev',90,1),(3,'cal','ops',80,1),(4,'dee','ops',80,3),(5,'eve',NULL,NULL,3)
CREATE TABLE empty(x INTEGER)

-- CASE
SELECT name, CASE WHEN salary >= 90 THEN 'high' WHEN salary IS NULL THEN 'unknown' ELSE 'low' END FROM emp ORDER BY id
SELECT CASE dept WHEN 'dev' THEN 1 WHEN 'ops' THEN 2 END FROM emp ORDER BY id
SELECT CASE salary WHEN '90' THEN 'text-matches' ELSE 'no' END FROM emp ORDER BY id
SELECT CASE WHEN salary > 85 THEN CASE dept WHEN 'dev' THEN 'a' ELSE 'b' END END AS grade FROM emp ORDER BY id
SELECT name FROM emp WHERE CASE WHEN dept = 'ops' THEN 1 ELSE 0 END = 1 ORDER BY name
SELECT name FROM emp ORDER BY CASE WHEN salary IS NULL THEN 1 ELSE 0 END, salary, id
SELECT sum(CASE WHEN dept = 'dev' THEN salary ELSE 0 END), count(CASE WHEN dept = 'ops' THEN 1 END) FROM emp
SELECT dept, sum(CASE WHEN salary > 80 THEN 1 ELSE 0 END) FROM emp GROUP BY dept ORDER BY dept
SELECT CASE WHEN count(*) > 3 THEN 'many' ELSE 'few' END FROM emp
SELECT CASE WHEN 0 THEN 1 END

-- aliases without AS
SELECT name who, salary pay FROM emp ORDER BY pay, who
SELECT e.name n FROM emp e WHERE e.id < 3 ORDER BY n
SELECT salary + 1 total FROM emp ORDER BY total
SELECT count(*) n FROM emp
SELECT dept d, count(*) c FROM emp GROUP BY d ORDER BY c DESC, d
SELECT name "the name" FROM emp WHERE id = 1

-- aggregates inside expressions
SELECT count(*) + 1 FROM emp
SELECT coalesce(sum(x), 0) FROM empty
SELECT count(*) + 1, max(x) FROM empty
SELECT max(salary) - min(salary) FROM emp
SELECT 'total', count(*), sum(salary) * 2 FROM emp
SELECT round(avg(salary), 1), length(max(name)) FROM emp
SELECT count(DISTINCT dept), count(DISTINCT salary), count(dept) FROM emp
SELECT sum(DISTINCT salary), avg(DISTINCT salary) FROM emp
SELECT dept, count(DISTINCT salary) FROM emp GROUP BY dept ORDER BY dept
SELECT dept, count(*) * 10 FROM emp GROUP BY dept HAVING count(DISTINCT salary) > 1 ORDER BY dept
SELECT name FROM emp WHERE salary > (SELECT sum(salary) / count(*) FROM emp) ORDER BY name
SELECT count(*) + 1 FROM emp e WHERE e.dept = 'dev'

-- UNION
SELECT dept FROM emp UNION SELECT dept FROM emp
SELECT dept FROM emp UNION ALL SELECT dept FROM emp
SELECT name FROM emp WHERE dept = 'dev' UNION SELECT name FROM emp WHERE salary = 80 ORDER BY name
SELECT id, name FROM emp WHERE id < 3 UNION ALL SELECT id, name FROM emp WHERE id < 2 ORDER BY 1 DESC, 2
SELECT 1 UNION SELECT 2 UNION SELECT 1 ORDER BY 1
SELECT 1 UNION ALL SELECT 1 UNION SELECT 1.0
SELECT id AS k FROM emp UNION SELECT salary FROM emp ORDER BY k LIMIT 3 OFFSET 2
SELECT name FROM emp WHERE id IN (SELECT boss FROM emp WHERE dept = 'dev' UNION SELECT 3) ORDER BY name

-- WITH
WITH rich AS (SELECT * FROM emp WHERE salary >= 90) SELECT name FROM rich ORDER BY name
WITH t(who, pay) AS (SELECT name, salary FROM emp) SELECT who, pay FROM t WHERE pay = 80 ORDER BY who
WITH d AS (SELECT dept, count(*) n FROM emp GROUP BY dept) SELECT * FROM d ORDER BY n, dept
WITH a AS (SELECT id, boss FROM emp), b AS (SELECT * FROM a WHERE boss = 1) SELECT count(*) FROM b
WITH bosses AS (SELECT id, name FROM emp) SELECT e.name, b.name FROM emp e JOIN bosses b ON e.boss = b.id ORDER BY e.id
WITH emp AS (SELECT 1 AS id) SELECT * FROM emp
WITH u AS (SELECT 1 x UNION SELECT 2) SELECT sum(x) FROM u
WITH m AS (SELECT max(salary) top FROM emp) SELECT name FROM emp WHERE salary = (SELECT top FROM m)
WITH c AS (SELECT salary FROM emp) SELECT count(*) FROM c WHERE salary = '80'
SELECT count(*) FROM emp

-- INSERT ... SELECT
CREATE TABLE copy(id INTEGER PRIMARY KEY, name TEXT, pay INTEGER)
INSERT INTO copy SELECT id, name, salary FROM emp
INSERT INTO copy(name, pay) SELECT name, pay FROM copy WHERE pay > 85
INSERT INTO copy(name) SELECT dept FROM emp UNION SELECT name FROM emp
INSERT INTO copy(name) WITH w AS (SELECT 'zed' n) SELECT n FROM w
INSERT INTO copy(name, pay) SELECT name FROM emp
INSERT INTO copy SELECT id, name, salary FROM emp
INSERT INTO copy SELECT id, 'again', salary FROM emp WHERE 1 = 1 ON CONFLICT DO NOTHING
SELECT count(*), count(pay), sum(pay) FROM copy
SELECT name, pay FROM copy WHERE pay IS NOT NULL ORDER BY name, pay

-- text and composite primary keys, table level UNIQUE
CREATE TABLE country(code TEXT PRIMARY KEY, name VARCHAR(40) UNIQUE)
INSERT INTO country VALUES('it','Italy'),('fr','France')
INSERT INTO country VALUES('it','Italia')
INSERT INTO country VALUES('de','France')
SELECT * FROM country WHERE code = 'it'
CREATE TABLE pair(a INTEGER, b TEXT, c INTEGER, UNIQUE(a,b))
INSERT INTO pair VALUES(1,'x',1),(1,'y',2),(2,'x',3),(NULL,'x',4),(NULL,'x',5)
INSERT INTO pair VALUES(1,'x',9)
UPDATE pair SET b = 'x' WHERE c = 2
CREATE TABLE link(src INTEGER, dst INTEGER, w REAL, PRIMARY KEY(src, dst))
INSERT INTO link VALUES(1,2,0.5),(2,1,1.5)
INSERT INTO link VALUES(1,2,9)
INSERT INTO link VALUES(1,2,2.5) ON CONFLICT(src, dst) DO UPDATE SET w = w + excluded.w
SELECT * FROM link ORDER BY src, dst
CREATE TABLE named(a INTEGER, b INTEGER, CONSTRAINT k PRIMARY KEY(a), CONSTRAINT u UNIQUE(b))
INSERT INTO named VALUES(1,1),(2,2)
INSERT INTO named VALUES(1,3)
CREATE TABLE bad(a INTEGER PRIMARY KEY, b TEXT PRIMARY KEY)
CREATE TABLE bad(a INTEGER, UNIQUE(nope))
CREATE TABLE bad(a TEXT PRIMARY KEY, b INTEGER, PRIMARY KEY(b))

-- OR REPLACE
INSERT OR REPLACE INTO country VALUES('it','Italia')
REPLACE INTO country VALUES('xx','Italia')
SELECT * FROM country ORDER BY code
INSERT OR REPLACE INTO pair VALUES(1,'x',100),(1,'x',101)
SELECT * FROM pair ORDER BY c
INSERT OR REPLACE INTO emp VALUES(1,'ann2','dev',101,NULL)
SELECT * FROM emp ORDER BY id
INSERT OR REPLACE INTO link VALUES(1,2,7.0)
SELECT * FROM link ORDER BY src, dst

-- REPLACE with foreign keys
PRAGMA_FOREIGN_KEYS
CREATE TABLE parent(id INTEGER PRIMARY KEY, tag TEXT UNIQUE)
CREATE TABLE child(id INTEGER PRIMARY KEY, p INTEGER REFERENCES parent(id) ON DELETE CASCADE)
INSERT INTO parent VALUES(1,'a'),(2,'b')
INSERT INTO child VALUES(10,1),(20,2)
INSERT OR REPLACE INTO parent VALUES(3,'a')
SELECT * FROM child ORDER BY id
SELECT * FROM parent ORDER BY id

-- rejected by both
SELECT CASE END
SELECT name FROM emp UNION SELECT id, name FROM emp
SELECT dept FROM emp UNION SELECT name FROM emp ORDER BY salary
WITH a AS (SELECT 1), a AS (SELECT 2) SELECT * FROM a
WITH t(x, y) AS (SELECT 1) SELECT * FROM t
SELECT * FROM nowhere
SELECT count(count(*)) FROM emp
SELECT name FROM emp WHERE count(*) > 1
SELECT name a b FROM emp
"""


def statements():
    for line in SQL.strip().splitlines():
        line = line.strip()
        if line and not line.startswith('--'):
            yield line


def typed(rows):
    return [[(type(v).__name__, v) for v in row] for row in rows]


def main():
    sql = [s for s in statements()]
    php = [shutil.which('php') or 'php', '-n', str(HERE / 'subset_runner.php')]
    lite = sqlite3.connect(':memory:', isolation_level=None)
    expected = []
    for s in sql:
        if s == 'PRAGMA_FOREIGN_KEYS':
            lite.execute('PRAGMA foreign_keys = ON')
            continue
        try:
            expected.append({'rows': [list(r) for r in lite.execute(s).fetchall()]})
        except sqlite3.Error as error:
            expected.append({'error': str(error)})
    sql = [s for s in sql if s != 'PRAGMA_FOREIGN_KEYS']
    failures = 0
    with tempfile.TemporaryDirectory() as directory:
        for label, extra in (('memory', []), ('local', [directory + '/db'])):
            run = subprocess.run(php + extra, input=json.dumps(sql), capture_output=True, text=True, timeout=120)
            if run.returncode:
                sys.exit(run.stdout + run.stderr)
            for s, want, got in zip(sql, expected, json.loads(run.stdout), strict=True):
                if 'error' in want or 'error' in got:
                    same = ('error' in want) == ('error' in got)
                else:
                    a, b = typed(want['rows']), typed(got['rows'])
                    if 'ORDER BY' not in s.upper():
                        a, b = sorted(a, key=repr), sorted(b, key=repr)
                    same = a == b
                if not same:
                    failures += 1
                    print(f'FAIL [{label}] {s}\n  sqlite : {want}\n  gruglet: {got}')
    print(f'M12.7 SQL differential: {len(sql)} statements, {failures} differences '
          f'(SQLite {sqlite3.sqlite_version})')
    sys.exit(1 if failures else 0)


if __name__ == '__main__':
    main()
