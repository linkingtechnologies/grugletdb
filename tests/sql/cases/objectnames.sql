-- Names of tables, views, indexes and referenced columns keep the spelling they were declared with.
CREATE TABLE Customer(Id INTEGER PRIMARY KEY AUTOINCREMENT, Email TEXT UNIQUE, FullName TEXT)
CREATE TABLE "Order Lines"(Id INTEGER, CustomerId INTEGER REFERENCES CUSTOMER(ID), Code TEXT, PRIMARY KEY(Id, Code))
CREATE TABLE Note(Owner INTEGER, FOREIGN KEY(OWNER) REFERENCES customer(id) ON DELETE CASCADE)
CREATE INDEX IxName ON CUSTOMER(fullname)
CREATE VIEW ActiveOnes AS SELECT * FROM customer
CREATE TABLE CopyOf AS SELECT FullName FROM customer
INSERT INTO customer(email, fullname) VALUES('a@x','Ada')
SELECT type, name, tbl_name FROM sqlite_master ORDER BY name
SELECT name FROM sqlite_master WHERE name = 'Customer'
SELECT name FROM sqlite_master WHERE name = 'customer'
SELECT name, seq FROM sqlite_sequence
SELECT seq FROM sqlite_sequence WHERE name = 'Customer'
UPDATE sqlite_sequence SET seq = 10 WHERE name = 'Customer'
SELECT name, seq FROM sqlite_sequence
PRAGMA index_list(customer)
PRAGMA index_list("order lines")
PRAGMA index_info(IXNAME)
PRAGMA index_info(sqlite_autoindex_customer_1)
PRAGMA foreign_key_list(note)
PRAGMA foreign_key_list("ORDER LINES")
PRAGMA table_list(CUSTOMER)
-- a rename takes the new spelling everywhere
ALTER TABLE CUSTOMER RENAME TO Client
SELECT type, name, tbl_name FROM sqlite_master ORDER BY name
SELECT name, sql FROM sqlite_master WHERE tbl_name = 'Client' ORDER BY name
SELECT name, seq FROM sqlite_sequence
PRAGMA foreign_key_list(note)
PRAGMA index_list(client)
ALTER TABLE client RENAME TO CLIENT
DROP VIEW activeones
ALTER TABLE client RENAME COLUMN ID TO ClientId
PRAGMA foreign_key_list(note)
PRAGMA foreign_key_list("order lines")
DROP INDEX IXNAME
DROP TABLE COPYOF
SELECT type, name, tbl_name FROM sqlite_master ORDER BY name
