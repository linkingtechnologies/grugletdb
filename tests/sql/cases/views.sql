CREATE TABLE t(id INTEGER PRIMARY KEY, g TEXT, v INTEGER, s TEXT COLLATE NOCASE)
INSERT INTO t VALUES (1,'a',10,'x'),(2,'a',20,'Y'),(3,'b',30,'z'),(4,'b',NULL,'X'),(5,'c',50,NULL)
CREATE VIEW vt AS SELECT id, g, v * 2 AS v2, s FROM t WHERE v IS NOT NULL
SELECT * FROM vt ORDER BY id
SELECT id, v2 FROM vt WHERE g = 'a' ORDER BY v2 DESC
SELECT g, sum(v2), count(*) FROM vt GROUP BY g ORDER BY g
SELECT * FROM vt x JOIN t ON t.id = x.id WHERE x.v2 > 20 ORDER BY x.id
SELECT t.id, (SELECT max(v2) FROM vt WHERE vt.g = t.g) FROM t ORDER BY t.id
SELECT id FROM t WHERE id IN (SELECT id FROM vt WHERE v2 > 40) ORDER BY id
SELECT id FROM t WHERE EXISTS (SELECT 1 FROM vt WHERE vt.id = t.id AND vt.s = 'x') ORDER BY id
SELECT s, count(*) FROM vt GROUP BY s ORDER BY s
SELECT * FROM vt WHERE s = 'y'
SELECT * FROM vt ORDER BY s, id
CREATE VIEW vg(grp, total) AS SELECT g, sum(v) FROM t GROUP BY g
SELECT * FROM vg ORDER BY grp
SELECT grp FROM vg WHERE total > 30 ORDER BY 1
CREATE VIEW vv AS SELECT grp, total * 10 AS big FROM vg WHERE total IS NOT NULL
SELECT * FROM vv ORDER BY grp
SELECT * FROM vv, vt WHERE vv.grp = vt.g AND vt.id = 1
CREATE VIEW vu AS SELECT id FROM t WHERE id < 3 UNION ALL SELECT id FROM t WHERE id > 4
SELECT * FROM vu ORDER BY id
CREATE VIEW vc AS WITH c(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM c WHERE n < 5) SELECT n FROM c
SELECT sum(n) FROM vc
WITH x AS (SELECT * FROM vt) SELECT count(*) FROM x
WITH vt AS (SELECT 99 AS id) SELECT * FROM vt
SELECT * FROM vt AS a, vt AS b WHERE a.id < b.id ORDER BY a.id, b.id
SELECT count(*) FROM (SELECT * FROM vt)
CREATE TABLE copy AS SELECT * FROM vt
SELECT * FROM copy ORDER BY id
INSERT INTO copy SELECT id + 100, g, v2, s FROM vt
SELECT count(*) FROM copy
UPDATE copy SET v2 = 0 WHERE id IN (SELECT id FROM vt)
SELECT sum(v2) FROM copy
DELETE FROM copy WHERE id IN (SELECT id + 100 FROM vt)
SELECT count(*) FROM copy
SELECT type, name, tbl_name, rootpage, sql FROM sqlite_master
SELECT name FROM sqlite_master WHERE type = 'view' ORDER BY name
PRAGMA table_info(vt)
PRAGMA table_info(vg)
SELECT name, type FROM pragma_table_info('vv')
CREATE VIEW vt AS SELECT 1
CREATE VIEW IF NOT EXISTS vt AS SELECT 2
CREATE VIEW t AS SELECT 1
CREATE TABLE vt(a)
CREATE TABLE IF NOT EXISTS vt(a)
CREATE VIEW IF NOT EXISTS t AS SELECT 1
INSERT INTO vt VALUES (9, 'q', 1, 'w')
UPDATE vt SET g = 'z'
DELETE FROM vt
DROP TABLE vt
DROP VIEW nosuch
DROP VIEW IF EXISTS nosuch
CREATE VIEW bad AS SELECT * FROM nosuch
SELECT * FROM bad
CREATE VIEW bad2 AS SELECT
CREATE VIEW bad3(a) AS SELECT 1, 2
SELECT * FROM bad3
CREATE VIEW bad4(a, a) AS SELECT 1, 2
ALTER TABLE t ADD COLUMN extra TEXT DEFAULT 'e'
SELECT * FROM vt ORDER BY id LIMIT 2
CREATE VIEW vall AS SELECT * FROM t
SELECT * FROM vall ORDER BY id LIMIT 2
ALTER TABLE t ADD COLUMN extra2 INTEGER
SELECT * FROM vall ORDER BY id LIMIT 2
DROP VIEW vv
SELECT * FROM vv
DROP VIEW vg
CREATE VIEW vv AS SELECT 5 AS five
SELECT * FROM vv
SELECT type, name, rootpage FROM sqlite_master
CREATE VIEW cyc1 AS SELECT * FROM cyc2
CREATE VIEW cyc2 AS SELECT * FROM cyc1
SELECT * FROM cyc1
CREATE INDEX vi ON vt(g)
CREATE TABLE cta1 AS SELECT id, g, v * 2 AS v2 FROM t
CREATE TABLE cta2 AS SELECT 1 AS x, 'a b' AS "y z"
SELECT name, sql FROM sqlite_master WHERE name LIKE 'cta%'
DROP VIEW bad
DROP VIEW bad3
DROP VIEW bad4
DROP VIEW cyc1
DROP VIEW cyc2
CREATE TABLE rn(id INTEGER PRIMARY KEY, a TEXT)
INSERT INTO rn VALUES (1, 'p'), (2, 'q')
CREATE VIEW rv AS SELECT id, a FROM rn WHERE id > 0
CREATE VIEW rv2 AS SELECT r.id, r.a, x.g FROM rn r JOIN t x ON x.id = r.id
CREATE VIEW rv3 AS SELECT rn.id, (SELECT count(*) FROM rn AS z) AS n FROM rn, t WHERE rn.id = t.id
ALTER TABLE rn RENAME TO rn2
SELECT * FROM rv ORDER BY id
SELECT * FROM rv2 ORDER BY id
SELECT * FROM rv3 ORDER BY id
SELECT name, sql FROM sqlite_master WHERE type = 'view' AND name LIKE 'rv%'
ALTER TABLE cta1 RENAME TO cta9
SELECT name, sql FROM sqlite_master WHERE name LIKE 'cta%'
CREATE TABLE w1 AS SELECT 1 AS aaaaaaaaaaaaaaaa, 2 AS bbbbbbbbbbbbbbbbbbb, 3 AS c
CREATE TABLE w2 AS SELECT 1 AS aaaaaaaaaaaaaaaa, 2 AS bbbbbbbbbbbbbbbbbbb, 3 AS cc
CREATE TABLE w3a AS SELECT 1 AS aaaaaaaaaaaaaaaa, 2 AS bbbbbbbbbbbbbbbbbbb, 3 AS cc
CREATE TABLE w4 AS SELECT 1 AS "a""b", 2 AS "c d", 3 AS eeeeeeeeeeeeeeeeeeeeeeeeee, 4 AS f
SELECT name, sql FROM sqlite_master WHERE name LIKE 'w%'
-- A view reports the declared types of the columns it reads, sizes included.
CREATE TABLE typed(a VARCHAR(250), b NUMERIC(10, 2), c DOUBLE PRECISION, d NVARCHAR (20), e, f TEXT)
CREATE VIEW typed_v AS SELECT a, b, c, d, f, rowid AS r, a || 'x' AS g FROM typed
PRAGMA table_info(typed_v)
CREATE VIEW typed_j AS SELECT x.a, y.b FROM typed x JOIN typed y ON x.a = y.a
PRAGMA table_info(typed_j)
CREATE VIEW typed_e AS SELECT e FROM typed
-- Later releases report BLOB for a column without a declared type.
@reference-only PRAGMA table_info(typed_e)
