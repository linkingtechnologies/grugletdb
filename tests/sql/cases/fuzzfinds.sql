-- Differences the random test (fuzz.py) found, kept as fixed cases
-- sign() and the math functions take text only when all of it is a number
SELECT sign('1e2'), sign('0x10'), sign('1.5'), sign(x'31'), sign('abc'), sign(NULL), sign('1e2x'), sign(' 3'), sign('3 ')
SELECT ceil('2.5'), floor('-2.5x'), sqrt('16'), sqrt(x'3136'), abs('-3'), abs('-3x')
-- round() reads the digit count as a 32-bit integer
@reference-only SELECT round(2.5, 2147483648), round(2.567, 4294967297)
SELECT round(2.5, -1), round(2.567, 2)
-- replace(): NULL checks in the order of the C code; an empty pattern returns the first argument as it is
@reference-only SELECT replace(0, '', NULL), typeof(replace(0, '', NULL))
SELECT replace('abc', 'b', NULL), replace(NULL, '', 'x'), replace('abc', NULL, 'x'), replace('abc', '', 'x')
-- min() of several arguments takes the later one on a tie, max() the earlier one
SELECT min(1, 1.0), min(1.0, 1), max(1, 1.0), max(1.0, 1), min('a', 'A' COLLATE NOCASE), max(2, 2.0, 2)
-- negative zero prints like zero
SELECT 0 * -0.01, CAST(0 * -0.01 AS TEXT), 'x' || (0 * -0.01), typeof(-0.0)
-- x IN (y): y counts like in x = y only when it is constant
CREATE TABLE a(n INTEGER, s TEXT, t TEXT COLLATE NOCASE)
INSERT INTO a VALUES(1, '1', 'ABC'), (2, 'x', 'abc'), (3, NULL, 'Abd')
SELECT n, n IN (s), n IN ('1'), n IN (CAST(s AS TEXT)), s IN (n), t IN ('abc'), 'ABC' IN (t), t IN (t) FROM a ORDER BY n
SELECT n, NOT (n NOT IN (CAST(s AS TEXT), 5)) FROM a ORDER BY n
-- x IN (SELECT ...) compares with the collation of the column when x has none
SELECT 'ABC' IN (SELECT t FROM a), 'ABC' IN (SELECT s FROM a), (SELECT t FROM a LIMIT 1) IN (SELECT t FROM a)
SELECT n, (SELECT 'ABD' IN (SELECT t FROM a WHERE a.n >= o.n)) FROM a o ORDER BY n
-- collation of a column survives a CTE, a subquery in FROM and CAST
CREATE TABLE c(k INTEGER PRIMARY KEY, w TEXT COLLATE NOCASE)
INSERT INTO c VALUES(1,'b'),(2,'A'),(3,'a'),(4,'B'),(5,'c')
WITH q(x) AS (SELECT w FROM c) SELECT x FROM q ORDER BY x
SELECT x FROM (SELECT w AS x FROM c) ORDER BY x
SELECT x FROM (SELECT CAST(w AS TEXT) AS x FROM c) ORDER BY x
SELECT x FROM (SELECT w || '' AS x FROM c) ORDER BY x
SELECT DISTINCT x FROM (SELECT w AS x FROM c)
-- a compound select takes the collation from the first branch that has one; a rowid alias has none
SELECT k FROM c UNION ALL SELECT w FROM c ORDER BY 1
SELECT 1 UNION ALL SELECT w FROM c ORDER BY 1
SELECT k + 0 UNION SELECT w FROM c
SELECT w FROM c EXCEPT SELECT 'z'
SELECT w FROM c EXCEPT SELECT 'z' ORDER BY 1
SELECT w FROM c INTERSECT SELECT w FROM c
SELECT w FROM c INTERSECT SELECT w FROM c ORDER BY 1
-- the column of an outer query keeps its collation inside a correlated subquery
CREATE TABLE p(id INTEGER PRIMARY KEY, v TEXT)
INSERT INTO p VALUES(1,'B'),(2,'a'),(3,'A')
SELECT id, (SELECT group_concat(w) FROM c WHERE c.w >= p.v) FROM p ORDER BY id
SELECT id, (SELECT min(c.k) FROM c WHERE c.w = p.v) FROM p ORDER BY id
SELECT id, (SELECT min(c.k) FROM c WHERE p.v = c.w) FROM p ORDER BY id
SELECT k, (SELECT count(*) FROM p WHERE p.id <= c.k) FROM c ORDER BY k
-- one min() or max() decides the row the bare columns come from, with other aggregates beside it
CREATE TABLE g(grp TEXT COLLATE NOCASE, val, other)
INSERT INTO g VALUES('a', 5, 'first'), ('A', 9, 'second'), ('b', 1, 'only'), ('a', 7, 'third')
SELECT grp, other, count(*), max(val) FROM g GROUP BY grp ORDER BY 1
SELECT grp, other, count(*), min(val) FROM g GROUP BY grp ORDER BY 1, 4
SELECT grp, other, max(val) FROM g GROUP BY grp ORDER BY 3
SELECT grp, other, max(val), min(val) FROM g GROUP BY grp ORDER BY 1
SELECT other, max(val), count(*) FROM g
SELECT other, min(val), sum(val) FROM g
-- nullif uses the collation of the first argument that is a column or COLLATE (even BINARY), like min()/max()
CREATE TABLE nq(c0 INTEGER PRIMARY KEY, c1 TEXT COLLATE NOCASE, c2 TEXT, c3 NUMERIC)
INSERT INTO nq VALUES (1,'abc','ABC',1),(2,'Abc','abc',2),(3,NULL,'x',3),(4,' 7','7',7)
SELECT c0, nullif(c1, 'ABC'), nullif(c2, 'ABC'), nullif(c2, c1), nullif(c1, c2), nullif('ABC', c1), nullif(c1 COLLATE BINARY, c2) FROM nq ORDER BY c0
SELECT c0, nullif(c2 COLLATE NOCASE, c1 COLLATE BINARY), nullif(c1, c2 COLLATE RTRIM) FROM nq ORDER BY c0
-- COLLATE does not change the affinity of the comparison, and an index on the other side must not hide it
CREATE TABLE nr(c0 INTEGER PRIMARY KEY, c2 TEXT COLLATE NOCASE)
INSERT INTO nr VALUES (7,' 7'),(8,'8'),(9,'x'),(10,'1e1')
SELECT c0, (SELECT count(*) FROM nr s WHERE s.c2 = nr.c0 COLLATE NOCASE), (SELECT count(*) FROM nr s WHERE s.c2 = nr.c0), (SELECT count(*) FROM nr s WHERE s.c2 = nr.c0 COLLATE BINARY) FROM nr ORDER BY c0
CREATE INDEX nr_c2 ON nr(c2)
SELECT c0, (SELECT count(*) FROM nr s WHERE s.c2 = nr.c0 COLLATE NOCASE), (SELECT count(*) FROM nr s WHERE s.c2 = nr.c0 + 0), (SELECT count(*) FROM nr s WHERE s.c2 = CAST(nr.c0 AS INTEGER)) FROM nr ORDER BY c0
SELECT count(*) FROM nr WHERE c2 = 7 COLLATE NOCASE
SELECT count(*) FROM nr WHERE c2 = '7' COLLATE NOCASE
-- a COLLATE inside the items of an IN list decides the collation of the comparison
CREATE TABLE ns(a TEXT, b TEXT COLLATE NOCASE)
INSERT INTO ns VALUES ('abc','ABC'),('x','y'),('Q','q')
SELECT a, b, a IN (b), a IN ('ABC' COLLATE NOCASE), a IN ('x', 'ABC' COLLATE NOCASE), b IN (a), b IN ('abc', 'q') FROM ns ORDER BY a
