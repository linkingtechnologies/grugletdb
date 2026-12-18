-- correlated and uncorrelated subqueries in every clause, derived tables, NULL semantics
CREATE TABLE o(id INTEGER PRIMARY KEY, cust INTEGER, amt REAL, st TEXT)
CREATE TABLE c(id INTEGER PRIMARY KEY, name TEXT, vip INTEGER)
INSERT INTO c VALUES(1,'ann',1),(2,'bob',0),(3,'cid',1),(4,'dee',NULL)
INSERT INTO o VALUES(1,1,10.5,'paid'),(2,1,20,'open'),(3,2,5,'paid'),(4,3,NULL,'open'),(5,NULL,7,'paid'),(6,9,1,'paid')
SELECT name, (SELECT count(*) FROM o WHERE o.cust = c.id) AS n FROM c ORDER BY id
SELECT name, (SELECT sum(amt) FROM o WHERE o.cust = c.id) AS s FROM c ORDER BY id
SELECT name, (SELECT max(amt) FROM o WHERE o.cust = c.id AND o.st = 'paid') FROM c ORDER BY id
SELECT name FROM c WHERE (SELECT count(*) FROM o WHERE o.cust = c.id) > 1 ORDER BY id
SELECT name FROM c WHERE EXISTS (SELECT 1 FROM o WHERE o.cust = c.id AND o.amt > 6) ORDER BY id
SELECT name FROM c WHERE NOT EXISTS (SELECT 1 FROM o WHERE o.cust = c.id) ORDER BY id
SELECT name FROM c WHERE id IN (SELECT cust FROM o WHERE st = 'open') ORDER BY id
SELECT name FROM c WHERE id NOT IN (SELECT cust FROM o) ORDER BY id
SELECT name FROM c WHERE id NOT IN (SELECT cust FROM o WHERE cust IS NOT NULL) ORDER BY id
SELECT name FROM c WHERE id IN (SELECT cust FROM o WHERE o.cust = c.id AND o.amt >= 10) ORDER BY id
SELECT id FROM o WHERE amt > (SELECT avg(amt) FROM o) ORDER BY id
SELECT id FROM o o1 WHERE amt = (SELECT max(amt) FROM o o2 WHERE o2.cust = o1.cust) ORDER BY id
SELECT id, (SELECT name FROM c WHERE c.id = o.cust) FROM o ORDER BY id
SELECT id, EXISTS (SELECT 1 FROM c WHERE c.id = o.cust) FROM o ORDER BY id
SELECT id, NOT EXISTS (SELECT 1 FROM c WHERE c.id = o.cust AND c.vip = 1) FROM o ORDER BY id
SELECT id, cust IN (SELECT id FROM c WHERE vip = 1) FROM o ORDER BY id
SELECT id, cust NOT IN (SELECT id FROM c WHERE vip = 1) FROM o ORDER BY id
SELECT (SELECT 1), (SELECT NULL), (SELECT 'x' WHERE 0), (SELECT count(*) FROM o WHERE 0)
SELECT (SELECT id FROM o ORDER BY id DESC LIMIT 1), (SELECT id FROM o ORDER BY id LIMIT 1 OFFSET 2)
SELECT (SELECT id FROM o WHERE id > 100), (SELECT max(id) FROM o WHERE id > 100)
SELECT (SELECT id, cust FROM o)
SELECT 1 IN (SELECT id, cust FROM o)
SELECT cust, count(*) FROM o GROUP BY cust HAVING count(*) > (SELECT count(*) FROM o WHERE st = 'open') ORDER BY cust
SELECT cust, (SELECT name FROM c WHERE c.id = o.cust), sum(amt) FROM o GROUP BY cust ORDER BY cust
SELECT st, (SELECT count(*) FROM c WHERE c.vip = 1) FROM o GROUP BY st ORDER BY st
SELECT id FROM o ORDER BY (SELECT name FROM c WHERE c.id = o.cust), id
SELECT id FROM o ORDER BY (SELECT count(*) FROM o o2 WHERE o2.cust = o.cust) DESC, id
SELECT c.name, x.n FROM c JOIN (SELECT cust, count(*) AS n FROM o GROUP BY cust) x ON x.cust = c.id ORDER BY c.id
SELECT c.name, x.n FROM c LEFT JOIN (SELECT cust, count(*) AS n FROM o GROUP BY cust) AS x ON x.cust = c.id ORDER BY c.id
SELECT * FROM (SELECT id, amt FROM o WHERE amt IS NOT NULL) ORDER BY id
SELECT * FROM (SELECT id, amt FROM o) AS t WHERE t.amt > 6 ORDER BY t.id
SELECT t.id FROM (SELECT * FROM o) t ORDER BY t.id LIMIT 2
SELECT count(*) FROM (SELECT DISTINCT cust FROM o)
SELECT sum(n) FROM (SELECT count(*) AS n FROM o GROUP BY cust)
SELECT * FROM (SELECT * FROM (SELECT id FROM o WHERE id < 4)) ORDER BY id
SELECT a.id, b.id FROM (SELECT id FROM o WHERE id < 3) a, (SELECT id FROM c WHERE id < 3) b ORDER BY 1, 2
SELECT a.id, b.id FROM o a, c b WHERE a.cust = b.id ORDER BY 1, 2
SELECT x.v FROM (SELECT 1 AS v UNION ALL SELECT 2 UNION ALL SELECT 3) x ORDER BY x.v DESC
SELECT * FROM (VALUES (1, 'a'), (2, 'b')) ORDER BY 1 DESC
VALUES (1, 'a'), (2, 'b'), (NULL, NULL)
VALUES (1), (2) UNION ALL VALUES (3)
SELECT * FROM (SELECT 1 AS a, 2 AS b) WHERE a < b
SELECT id FROM o WHERE cust = (SELECT id FROM c WHERE name = 'ann')
SELECT id FROM o WHERE cust = (SELECT id FROM c WHERE name = 'nobody')
SELECT id FROM o WHERE cust IN (SELECT id FROM c WHERE name IN (SELECT 'ann' UNION SELECT 'cid')) ORDER BY id
SELECT name FROM c WHERE id IN (SELECT cust FROM o WHERE amt > (SELECT avg(amt) FROM o WHERE o.cust = o.cust)) ORDER BY id
SELECT name FROM c WHERE EXISTS (SELECT 1 FROM o WHERE o.cust = c.id AND EXISTS (SELECT 1 FROM o o2 WHERE o2.cust = o.cust AND o2.id <> o.id)) ORDER BY id
SELECT name, (SELECT (SELECT count(*) FROM o WHERE o.cust = c.id) + 1) FROM c ORDER BY id
SELECT name FROM c WHERE (SELECT count(*) FROM o WHERE o.cust = c.id) = (SELECT count(*) FROM o WHERE o.cust = 2) ORDER BY id
UPDATE c SET vip = (SELECT count(*) FROM o WHERE o.cust = c.id)
SELECT id, vip FROM c ORDER BY id
UPDATE o SET amt = (SELECT vip FROM c WHERE c.id = o.cust) WHERE cust IS NOT NULL
SELECT id, amt FROM o ORDER BY id
UPDATE o SET st = 'x' WHERE cust IN (SELECT id FROM c WHERE vip > 1)
SELECT id, st FROM o ORDER BY id
UPDATE o SET st = 'y' WHERE EXISTS (SELECT 1 FROM c WHERE c.id = o.cust AND c.vip = 0)
SELECT id, st FROM o ORDER BY id
DELETE FROM o WHERE cust NOT IN (SELECT id FROM c)
SELECT id FROM o ORDER BY id
DELETE FROM o WHERE amt > (SELECT avg(amt) FROM o)
SELECT id FROM o ORDER BY id
DELETE FROM c WHERE NOT EXISTS (SELECT 1 FROM o WHERE o.cust = c.id)
SELECT id FROM c ORDER BY id
INSERT INTO o SELECT id + 100, cust, amt, st FROM o
SELECT count(*) FROM o
INSERT INTO c(id, name) SELECT id + 10, name || '2' FROM c WHERE id < 3
SELECT id, name, vip FROM c ORDER BY id
INSERT INTO c(id, name, vip) VALUES(50, (SELECT max(name) FROM c), (SELECT count(*) FROM o))
SELECT id, name, vip FROM c WHERE id = 50
INSERT INTO c(id, name) VALUES(60, (SELECT name FROM c WHERE id = c.id))
UPDATE c SET name = (SELECT x.name FROM c x WHERE x.id = 1) WHERE id = 60
SELECT name FROM c WHERE id = 60
