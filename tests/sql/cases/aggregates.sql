-- COUNT(DISTINCT), GROUP_CONCAT, aggregate corner cases
CREATE TABLE g(id INTEGER PRIMARY KEY, grp TEXT, v INTEGER, s TEXT, r REAL)
INSERT INTO g VALUES(1,'a',1,'x',0.5),(2,'a',1,'y',1.5),(3,'a',2,NULL,NULL),(4,'b',3,'x',2.5),(5,'b',NULL,'z',2.5),(6,NULL,4,'w',NULL)
SELECT count(DISTINCT v), count(DISTINCT s), count(DISTINCT grp), count(*), count(v), count(DISTINCT r) FROM g
SELECT grp, count(DISTINCT v), count(DISTINCT s) FROM g GROUP BY grp ORDER BY grp
SELECT count(DISTINCT v) FROM g WHERE id > 100
SELECT count(DISTINCT v + 1), count(DISTINCT upper(s)), count(DISTINCT v * 0) FROM g
SELECT count(DISTINCT 1), count(DISTINCT NULL)
SELECT group_concat(s) FROM g
SELECT group_concat(s, '|') FROM g
SELECT group_concat(DISTINCT s) FROM g
SELECT group_concat(v) FROM g
SELECT group_concat(r) FROM g
SELECT grp, group_concat(s, '-') FROM g GROUP BY grp ORDER BY grp
SELECT grp, group_concat(DISTINCT v) FROM g GROUP BY grp ORDER BY grp
SELECT group_concat(s) FROM g WHERE id > 100
SELECT typeof(group_concat(s)) FROM g WHERE id > 100
SELECT group_concat(s, NULL) FROM g
SELECT group_concat(s, '') FROM g
SELECT group_concat(s, 1) FROM g
SELECT group_concat(DISTINCT s, '+') FROM g
SELECT total(v), sum(v), avg(v), min(v), max(v) FROM g
SELECT total(v), sum(v), avg(v) FROM g WHERE id > 100
SELECT sum(r), total(r), avg(r) FROM g
SELECT min(s), max(s), min(r), max(r), min(grp) FROM g
SELECT sum(DISTINCT v), avg(DISTINCT v), total(DISTINCT v) FROM g
SELECT grp, sum(v), total(v) FROM g GROUP BY grp ORDER BY grp
SELECT count(*) FROM g GROUP BY grp ORDER BY 1
SELECT grp, count(*) c FROM g GROUP BY grp HAVING c > 1 ORDER BY grp
SELECT count(DISTINCT v, s) FROM g
SELECT group_concat(s, ',', ';') FROM g
SELECT group_concat() FROM g
SELECT sum(v) FROM (SELECT 9223372036854775807 AS v UNION ALL SELECT 1)
SELECT total(v) FROM (SELECT 9223372036854775807 AS v UNION ALL SELECT 1)
SELECT sum(v) FROM (SELECT 'abc' AS v)
SELECT sum(v), typeof(sum(v)) FROM (SELECT '3' AS v UNION ALL SELECT 4)
SELECT avg(v), typeof(avg(v)) FROM (SELECT 4 AS v UNION ALL SELECT 4)
