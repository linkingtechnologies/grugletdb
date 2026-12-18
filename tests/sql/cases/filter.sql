CREATE TABLE f(id INTEGER PRIMARY KEY, g TEXT, v INTEGER, s TEXT COLLATE NOCASE, w REAL)
INSERT INTO f VALUES (1,'a',1,'x',1.5),(2,'a',2,'Y',2.5),(3,'b',3,'z',NULL),(4,'b',NULL,'X',4.5),(5,'c',5,NULL,5.5),(6,'a',6,'y',6.5),(7,'b',7,'W',7.5)
SELECT count(*) FILTER (WHERE v > 2), count(*), count(v) FILTER (WHERE g = 'a'), count(DISTINCT s) FILTER (WHERE v < 6) FROM f
SELECT g, count(*) FILTER (WHERE v IS NOT NULL), sum(v) FILTER (WHERE v > 1), total(w) FILTER (WHERE id > 2), avg(v) FILTER (WHERE v > 100) FROM f GROUP BY g ORDER BY g
SELECT min(v) FILTER (WHERE v > 2), max(v) FILTER (WHERE v < 6), min(s) FILTER (WHERE id > 1), max(s) FILTER (WHERE id < 7) FROM f
SELECT group_concat(s, '-') FILTER (WHERE id % 2 = 0), group_concat(DISTINCT g) FILTER (WHERE id > 1) FROM f
SELECT g, sum(v) FILTER (WHERE s = 'x') AS sx, sum(v) FILTER (WHERE s = 'y') AS sy FROM f GROUP BY g HAVING sum(v) FILTER (WHERE v > 1) > 3 ORDER BY g
SELECT g, v, count(*) FILTER (WHERE v > 2) FROM f GROUP BY g ORDER BY g
SELECT sum(v) FILTER (WHERE id > 100), count(*) FILTER (WHERE 0), max(v) FILTER (WHERE 0) FROM f
SELECT count(*) FILTER (WHERE v > (SELECT avg(v) FROM f)) FROM f
SELECT id, (SELECT count(*) FILTER (WHERE x.v < f.v) FROM f x) FROM f ORDER BY id
SELECT count(*) FILTER WHERE v > 1 FROM f
SELECT abs(v) FILTER (WHERE v > 1) FROM f
SELECT max(v, 2) FILTER (WHERE v > 1) FROM f
SELECT count(*) FILTER (WHERE v > 1) + sum(v) FILTER (WHERE v > 1) FROM f
