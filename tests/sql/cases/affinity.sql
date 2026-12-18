-- type affinity, comparisons across storage classes, NULL semantics
CREATE TABLE a(i INTEGER, t TEXT, r REAL, n NUMERIC, b BLOB, x)
INSERT INTO a VALUES('12','12',12,'12','12','12')
INSERT INTO a VALUES('12.0','12.0','12','12.0','12.0','12.0')
INSERT INTO a VALUES('abc','abc','abc','abc','abc','abc')
INSERT INTO a VALUES(12,12,12.5,12.5,12,12)
INSERT INTO a VALUES(' 12 ',' 12 ',' 12 ',' 12 ',' 12 ',' 12 ')
INSERT INTO a VALUES('1e3','1e3','1e3','1e3','1e3','1e3')
INSERT INTO a VALUES(NULL,NULL,NULL,NULL,NULL,NULL)
INSERT INTO a VALUES(3.0,3.0,3,3.0,3.0,3.0)
INSERT INTO a VALUES(x'3132',x'3132',x'3132',x'3132',x'3132',x'3132')
INSERT INTO a VALUES('0x10','9223372036854775807','9223372036854775808','9223372036854775808','-0','')
SELECT typeof(i), typeof(t), typeof(r), typeof(n), typeof(b), typeof(x) FROM a
SELECT i, t, r, n, b, x FROM a
SELECT * FROM a WHERE i = 12
SELECT * FROM a WHERE t = 12
SELECT * FROM a WHERE t = '12'
SELECT * FROM a WHERE r = 12
SELECT * FROM a WHERE n = '12'
SELECT * FROM a WHERE b = 12
SELECT * FROM a WHERE x = 12
SELECT * FROM a WHERE x = '12'
SELECT * FROM a WHERE i < 'abc'
SELECT * FROM a WHERE i > 'abc'
SELECT * FROM a WHERE t < 5
SELECT * FROM a WHERE x < 5
SELECT * FROM a WHERE i IN ('12', 3)
SELECT * FROM a WHERE t IN (12, 3)
SELECT * FROM a WHERE x IN (12, '12')
SELECT * FROM a WHERE i BETWEEN '1' AND '20'
SELECT * FROM a WHERE t BETWEEN 1 AND 20
SELECT i + 1, t + 1, r + 1, x + 1, i || 'z', x || 'z' FROM a
SELECT i * '2', '3' * '4', '3' + '4', '3.5' + 1, 'abc' + 1, NULL + 1, '1e2' + 0, '0x10' + 0, ' 5' + 0, '5 ' + 0
SELECT 1 = '1', 1 = 1.0, '1' = '1.0', 1.0 = '1.0', 'a' = 'a', x'61' = 'a', NULL = 0, NULL <> 0
SELECT 1 < 'a', 'a' < x'61', 1 < x'00', NULL < 1, 1.5 < 2, '10' < '9', 10 < 9, '10' < 9
SELECT typeof(1 + 1), typeof(1 + 1.0), typeof('1' + 1), typeof('1.0' + 1), typeof(1 / 2), typeof(1.0 / 2), typeof(1 % 2), typeof(-'1')
SELECT CAST(i AS TEXT), CAST(t AS INTEGER), CAST(r AS TEXT), CAST(x AS REAL) FROM a
SELECT i FROM a ORDER BY i
SELECT t FROM a ORDER BY t
SELECT x FROM a ORDER BY x
SELECT x FROM a ORDER BY x DESC
SELECT x, count(*) FROM a GROUP BY x ORDER BY x
SELECT DISTINCT x FROM a ORDER BY x
SELECT DISTINCT i FROM a ORDER BY i
SELECT min(x), max(x), min(i), max(i), min(t), max(t) FROM a
SELECT sum(i), sum(t), sum(r), sum(n), sum(x), total(x), avg(i) FROM a
SELECT count(i), count(t), count(x), count(*) FROM a
CREATE INDEX ai ON a(i)
CREATE INDEX at_ ON a(t)
CREATE INDEX ax ON a(x)
SELECT rowid FROM a WHERE i = 12
SELECT rowid FROM a WHERE i = '12'
SELECT rowid FROM a WHERE t = 12
SELECT rowid FROM a WHERE t = '12'
SELECT rowid FROM a WHERE x = 12
SELECT rowid FROM a WHERE x = '12'
SELECT rowid FROM a WHERE i > 5 AND i < 100
SELECT rowid FROM a WHERE t >= '3' ORDER BY rowid
SELECT rowid FROM a WHERE i IS NULL
SELECT rowid FROM a WHERE x IS NOT NULL ORDER BY rowid
CREATE TABLE n(a, b)
INSERT INTO n VALUES(1,NULL),(NULL,2),(NULL,NULL),(3,3),(0,0),('',''),('x',NULL)
SELECT a, b, a = b, a <> b, a IS b, a IS NOT b, a < b, a AND b, a OR b, NOT a, a + b, a || b, coalesce(a, b), a IN (b), a IN (1, b), a NOT IN (1, b) FROM n
SELECT count(*), count(a), count(b), count(a + b), sum(a), sum(b), max(a), min(b) FROM n
SELECT a, b FROM n WHERE a = b
SELECT a, b FROM n WHERE a <> b
SELECT a, b FROM n WHERE NOT (a = b)
SELECT a, b FROM n WHERE a IS b
SELECT a, b FROM n WHERE a IS NOT b
SELECT a, b FROM n WHERE a IN (SELECT b FROM n)
SELECT a, b FROM n WHERE a NOT IN (SELECT b FROM n)
SELECT a, b FROM n WHERE a NOT IN (SELECT b FROM n WHERE b IS NOT NULL)
SELECT a, b FROM n WHERE EXISTS (SELECT 1 FROM n n2 WHERE n2.a = n.b)
SELECT a, b FROM n WHERE a BETWEEN 0 AND 5
SELECT a, b FROM n WHERE a NOT BETWEEN 0 AND 5
SELECT a, b, CASE WHEN a = b THEN 'eq' WHEN a <> b THEN 'ne' ELSE 'unk' END FROM n
SELECT a, b, CASE a WHEN b THEN 'eq' ELSE 'ne' END FROM n
SELECT a FROM n ORDER BY a
SELECT a FROM n ORDER BY a DESC
SELECT a, b FROM n ORDER BY b, a
SELECT DISTINCT a FROM n ORDER BY a
SELECT a, count(*) FROM n GROUP BY a ORDER BY a
SELECT a FROM n UNION SELECT b FROM n ORDER BY 1
SELECT nullif(a, b), ifnull(a, b), iif(a, 'y', 'n'), a IS NULL, a ISNULL, a NOTNULL FROM n
SELECT NULL IS NULL, NULL IS NOT NULL, NULL = NULL, NULL IS NULL IS NULL, 1 IS 1, 1 IS 2, 1 IS NOT 2, NULL IS 1
SELECT NULL AND 0, NULL AND 1, NULL OR 1, NULL OR 0, NOT NULL, 0 AND NULL, 1 OR NULL
SELECT length(NULL), upper(NULL), abs(NULL), round(NULL), substr(NULL, 1), replace(NULL, 'a', 'b'), typeof(NULL || 'x')
CREATE TABLE c(id INTEGER PRIMARY KEY, a INTEGER NOT NULL, b TEXT CHECK (b <> ''), c REAL DEFAULT 1.5, d TEXT DEFAULT 'dd' NOT NULL)
INSERT INTO c(id, a) VALUES(1, 1)
INSERT INTO c(id) VALUES(2)
INSERT INTO c(id, a, b) VALUES(3, 3, '')
INSERT INTO c(id, a, b) VALUES(4, 4, NULL)
INSERT INTO c(id, a, d) VALUES(5, 5, NULL)
INSERT INTO c(id, a) VALUES(1, 9)
INSERT INTO c(id, a) VALUES('x', 9)
INSERT INTO c(id, a) VALUES(1.5, 9)
INSERT INTO c(id, a) VALUES('6', 9)
INSERT INTO c(id, a) VALUES(NULL, 9)
INSERT INTO c(id, a) VALUES(9223372036854775807, 1)
SELECT * FROM c ORDER BY id
UPDATE c SET a = NULL WHERE id = 1
UPDATE c SET id = 'z' WHERE id = 1
UPDATE c SET id = 2 WHERE id = 1
UPDATE c SET b = '' WHERE id = 1
UPDATE c SET d = NULL WHERE id = 1
DELETE FROM c WHERE id = 99
SELECT changes()
