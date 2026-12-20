<?php
declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/GrugletDB.php';
use GrugletDB\{MemoryStore,LocalStore};
use GrugletDB\Sql\{Sql92Dialect,SqlError};
use function GrugletDB\openSql;
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);}
foreach ([new MemoryStore(),new LocalStore($argv[1])] as $store) {
    $db=openSql($store,'lsm-o1',0,0,dialect:new Sql92Dialect());
    ck($db->dialectName()==='sql92-entry','frontend identity');
    $db->execute('CREATE TABLE emp(id INTEGER PRIMARY KEY, name VARCHAR(20), dept CHAR(3), hired DATE)');
    $db->execute('CREATE TABLE dept(code CHAR(3) PRIMARY KEY)');
    $db->execute("INSERT INTO emp VALUES (1,'  Ann ','ENG',DATE '2020-01-05'),(2,'Bob','OPS',DATE '2021-02-03')");
    $db->execute("INSERT INTO dept VALUES ('ENG')");
    $q=fn(string $sql)=>$db->query($sql)->rows;
    ck($q('SELECT CHAR_LENGTH(name), OCTET_LENGTH(name) FROM emp ORDER BY id')===[[6,6],[3,3]],'lengths');
    ck($q('SELECT SUBSTRING(name FROM 3 FOR 2), SUBSTRING(name FROM 3) FROM emp ORDER BY id')===[['An','Ann '],['b','b']],'substring');
    ck($q("SELECT TRIM(BOTH ' ' FROM name), TRIM(LEADING ' ' FROM name), TRIM(TRAILING FROM name) FROM emp WHERE id=1")
        ===[['Ann','Ann ','  Ann']],'trim');
    ck($q("SELECT POSITION('n' IN name) FROM emp ORDER BY id")===[[4],[0]],'position');
    ck($q("SELECT name FROM emp WHERE hired = DATE '2021-02-03'")===[['Bob']],'typed literal');
    ck($q('SELECT id FROM emp WHERE dept = ANY (SELECT code FROM dept)')===[[1]],'= ANY');
    ck($q('SELECT id FROM emp WHERE dept <> ALL (SELECT code FROM dept)')===[[2]],'<> ALL');
    ck($q('SELECT id FROM emp ORDER BY id DESC FETCH FIRST 1 ROWS ONLY')===[[2]],'fetch first');
    $db->execute('CREATE TABLE ca(id INTEGER PRIMARY KEY, x INT, y TEXT)');$db->execute('CREATE TABLE cb(y TEXT, z INT, x INT)');
    $db->execute("INSERT INTO ca VALUES (1,10,'p'),(2,20,'q'),(3,10,'p')");$db->execute("INSERT INTO cb VALUES ('p',5,10),('r',6,30)");
    ck($q('SELECT * FROM ca UNION CORRESPONDING SELECT * FROM cb')===[[10,'p'],[20,'q'],[30,'r']],'union corr');
    ck($q('SELECT * FROM ca UNION ALL CORRESPONDING SELECT * FROM cb')===[[10,'p'],[20,'q'],[10,'p'],[10,'p'],[30,'r']],'union all corr');
    ck($q('SELECT * FROM ca INTERSECT CORRESPONDING BY (x) SELECT * FROM cb')===[[10]],'intersect corr by');
    ck($q('SELECT * FROM ca EXCEPT CORRESPONDING SELECT * FROM cb')===[[20,'q']],'except corr');
    try { $q('SELECT id FROM ca UNION CORRESPONDING SELECT z FROM cb'); ck(false,'corr without common column'); } catch (SqlError) {}
    $db->execute('CREATE TABLE n(v INTEGER)');
    $db->execute('INSERT INTO n VALUES (1),(3),(5)');
    $db->execute('CREATE TABLE z(v INTEGER)');
    $db->execute('CREATE TABLE nz(v INTEGER)');
    $db->execute('INSERT INTO nz VALUES (2),(NULL)');
    $lit=fn(string $v)=>$q("SELECT $v")[0][0];
    $cases=[
        '4 > ALL (SELECT v FROM n)'=>0, '6 > ALL (SELECT v FROM n)'=>1, '3 >= ANY (SELECT v FROM n)'=>1,
        '0 > ANY (SELECT v FROM n)'=>0, '1 < ALL (SELECT v FROM n WHERE v > 1)'=>1, '3 <= ALL (SELECT v FROM n)'=>0,
        '9 > ALL (SELECT v FROM z)'=>1, '9 > ANY (SELECT v FROM z)'=>0, 'NULL > ALL (SELECT v FROM z)'=>1,
        'NULL > ALL (SELECT v FROM n)'=>null, '3 > ALL (SELECT v FROM nz)'=>null, '1 > ALL (SELECT v FROM nz)'=>0,
        '3 > ANY (SELECT v FROM nz)'=>1, '1 > ANY (SELECT v FROM nz)'=>null, '2 = ANY (SELECT v FROM nz)'=>1,
        '2 <> ALL (SELECT v FROM nz)'=>0, '7 <> ALL (SELECT v FROM nz)'=>null, '3 <> ALL (SELECT v FROM n)'=>0,
        '2 < SOME (SELECT v FROM n)'=>1, '9 = ALL (SELECT v FROM z)'=>1, '3 = ALL (SELECT 3)'=>1,
    ];
    foreach ($cases as $expr=>$want) ck($lit($expr)===$want,"quantified $expr");
    ck($q('SELECT v FROM n WHERE v > ALL (SELECT v FROM nz WHERE v IS NOT NULL) ORDER BY v')===[[3],[5]],'> ALL in WHERE');
    ck($q('SELECT v FROM n a WHERE v >= ALL (SELECT v FROM n b WHERE b.v < a.v + 3) ORDER BY v')===[[5]],'correlated ALL');
    ck($q('SELECT v FROM n a WHERE v <= ALL (SELECT b.v FROM n b WHERE b.v >= a.v) ORDER BY v')===[[1],[3],[5]],'correlated <= ALL');
    ck($q('SELECT v FROM n a WHERE NOT v < ANY (SELECT v FROM n b WHERE b.v > a.v) ORDER BY v')===[[5]],'NOT < ANY');
    $db->execute('START TRANSACTION');
    $db->execute('DELETE FROM emp');
    $db->execute('ROLLBACK WORK');
    ck($q('SELECT COUNT(*) FROM emp')===[[2]],'rollback work');
    $db->execute('CREATE TABLE l(k INTEGER, a INTEGER, c INTEGER)');
    $db->execute('CREATE TABLE r(k INTEGER, b INTEGER, c INTEGER)');
    $db->execute('CREATE TABLE s(k INTEGER, d INTEGER)');
    $db->execute('INSERT INTO l VALUES (1,10,100),(2,20,200),(3,30,300)');
    $db->execute('INSERT INTO r VALUES (1,11,100),(2,22,999),(4,44,400)');
    $db->execute('INSERT INTO s VALUES (1,5),(3,6)');
    ck($q('SELECT * FROM l JOIN r USING (k) ORDER BY k')===[[1,10,100,11,100],[2,20,200,22,999]],'USING star');
    ck($q('SELECT * FROM l NATURAL JOIN r')===[[1,100,10,11]],'NATURAL star');
    ck($q('SELECT k, a, b FROM l LEFT JOIN r USING (k) ORDER BY k')===[[1,10,11],[2,20,22],[3,30,null]],'LEFT USING');
    ck($q('SELECT k FROM l JOIN r USING (k) JOIN s USING (k)')===[[1]],'chained USING');
    ck($q('SELECT * FROM l JOIN r USING (k) JOIN s USING (k)')===[[1,10,100,11,100,5]],'chained USING star');
    ck($q('SELECT r.k FROM l JOIN r USING (k) ORDER BY 1')===[[1],[2]],'qualified merged column');
    ck($q('SELECT COUNT(*) FROM l NATURAL JOIN s')===[[2]],'NATURAL one column');
    ck($q('SELECT COUNT(*) FROM s NATURAL JOIN emp')===[[4]],'NATURAL without common columns');
    ck($q('SELECT x.k FROM (SELECT k FROM l NATURAL JOIN s) x ORDER BY 1')===[[1],[3]],'NATURAL in a derived table');
    foreach ([
        'SELECT c FROM l JOIN r USING (k)',
        'SELECT * FROM l JOIN r USING (zz)',
        'SELECT * FROM l JOIN r USING (a)',
        'SELECT * FROM l CROSS JOIN r USING (k)',
        'SELECT * FROM l NATURAL CROSS JOIN r',
        'SELECT * FROM l JOIN r USING (k, k)',
        'CREATE VIEW nv AS SELECT * FROM l NATURAL JOIN s',
    ] as $bad) {
        $rejected=false;
        try{$db->execute($bad);}catch(SqlError){$rejected=true;}
        ck($rejected,'bad join accepted: '.$bad);
    }
    foreach ([
        "SELECT DATE '2020-13-01'",
        'DROP SCHEMA s CASCADE',
        'PRAGMA table_info(emp)',
        'INSERT OR REPLACE INTO dept VALUES (1)',
        'GRANT SELECT ON emp TO PUBLIC',
        'CREATE VIEW bad AS SELECT id FROM emp WHERE id > ALL (SELECT id FROM emp)',
        'SELECT 1 > ALL (1, 2)',
        'SELECT (1, 2) > ALL (SELECT 1, 2)',
    ] as $bad) {
        $rejected=false;
        try{$db->prepare($bad);}catch(SqlError){$rejected=true;}
        ck($rejected,'unsupported syntax accepted: '.$bad);
    }
    ck(!$db->inTransaction(),'rejected statements do not start transactions');
    $db->execute('CREATE TABLE tmp(a INTEGER)');
    $db->execute('CREATE VIEW va AS SELECT a FROM tmp');
    $db->execute('CREATE VIEW vb AS SELECT a FROM va');
    foreach (['DROP TABLE tmp RESTRICT','DROP VIEW va RESTRICT','DROP INDEX x CASCADE'] as $bad) {
        $rejected=false;
        try{$db->execute($bad);}catch(SqlError){$rejected=true;}
        ck($rejected,'restrict or cascade misuse accepted: '.$bad);
    }
    $db->execute('DROP VIEW vb RESTRICT');
    $db->execute('DROP VIEW va CASCADE');
    $db->execute('CREATE VIEW va AS SELECT a FROM tmp');
    $db->execute('CREATE VIEW vb AS SELECT a FROM va');
    $db->execute('DROP TABLE tmp CASCADE');
    $gone=false;
    try{$db->query('SELECT * FROM vb');}catch(SqlError){$gone=true;}
    ck($gone,'cascade drops the dependent views');
    $db->execute('CREATE TABLE par(id INTEGER PRIMARY KEY)');
    $db->execute('CREATE TABLE kid(x INTEGER REFERENCES par(id))');
    $kept=false;
    try{$db->execute('DROP TABLE par CASCADE');}catch(SqlError){$kept=true;}
    ck($kept,'cascade keeps refusing a referenced table');
    $native=openSql($store,'lsm-o1',0,0);
    ck($native->query('SELECT COUNT(*) FROM emp')->rows===[[2]],'native reader');
    $rejected=false;
    try{$native->prepare('START TRANSACTION');}catch(SqlError){$rejected=true;}
    ck($rejected,'default dialect unchanged');
}
echo "PASS SQL-92 entry syntax frontend\n";
