-- QA0.3e.3: implicit joins, local filters, equality edges, duplicates and NULL.
CREATE TABLE ja(id INTEGER PRIMARY KEY, b INTEGER)
CREATE TABLE jb(id INTEGER PRIMARY KEY, c INTEGER)
CREATE TABLE jc(id INTEGER PRIMARY KEY, v TEXT)
CREATE TABLE jd(id INTEGER PRIMARY KEY, v INTEGER)
INSERT INTO ja VALUES(1,2),(2,2),(3,NULL),(4,3)
INSERT INTO jb VALUES(2,7),(3,8)
INSERT INTO jc VALUES(7,'yes'),(8,'no')
INSERT INTO jd VALUES(1,10),(2,20),(3,30)
SELECT ja.id,jc.v,jd.v FROM ja,jc,jd,jb WHERE jc.id=jb.c AND jb.id=ja.b AND jc.id=7 AND jd.v IN (10,30) ORDER BY ja.id,jd.v
SELECT ja.id,jc.v,jd.v FROM jd,jb,ja,jc WHERE jd.v IN (10,30) AND jc.id=7 AND jb.id=ja.b AND jc.id=jb.c ORDER BY ja.id,jd.v
SELECT ja.id,jb.id FROM ja,jb WHERE ja.b=jb.id AND ja.id>=2 ORDER BY ja.id
SELECT ja.id,jb.id FROM ja,jb WHERE ja.b=jb.id AND jb.id=999 ORDER BY ja.id
SELECT ja.id,jb.id FROM ja LEFT JOIN jb ON ja.b=jb.id WHERE jb.id IS NULL ORDER BY ja.id
SELECT ja.id,jb.id FROM ja CROSS JOIN jb WHERE ja.b=jb.id ORDER BY ja.id
SELECT ja.id,jb.id FROM ja,jb WHERE ja.b=jb.id ORDER BY ja.id LIMIT 1
SELECT count(*) FROM ja,jb WHERE ja.b=jb.id
SELECT ja.id,jb.id FROM ja,jb WHERE ja.b=jb.id OR ja.id=3 ORDER BY ja.id,jb.id

-- Boolean subtrees must remain intact, including NULL truth tables.
SELECT ja.id,jb.id FROM ja,jb WHERE (ja.id=1 OR ja.id=3) AND ja.b=jb.id ORDER BY ja.id,jb.id
SELECT ja.id,jb.id FROM jb,ja WHERE (ja.id=1 OR jb.id=3) AND ja.b=jb.id ORDER BY ja.id,jb.id
SELECT ja.id,jb.id FROM ja,jb WHERE (ja.b=jb.id OR ja.b IS NULL) AND (jb.id=2 OR jb.id=3) ORDER BY ja.id,jb.id
SELECT ja.id,jb.id FROM ja,jb WHERE NOT (ja.b=jb.id OR ja.b IS NULL) ORDER BY ja.id,jb.id
SELECT ja.id,jb.id FROM ja,jb WHERE (ja.b=jb.id OR (ja.id=3 AND jb.id=2)) ORDER BY ja.id,jb.id
SELECT ja.id,jb.id FROM ja,jb WHERE (ja.b=jb.id OR ja.b=NULL) AND jb.id=2 ORDER BY ja.id,jb.id
SELECT ja.id,jb.id FROM ja LEFT JOIN jb ON ja.b=jb.id WHERE jb.id=2 OR jb.id IS NULL ORDER BY ja.id,jb.id
