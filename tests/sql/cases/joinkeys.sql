-- Equality joins without a usable index are hashed: the keys must match exactly when the comparison does.
CREATE TABLE a(id INTEGER PRIMARY KEY, n INTEGER, t TEXT, r REAL, u, c TEXT COLLATE NOCASE, p TEXT COLLATE RTRIM)
CREATE TABLE b(id INTEGER PRIMARY KEY, n INTEGER, t TEXT, r REAL, u, c TEXT COLLATE NOCASE, p TEXT COLLATE RTRIM)
INSERT INTO a VALUES (1,1,'1',1.0,1,'Rossi','x'),(2,2,'02',2.5,'2','ROSSI','x '),(3,NULL,NULL,NULL,NULL,NULL,NULL),(4,0,'',-0.0,x'31','rossi ','X'),(5,9007199254740993,'9007199254740993',9007199254740992.0,'a',upper('e'),'y  ')
INSERT INTO b VALUES (1,1,'1.0',1.0,'1','rossi','x'),(2,2,'2',2.0,2,'Bianchi','y'),(3,NULL,NULL,NULL,NULL,NULL,NULL),(4,0,'0',0.0,1.0,'ROSSI ','x  '),(5,9007199254740992,'9.00719925474099e+15',9007199254740993,x'61','E','Y')
SELECT a.id, b.id FROM a JOIN b ON a.n = b.n ORDER BY 1, 2
SELECT a.id, b.id FROM a JOIN b ON a.n = b.t ORDER BY 1, 2
SELECT a.id, b.id FROM a JOIN b ON a.t = b.n ORDER BY 1, 2
SELECT a.id, b.id FROM a JOIN b ON a.t = b.t ORDER BY 1, 2
SELECT a.id, b.id FROM a JOIN b ON a.r = b.n ORDER BY 1, 2
SELECT a.id, b.id FROM a JOIN b ON a.n = b.r ORDER BY 1, 2
SELECT a.id, b.id FROM a JOIN b ON a.u = b.u ORDER BY 1, 2
SELECT a.id, b.id FROM a JOIN b ON a.u = b.n ORDER BY 1, 2
SELECT a.id, b.id FROM a JOIN b ON a.u = b.t ORDER BY 1, 2
SELECT a.id, b.id FROM a JOIN b ON +a.n = b.t ORDER BY 1, 2
SELECT a.id, b.id FROM a JOIN b ON a.n + 0 = b.t || '' ORDER BY 1, 2
SELECT a.id, b.id FROM a JOIN b ON a.n || '' = b.n ORDER BY 1, 2
SELECT a.id, b.id FROM a JOIN b ON CAST(a.t AS INTEGER) = b.n ORDER BY 1, 2
SELECT a.id, b.id FROM a JOIN b ON a.c = b.c ORDER BY 1, 2
SELECT a.id, b.id FROM a JOIN b ON +a.c = upper(b.c) ORDER BY 1, 2
SELECT a.id, b.id FROM a JOIN b ON upper(a.c) = +b.c ORDER BY 1, 2
-- The + keeps SQLite 3.40.1 from its automatic index, which loses rows of RTRIM joins (fixed in later releases).
SELECT a.id, b.id FROM a JOIN b ON a.p = +b.p ORDER BY 1, 2
SELECT a.id, b.id FROM a JOIN b ON a.t = b.c COLLATE NOCASE ORDER BY 1, 2
SELECT a.id, b.id FROM a JOIN b ON b.n = a.n AND b.t = a.t ORDER BY 1, 2
SELECT a.id, b.id FROM a JOIN b ON a.n = b.n AND a.id <> b.id ORDER BY 1, 2
SELECT a.id, b.id FROM a LEFT JOIN b ON a.n = b.n AND b.t <> '2' ORDER BY 1, 2
SELECT a.id, b.id FROM a LEFT JOIN b ON a.t || a.n = b.t || b.n ORDER BY 1, 2
-- Matches come in the order of the joined table.
SELECT a.id, b.id FROM a JOIN b ON a.c = b.c
-- A joined table keeps only the columns the statement reads, wherever it reads them.
SELECT a.id FROM a LEFT JOIN b ON a.n = b.n ORDER BY b.c, a.id
SELECT count(*) FROM a JOIN b ON a.n = b.n WHERE b.u IS NOT NULL
SELECT b.p, count(*) FROM a LEFT JOIN b ON a.c = b.c GROUP BY b.p ORDER BY 1
SELECT count(*) FROM a LEFT JOIN b ON a.n = b.n GROUP BY a.c HAVING max(b.r) > 0 ORDER BY 1
SELECT a.id, (SELECT count(*) FROM b x WHERE x.t = b.t) FROM a JOIN b ON a.n = b.n ORDER BY 1, 2
SELECT a.id FROM a JOIN b ON a.n = b.n WHERE EXISTS (SELECT 1 FROM b x WHERE x.c = b.c AND x.id <> b.p) ORDER BY 1
SELECT a.id, b.u IN (1, '1'), CASE b.c WHEN 'bianchi' THEN b.r ELSE b.t END FROM a JOIN b ON a.n = b.n ORDER BY 1
SELECT a.id, x.id, y.id FROM a JOIN b x ON a.n = x.n JOIN b y ON y.t = x.t AND y.id = a.id ORDER BY 1, 2, 3
SELECT a.id, d.k FROM a JOIN (SELECT upper(c) AS k FROM b) AS d ON d.k = upper(a.c) ORDER BY 1, 2
