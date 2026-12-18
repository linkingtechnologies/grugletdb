-- Result column names keep the spelling SQLite gives them.
CREATE TABLE Customer(Id INTEGER PRIMARY KEY, FullName TEXT, "Born On" DATE, city TEXT)
CREATE TABLE Visit(Id INTEGER PRIMARY KEY, CustomerId INTEGER, Note TEXT)
INSERT INTO customer VALUES(1,'Ada','1815-12-10','London'),(2,'Alan','1912-06-23','London')
INSERT INTO visit VALUES(1,1,'first'),(2,2,'second')
-- aliases, with and without AS, quoted in every way
SELECT 1 AS "TABLE_NAME"
SELECT 1 AS TABLE_NAME, 2 AS `MixedCase`, 3 AS [Other Name], 4 Plain, 5 "Quoted Bare"
SELECT fullname AS Name, FULLNAME, fullName AS "name_2" FROM customer ORDER BY Id
SELECT c.fullname AS NAME FROM customer AS C ORDER BY name
-- columns take the declared spelling, however they are written in the statement
SELECT id, FULLNAME, "born on", City FROM CUSTOMER ORDER BY ID
SELECT * FROM customer ORDER BY id
SELECT c.*, v.note FROM customer c JOIN visit v ON v.customerid = c.id ORDER BY c.id
SELECT CUSTOMER.FULLNAME, Visit.NOTE FROM customer JOIN visit ON visit.customerid = customer.id ORDER BY 1
SELECT rowid, _ROWID_, oid FROM customer ORDER BY 1
-- expressions are named by their text
SELECT Id + 1, UPPER(FullName), count( * ) FROM customer GROUP BY Id ORDER BY Id
SELECT COUNT(*) AS Total, Max(Id) AS "Max_Id" FROM customer
SELECT City AS Town, count(*) N FROM customer GROUP BY town HAVING n > 0
SELECT DISTINCT City AS "Town" FROM customer ORDER BY TOWN
-- names travel through subqueries, views, common table expressions and compounds
SELECT * FROM (SELECT Id AS Key_A, FullName FROM customer) ORDER BY key_a
SELECT key_a, FULLNAME, x.KEY_A AS K FROM (SELECT Id AS Key_A, FullName FROM customer) x ORDER BY 1
SELECT (SELECT max(id) FROM customer) AS Top_Id
WITH Cte(Alpha, Beta) AS (SELECT Id, FullName FROM customer) SELECT * FROM cte ORDER BY alpha
WITH cte AS (SELECT Id AS Gamma FROM customer) SELECT GAMMA, gamma AS g2 FROM cte ORDER BY 1
WITH RECURSIVE r(N) AS (SELECT 1 UNION ALL SELECT n + 1 FROM r WHERE n < 3) SELECT n, N AS Again FROM r
CREATE VIEW People AS SELECT Id AS PersonId, FullName AS "Display Name" FROM customer
SELECT * FROM people ORDER BY personid
SELECT PERSONID, "display name" FROM people ORDER BY 1
CREATE VIEW Named(First_Col, Second_Col) AS SELECT Id, FullName FROM customer
SELECT * FROM named ORDER BY first_col
SELECT Id AS Uno FROM customer UNION SELECT Id AS due FROM visit ORDER BY UNO
SELECT Id AS Uno FROM customer UNION ALL SELECT 9 ORDER BY 1
VALUES(1,2),(3,4)
-- tables made from queries and renamed columns keep the spelling
CREATE TABLE Copy AS SELECT Id AS CopyId, FullName FROM customer
SELECT * FROM copy ORDER BY copyid
SELECT sql FROM sqlite_master WHERE name = 'Copy' OR name = 'copy'
ALTER TABLE copy RENAME COLUMN copyid TO NewKey
SELECT newkey, * FROM copy ORDER BY 1
ALTER TABLE copy ADD COLUMN ExtraInfo TEXT
SELECT * FROM copy ORDER BY 1
PRAGMA table_info(customer)
PRAGMA table_info(people)
SELECT name, type FROM pragma_table_info('Named')
ALTER TABLE copy RENAME TO NewCopy
SELECT name FROM pragma_table_info('newcopy') ORDER BY cid
-- a subquery and a join on one; a rename that changes only the case; single quoted aliases; rowid on its own
ALTER TABLE newcopy RENAME COLUMN newkey TO NEWKEY
SELECT newkey FROM newcopy ORDER BY 1
PRAGMA table_info(newcopy)
SELECT 1 AS 'TABLE_NAME', 2 'Other'
CREATE TABLE Plain(A TEXT)
INSERT INTO plain VALUES('x')
SELECT RowId, OID, a FROM plain
SELECT s.fullname FROM (SELECT FullName FROM customer) AS s ORDER BY FULLNAME
SELECT FullName, note FROM (SELECT Id, FullName FROM customer) a JOIN visit v ON v.customerid = a.id ORDER BY 1
