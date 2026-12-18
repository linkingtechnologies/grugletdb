-- schema introspection: PRAGMA table_info, index_list, index_info, foreign_key_list, sqlite_master
CREATE TABLE p(id INTEGER PRIMARY KEY, name TEXT NOT NULL, score REAL DEFAULT 1.5, tag VARCHAR(10) DEFAULT 'x', blobby BLOB)
CREATE TABLE q(a INTEGER, b TEXT, c INTEGER, PRIMARY KEY(a, b), UNIQUE(c))
CREATE TABLE r(id INTEGER PRIMARY KEY, pid INTEGER REFERENCES p(id) ON DELETE CASCADE, note TEXT)
CREATE INDEX p_name ON p(name)
CREATE UNIQUE INDEX p_tag ON p(tag, score)
PRAGMA table_info(p)
PRAGMA table_info('q')
PRAGMA table_info(r)
PRAGMA table_info(nope)
PRAGMA table_xinfo(p)
PRAGMA index_list(p)
PRAGMA index_list(q)
PRAGMA index_info(p_name)
PRAGMA index_info(p_tag)
PRAGMA index_xinfo(p_name)
PRAGMA foreign_key_list(r)
PRAGMA foreign_key_list(p)
PRAGMA table_list
PRAGMA database_list
SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name
SELECT name, tbl_name FROM sqlite_master WHERE type = 'index' ORDER BY name
SELECT type, name, tbl_name FROM sqlite_master ORDER BY type, name
SELECT count(*) FROM sqlite_master
SELECT name FROM sqlite_schema WHERE type = 'table' ORDER BY name
SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'p'
SELECT sql FROM sqlite_master WHERE name = 'p'
SELECT name FROM sqlite_master WHERE name LIKE 'sqlite_%' ORDER BY name
SELECT name FROM pragma_table_info('p') ORDER BY cid
SELECT name, type, pk FROM pragma_table_info('q') ORDER BY cid
SELECT count(*) FROM pragma_index_list('p')
DROP INDEX p_name
SELECT name FROM sqlite_master WHERE type = 'index' ORDER BY name
CREATE TABLE s(x)
PRAGMA table_info(s)
SELECT name, type FROM sqlite_master WHERE name = 'vv'
ALTER TABLE p RENAME TO pp
SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name
PRAGMA table_info(pp)
PRAGMA user_version
PRAGMA encoding
