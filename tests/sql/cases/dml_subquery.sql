-- subqueries in UPDATE and DELETE, correlated subqueries, correlated EXISTS
CREATE TABLE dept(id INTEGER PRIMARY KEY, name TEXT, region TEXT)
CREATE TABLE emp(id INTEGER PRIMARY KEY, name TEXT, dept_id INTEGER, pay INTEGER, boss INTEGER)
INSERT INTO dept VALUES(1,'dev','n'),(2,'ops','s'),(3,'hr','n'),(4,'empty','e')
INSERT INTO emp VALUES(1,'ann',1,100,NULL),(2,'bob',1,90,1),(3,'cal',2,80,1),(4,'dee',2,80,3),(5,'eve',NULL,70,3),(6,'fay',3,60,2)
UPDATE emp SET pay = pay + 1 WHERE dept_id IN (SELECT id FROM dept WHERE region = 'n')
SELECT id, pay FROM emp ORDER BY id
UPDATE emp SET pay = 0 WHERE dept_id NOT IN (SELECT id FROM dept WHERE region = 'n')
SELECT id, pay FROM emp ORDER BY id
UPDATE emp SET pay = (SELECT count(*) FROM dept) WHERE id = 5
UPDATE emp SET boss = (SELECT id FROM emp e2 WHERE e2.name = 'ann') WHERE boss IS NULL AND id > 1
SELECT id, boss FROM emp ORDER BY id
DELETE FROM emp WHERE dept_id IN (SELECT id FROM dept WHERE name = 'hr')
SELECT count(*) FROM emp
DELETE FROM emp WHERE id IN (SELECT boss FROM emp WHERE boss IS NOT NULL) AND pay = 0
SELECT id FROM emp ORDER BY id
DELETE FROM emp WHERE dept_id IN (SELECT id FROM dept WHERE region = 'zz')
SELECT name FROM emp WHERE pay = (SELECT max(pay) FROM emp)
SELECT name, (SELECT name FROM dept d WHERE d.id = emp.dept_id) FROM emp ORDER BY id
SELECT name, (SELECT count(*) FROM emp e2 WHERE e2.dept_id = e1.dept_id) FROM emp e1 ORDER BY id
SELECT name FROM emp e1 WHERE pay > (SELECT avg(pay) FROM emp e2 WHERE e2.dept_id = e1.dept_id) ORDER BY id
SELECT name FROM dept d WHERE EXISTS (SELECT 1 FROM emp e WHERE e.dept_id = d.id) ORDER BY id
SELECT name FROM dept d WHERE NOT EXISTS (SELECT 1 FROM emp e WHERE e.dept_id = d.id) ORDER BY id
SELECT name FROM emp e WHERE EXISTS (SELECT 1 FROM emp b WHERE b.id = e.boss AND b.pay > e.pay) ORDER BY id
SELECT d.name, (SELECT max(pay) FROM emp e WHERE e.dept_id = d.id) m FROM dept d ORDER BY d.id
SELECT d.name FROM dept d WHERE (SELECT count(*) FROM emp e WHERE e.dept_id = d.id) >= 2 ORDER BY d.id
SELECT id FROM emp WHERE dept_id IN (SELECT id FROM dept WHERE dept.region = 'n' AND dept.id = emp.dept_id) ORDER BY id
SELECT id FROM emp WHERE id IN (SELECT boss FROM emp) ORDER BY id
SELECT id FROM emp WHERE boss NOT IN (SELECT id FROM emp WHERE pay > 85) ORDER BY id
SELECT (SELECT 1 WHERE 0)
SELECT (SELECT id FROM dept ORDER BY id LIMIT 1)
SELECT (SELECT id, name FROM dept)
SELECT id FROM emp WHERE dept_id IN (SELECT id, name FROM dept)
UPDATE emp SET pay = (SELECT pay FROM emp e2 WHERE e2.id = emp.boss) WHERE boss IS NOT NULL
SELECT id, pay FROM emp ORDER BY id
DELETE FROM emp WHERE EXISTS (SELECT 1 FROM dept d WHERE d.id = emp.dept_id AND d.region = 's')
SELECT id FROM emp ORDER BY id
DELETE FROM emp WHERE NOT EXISTS (SELECT 1 FROM dept d WHERE d.id = emp.dept_id)
SELECT id FROM emp ORDER BY id
