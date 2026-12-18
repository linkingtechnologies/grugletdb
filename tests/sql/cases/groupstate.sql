-- One group accumulates all its aggregates in shared slots: each kind next to the others.
CREATE TABLE t(id INTEGER PRIMARY KEY, g INTEGER, v, w INTEGER)
INSERT INTO t VALUES (1,1,'',5),(2,1,-3,1),(3,1,'',5),(4,1,-3,NULL),(5,2,'1',1),(6,2,1,2),(7,2,x'31',2),(8,3,NULL,NULL),(9,3,'abc',7),(10,4,NULL,NULL),(11,5,'1.0',3),(12,5,2.5,3)
SELECT g, count(*), count(v), count(DISTINCT v), count(w), count(DISTINCT w) FROM t GROUP BY g ORDER BY g
SELECT g, sum(v), sum(DISTINCT v), total(v), total(DISTINCT v), avg(v), avg(DISTINCT v) FROM t GROUP BY g ORDER BY g
SELECT sum(v), sum(DISTINCT v), count(DISTINCT w), avg(w), total(w) FROM t
SELECT sum(v), typeof(sum(v)) FROM t WHERE id IN (6, 7)
SELECT sum(v), count(v), group_concat(v), min(v), max(v) FROM t WHERE id < 0
-- The separator also follows an empty first value.
SELECT g, group_concat(v), group_concat(v, '; '), group_concat(DISTINCT v) FROM t GROUP BY g ORDER BY g
SELECT group_concat(v) FROM t WHERE id IN (1, 3)
SELECT g, min(v), max(v), min(DISTINCT w), max(DISTINCT w), sum(w) FROM t GROUP BY g ORDER BY g
SELECT g, max(w), v FROM t GROUP BY g ORDER BY g
SELECT g, max(CASE WHEN w = 5 THEN 'a' ELSE '' END), max(CASE WHEN w = 1 THEN 'b' ELSE '' END), max(CASE WHEN w = 3 THEN 'c' ELSE '' END) FROM t GROUP BY g ORDER BY g
-- An ordered page keeps only its own rows.
SELECT g, count(*) FROM t GROUP BY g ORDER BY 2 DESC, 1 LIMIT 2
SELECT g, count(*) FROM t GROUP BY g ORDER BY 2 DESC, 1 LIMIT 2 OFFSET 2
SELECT g, sum(w) AS s FROM t GROUP BY g HAVING count(*) > 1 ORDER BY s, g LIMIT 10 OFFSET 1
SELECT id, v FROM t ORDER BY w, id LIMIT 3 OFFSET 4
SELECT id, v FROM t x ORDER BY g DESC, id DESC LIMIT 3
SELECT DISTINCT x.g FROM t x JOIN t y ON y.g = x.g ORDER BY 1 DESC LIMIT 2 OFFSET 1
SELECT g, count(*) FROM t GROUP BY g ORDER BY 1 LIMIT 0
