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
    $db->execute('START TRANSACTION');
    $db->execute('DELETE FROM emp');
    $db->execute('ROLLBACK WORK');
    ck($q('SELECT COUNT(*) FROM emp')===[[2]],'rollback work');
    foreach ([
        'SELECT id FROM emp WHERE id > ALL (SELECT id FROM emp)',
        "SELECT DATE '2020-13-01'",
        'DROP TABLE dept CASCADE',
        'PRAGMA table_info(emp)',
        'INSERT OR REPLACE INTO dept VALUES (1)',
        'SELECT * FROM emp NATURAL JOIN dept',
        'GRANT SELECT ON emp TO PUBLIC',
    ] as $bad) {
        $rejected=false;
        try{$db->prepare($bad);}catch(SqlError){$rejected=true;}
        ck($rejected,'unsupported syntax accepted: '.$bad);
    }
    ck(!$db->inTransaction(),'rejected statements do not start transactions');
    $native=openSql($store,'lsm-o1',0,0);
    ck($native->query('SELECT COUNT(*) FROM emp')->rows===[[2]],'native reader');
    $rejected=false;
    try{$native->prepare('START TRANSACTION');}catch(SqlError){$rejected=true;}
    ck($rejected,'default dialect unchanged');
}
echo "PASS SQL-92 entry syntax frontend\n";
