-- ANALYZE: planner statistics, stale statistics after writes, and the plans they influence
CREATE TABLE t(a INTEGER, b TEXT, c INTEGER)
CREATE INDEX t_a ON t(a)
CREATE INDEX t_bc ON t(b, c)
CREATE UNIQUE INDEX t_c ON t(c)
ANALYZE t
INSERT INTO t VALUES(1,'x',10),(1,'y',11),(2,'x',12),(2,'x',13),(3,'z',14),(3,'z',15),(3,'z',16),(NULL,NULL,17),(NULL,'x',18),(4,'y',19)
ANALYZE t
SELECT a, count(*) FROM t GROUP BY a ORDER BY a
SELECT * FROM t WHERE a = 3 ORDER BY c
SELECT * FROM t WHERE b = 'x' AND c > 11 ORDER BY c
SELECT * FROM t WHERE b = 'z' ORDER BY c
INSERT INTO t VALUES(5,'x',20),(5,'x',21)
SELECT * FROM t WHERE a = 5 ORDER BY c
ANALYZE t
SELECT * FROM t WHERE b = 'x' ORDER BY c
DELETE FROM t WHERE a = 1
SELECT * FROM t WHERE a = 2 ORDER BY c
ANALYZE t
CREATE TABLE u(k TEXT)
ANALYZE u
INSERT INTO u VALUES('a'),('a'),('b')
CREATE INDEX u_k ON u(k)
ANALYZE u
SELECT * FROM u WHERE k = 'a'
ANALYZE nosuch
ANALYZE t u
