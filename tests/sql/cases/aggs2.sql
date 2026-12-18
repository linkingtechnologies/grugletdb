-- aggregates: group_concat, DISTINCT, NULLs, empty input, bare columns, HAVING
CREATE TABLE t(id INTEGER PRIMARY KEY, g TEXT, v INTEGER, s TEXT, r REAL)
INSERT INTO t VALUES(1,'a',1,'x',1.5),(2,'a',2,'y',2.5),(3,'b',3,NULL,NULL),(4,'b',NULL,'z',4.5),(5,'c',5,'w',NULL),(6,NULL,6,'q',6.5),(7,NULL,7,'q',7.5)
SELECT group_concat(s) FROM t
SELECT group_concat(s, '|') FROM t
SELECT group_concat(s, NULL) FROM t
SELECT group_concat(s, '') FROM t
SELECT group_concat(v) FROM t
SELECT group_concat(r) FROM t
SELECT group_concat(DISTINCT s) FROM t
SELECT group_concat(DISTINCT s, '-') FROM t
SELECT group_concat(g, ';') FROM t WHERE 0
SELECT group_concat(g) FROM t WHERE id = 1
SELECT g, group_concat(s) FROM t GROUP BY g ORDER BY g
SELECT g, group_concat(v, '+') FROM t GROUP BY g ORDER BY g
SELECT g, group_concat(s, id) FROM t GROUP BY g ORDER BY g
SELECT group_concat(x'0102'), typeof(group_concat(1)), typeof(group_concat(s))
SELECT g, count(*), count(s), count(DISTINCT s), count(v), sum(v), total(v), avg(v), min(v), max(v) FROM t GROUP BY g ORDER BY g
SELECT count(*), count(1), count(NULL), count(s), count(DISTINCT g), sum(v), total(v), avg(v), min(s), max(s) FROM t
SELECT count(*), sum(v), total(v), avg(v), min(v), max(v), group_concat(v) FROM t WHERE 0
SELECT sum(r), total(r), avg(r), min(r), max(r) FROM t
SELECT sum(v) / count(v), sum(v) * 1.0 / count(v), avg(v) FROM t
SELECT typeof(sum(v)), typeof(total(v)), typeof(avg(v)), typeof(min(v)), typeof(count(*)), typeof(sum(r)), typeof(sum(v) + 0.5)
SELECT typeof(sum(v)), typeof(max(s)), typeof(group_concat(v)) FROM t WHERE 0
SELECT sum(s), total(s), avg(s) FROM t
SELECT sum('3'), sum('3.5'), sum('abc'), total('abc')
SELECT sum(9223372036854775807), sum(9223372036854775807 + 0.0)
SELECT sum(v) FROM (SELECT 9223372036854775807 AS v UNION ALL SELECT 1)
SELECT g, sum(v) FROM t GROUP BY g HAVING sum(v) > 5 ORDER BY g
SELECT g, count(*) AS n FROM t GROUP BY g HAVING n > 1 ORDER BY g
SELECT g FROM t GROUP BY g HAVING max(v) > 5 AND min(v) IS NOT NULL ORDER BY g
SELECT g, v FROM t GROUP BY g ORDER BY g
SELECT g, max(v), s FROM t GROUP BY g ORDER BY g
SELECT g, min(v), s FROM t GROUP BY g ORDER BY g
SELECT g, v, count(*) FROM t GROUP BY g ORDER BY g
SELECT max(v), s FROM t
SELECT min(v), s, id FROM t
SELECT count(*), g FROM t
SELECT v, count(*) FROM t GROUP BY v % 2 ORDER BY 1
SELECT v % 2 AS parity, count(*), sum(v) FROM t GROUP BY parity ORDER BY parity
SELECT g, v % 2, count(*) FROM t GROUP BY g, v % 2 ORDER BY 1, 2
SELECT g, count(*) FROM t GROUP BY 1 ORDER BY 1
SELECT count(*) FROM t GROUP BY g ORDER BY 1
SELECT g, count(*) c FROM t GROUP BY g ORDER BY c DESC, g
SELECT count(*) + 1, count(*) * sum(v), max(v) - min(v), abs(min(v)) FROM t
SELECT CASE WHEN count(*) > 3 THEN 'many' ELSE 'few' END, CASE g WHEN 'a' THEN 1 ELSE 0 END FROM t GROUP BY g ORDER BY g
SELECT sum(CASE WHEN g = 'a' THEN v ELSE 0 END), sum(CASE WHEN g = 'b' THEN v END) FROM t
SELECT count(DISTINCT g, s) FROM t
SELECT min(v, 3), max(v, 3) FROM t ORDER BY id
SELECT count() FROM t
SELECT sum() FROM t
SELECT sum(v, 1) FROM t
SELECT total(DISTINCT v), sum(DISTINCT v), avg(DISTINCT v) FROM t
SELECT count(DISTINCT v % 3), count(DISTINCT v / 2.0) FROM t
SELECT g, group_concat(DISTINCT s) FROM t GROUP BY g ORDER BY g
SELECT g FROM t GROUP BY g ORDER BY max(v) DESC
SELECT g, count(*) FROM t WHERE v > 1 GROUP BY g ORDER BY g
SELECT g, count(*) FROM t WHERE count(*) > 1 GROUP BY g
SELECT sum(count(*)) FROM t
SELECT a.g, count(*) FROM t a JOIN t b ON a.g = b.g GROUP BY a.g ORDER BY a.g
SELECT a.g, count(b.id), sum(b.v) FROM t a LEFT JOIN t b ON b.id = a.id + 10 GROUP BY a.g ORDER BY a.g
SELECT t.g, (SELECT group_concat(x.s) FROM t x WHERE x.g = t.g) FROM t GROUP BY t.g ORDER BY t.g
SELECT DISTINCT g FROM t ORDER BY g
SELECT DISTINCT g, s FROM t ORDER BY g, s
SELECT DISTINCT v % 2 FROM t ORDER BY 1
SELECT count(*) FROM (SELECT DISTINCT g FROM t)
