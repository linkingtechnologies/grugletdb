CREATE TABLE r(a INTEGER, b INTEGER, c TEXT COLLATE NOCASE, d)
INSERT INTO r VALUES (1,1,'x',1),(1,2,'Y',2),(2,1,'z',NULL),(2,2,NULL,4),(NULL,1,'x',5),(3,NULL,'y',6),(NULL,NULL,NULL,NULL)
SELECT a, b, (a, b) = (1, 2), (a, b) <> (1, 2), (a, b) IS (1, 2), (a, b) IS NOT (1, 2) FROM r ORDER BY rowid
SELECT a, b, (a, b) < (2, 1), (a, b) <= (2, 1), (a, b) > (2, 1), (a, b) >= (2, 1) FROM r ORDER BY rowid
SELECT a, b, (a, b) < (2, NULL), (a, b) > (NULL, 1), (a, b) <= (1, NULL), (a, b) >= (NULL, NULL) FROM r ORDER BY rowid
SELECT a, b, (a, b) = (NULL, 1), (a, b) = (1, NULL), (a, b) <> (NULL, 1), (a, b) <> (2, NULL), (a, b) IS (NULL, 1), (a, b) IS (NULL, NULL) FROM r ORDER BY rowid
SELECT a, b, c, (a, c) = (1, 'X'), (c, a) = ('X', 1), (a, c) < (1, 'y'), (a, c) > (1, 'y') FROM r ORDER BY rowid
SELECT a, b, (a, b, d) < (1, 2, 3), (a, b, d) > (1, 2, 3), (a, b, d) = (1, 2, d) FROM r ORDER BY rowid
SELECT * FROM r WHERE (a, b) > (1, 1) ORDER BY rowid
SELECT * FROM r WHERE (a, b) >= (2, 1) AND (a, b) < (3, 1) ORDER BY a, b
SELECT * FROM r WHERE (a, b) IN (SELECT 1, 2) ORDER BY rowid
SELECT * FROM r WHERE (a, b) IN (SELECT a, b FROM r WHERE d > 1) ORDER BY rowid
SELECT * FROM r WHERE (a, b) NOT IN (SELECT a, b FROM r WHERE d > 1) ORDER BY rowid
SELECT * FROM r WHERE (a, b) IN (VALUES (1, 1), (2, 2), (NULL, 1)) ORDER BY rowid
SELECT * FROM r WHERE (a, b) NOT IN (VALUES (1, 1), (2, 2)) ORDER BY rowid
SELECT * FROM r WHERE (a, b) NOT IN (VALUES (1, 1), (2, NULL)) ORDER BY rowid
SELECT a, b, (a, b) IN (VALUES (1, 1), (2, NULL)), (a, b) NOT IN (VALUES (1, 1), (2, NULL)), (a, b) IN (SELECT 1, 2 WHERE 0), (a, b) NOT IN (SELECT 1, 2 WHERE 0) FROM r ORDER BY rowid
SELECT * FROM r x WHERE (x.a, x.b) IN (SELECT y.a, y.b + 1 FROM r y WHERE y.c <> x.c) ORDER BY rowid
SELECT (1, 2) = (1, 2), (1, 2) < (1, 3), (1, 2, 3) = (1, 2, 3), ('a', 1) < ('a', 2), (1, 2) IS (1, 2)
SELECT (1, 2) = (1, 2, 3)
SELECT (1, 2) = 1
SELECT 1 = (1, 2)
SELECT (1, 2)
SELECT * FROM r WHERE (a, b) IN ((1, 1), (2, 2))
SELECT * FROM r WHERE (a, b) IN (SELECT 1)
SELECT * FROM r WHERE (a, b) IN (SELECT 1, 2, 3)
SELECT * FROM r WHERE a IN (SELECT 1, 2)
SELECT (a, b) FROM r
SELECT a FROM r WHERE (a, b) BETWEEN (1, 1) AND (2, 2)
SELECT a, b, (a, b) IN ((1, 1), (2, NULL)), (a, b) NOT IN ((1, 1), (2, NULL)), (a, b) IN ((1, 1)), (a, b) NOT IN ((9, 9), (8, 8)) FROM r ORDER BY rowid
SELECT a, b, (a, b) BETWEEN (1, 2) AND (2, 1), (a, b) NOT BETWEEN (1, 2) AND (2, 1), (a, b) BETWEEN (NULL, 1) AND (3, 3) FROM r ORDER BY rowid
SELECT * FROM r WHERE (a, b) IN ((1, 1), (2))
SELECT * FROM r WHERE (a, b) IN (1, 2)
SELECT * FROM r WHERE (a, b) IN ()
SELECT * FROM r WHERE (a, b) NOT IN ()
