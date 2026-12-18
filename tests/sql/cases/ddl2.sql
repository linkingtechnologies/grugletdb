-- ALTER TABLE, CREATE TABLE AS, sqlite_master and PRAGMA after schema changes
CREATE TABLE person(id INTEGER PRIMARY KEY, Name TEXT NOT NULL, age INTEGER DEFAULT 18, "Mixed Case" REAL, note TEXT)
CREATE INDEX person_name ON person(Name)
CREATE UNIQUE INDEX person_note ON person(note)
INSERT INTO person VALUES(1,'ann',30,1.5,'n1'),(2,'bob',NULL,2.5,'n2')
INSERT INTO person(id, Name) VALUES(3,'cid')
SELECT * FROM person ORDER BY id
SELECT Name, "Mixed Case" FROM person WHERE id = 1
ALTER TABLE person RENAME TO people
SELECT * FROM people ORDER BY id
SELECT * FROM person
SELECT name, type, tbl_name, sql FROM sqlite_master ORDER BY rootpage
PRAGMA index_list(people)
PRAGMA index_info(person_name)
PRAGMA table_info(people)
SELECT id FROM people WHERE Name = 'bob'
INSERT INTO people(id, Name, note) VALUES(4, 'dee', 'n1')
ALTER TABLE people RENAME COLUMN Name TO full_name
SELECT * FROM people ORDER BY id
SELECT full_name FROM people WHERE full_name = 'bob'
SELECT Name FROM people
PRAGMA table_info(people)
SELECT sql FROM sqlite_master WHERE name = 'people'
SELECT sql FROM sqlite_master WHERE name = 'person_name'
ALTER TABLE people RENAME COLUMN age TO years
ALTER TABLE people RENAME COLUMN nosuch TO x
ALTER TABLE people RENAME COLUMN years TO id
ALTER TABLE nosuch RENAME TO x
ALTER TABLE people RENAME TO sqlite_x
ALTER TABLE people ADD COLUMN extra TEXT DEFAULT 'e'
ALTER TABLE people ADD COLUMN flag INTEGER NOT NULL DEFAULT 0
ALTER TABLE people ADD COLUMN bad INTEGER NOT NULL
ALTER TABLE people ADD COLUMN u TEXT UNIQUE
ALTER TABLE people ADD COLUMN id2 INTEGER PRIMARY KEY
SELECT * FROM people ORDER BY id
SELECT sql FROM sqlite_master WHERE name = 'people'
INSERT INTO people(id, full_name) VALUES(5, 'eve')
SELECT id, extra, flag FROM people ORDER BY id
ALTER TABLE people DROP COLUMN extra
SELECT * FROM people ORDER BY id
ALTER TABLE people DROP COLUMN full_name
ALTER TABLE people DROP COLUMN id
ALTER TABLE people DROP COLUMN note
ALTER TABLE people DROP COLUMN nosuch
DROP INDEX person_note
ALTER TABLE people DROP COLUMN note
SELECT * FROM people ORDER BY id
SELECT sql FROM sqlite_master WHERE name = 'people'
INSERT INTO people VALUES(6,'fay',40,3.5,0)
SELECT * FROM people WHERE id = 6
ALTER TABLE people DROP COLUMN "Mixed Case"
PRAGMA table_info(people)
SELECT sql FROM sqlite_master WHERE name = 'people'
CREATE TABLE par(id INTEGER PRIMARY KEY, label TEXT)
CREATE TABLE kid(id INTEGER PRIMARY KEY, pid INTEGER REFERENCES par(id) ON DELETE CASCADE, junk TEXT)
INSERT INTO par VALUES(1,'p1'),(2,'p2')
INSERT INTO kid VALUES(1,1,'x'),(2,2,'y'),(3,2,'z')
ALTER TABLE par RENAME TO parent
INSERT INTO kid VALUES(4,2,'q')
SELECT id FROM kid ORDER BY id
PRAGMA foreign_key_list(kid)
ALTER TABLE parent RENAME COLUMN id TO pid2
SELECT sql FROM sqlite_master WHERE name = 'kid'
PRAGMA foreign_key_list(kid)
ALTER TABLE kid DROP COLUMN junk
SELECT * FROM kid ORDER BY id
CREATE TABLE src(id INTEGER PRIMARY KEY, a TEXT, b INTEGER, c REAL, d NUMERIC, e BLOB, f VARCHAR(10), g)
INSERT INTO src VALUES(1,'x',2,3.5,4,x'01','v','any'),(2,NULL,NULL,NULL,NULL,NULL,NULL,NULL)
CREATE TABLE cp AS SELECT * FROM src
SELECT * FROM cp ORDER BY id
PRAGMA table_info(cp)
SELECT sql FROM sqlite_master WHERE name = 'cp'
CREATE TABLE cp2 AS SELECT id, b * 2 AS dbl, upper(a) AS up, b + c, 'lit', 1.5, NULL FROM src
PRAGMA table_info(cp2)
SELECT * FROM cp2 ORDER BY id
CREATE TABLE cp3 AS SELECT a, count(*) AS n FROM src GROUP BY a
SELECT * FROM cp3 ORDER BY a
CREATE TABLE cp4 AS SELECT * FROM src WHERE 0
SELECT count(*) FROM cp4
INSERT INTO cp4(a) VALUES('after')
SELECT a, rowid FROM cp4
CREATE TABLE IF NOT EXISTS cp AS SELECT 1
CREATE TABLE cp AS SELECT 1
CREATE TABLE cp5 AS SELECT cast(a AS INTEGER) AS ci, cast(b AS TEXT) AS ct FROM src
PRAGMA table_info(cp5)
CREATE TABLE cp6 AS WITH r(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM r WHERE n < 3) SELECT n FROM r
SELECT * FROM cp6 ORDER BY n
CREATE TABLE cp7 AS SELECT 1 AS a UNION ALL SELECT 2
SELECT * FROM cp7 ORDER BY a
CREATE TABLE cp8(x) AS SELECT 1
CREATE TABLE cp9 AS SELECT a.id AS aid, b.id AS bid FROM src a JOIN src b ON a.id <= b.id
SELECT * FROM cp9 ORDER BY 1, 2
SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name
SELECT count(*) FROM sqlite_master WHERE type = 'index'
SELECT name, tbl_name FROM sqlite_master WHERE type = 'index' ORDER BY name
SELECT * FROM sqlite_schema WHERE name = 'cp'
PRAGMA user_version
PRAGMA user_version = 7
PRAGMA user_version
SELECT user_version FROM pragma_user_version
SELECT name, type, "notnull", dflt_value, pk FROM pragma_table_info('src') ORDER BY cid
SELECT name FROM pragma_table_info('cp2') WHERE type = 'INT'
SELECT count(*) FROM pragma_index_list('nosuchtable')
PRAGMA table_info(nosuchtable)
PRAGMA nosuchpragma
PRAGMA nosuchpragma = 1
