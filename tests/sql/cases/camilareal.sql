-- Findings from running the schema and queries of a real Camila application (ADOdb GenID sequence tables, worktables).
CREATE TABLE seq1 (id integer)
CREATE TABLE seq2 (id Int, a text, b Real, c blob, d any, e Integer Primary Key, f varchar(10), g unsigned int, h float, i INT(5), j "integer")
PRAGMA table_info(seq1)
PRAGMA table_info(seq2)
SELECT name, type FROM pragma_table_info('seq2') ORDER BY cid
SELECT lower("type") AS "DATA_TYPE" FROM pragma_table_info('seq1') WHERE '' IN ('', 'x') ORDER BY "cid"
