<?php
declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/GrugletDB.php';
use GrugletDB\{MemoryStore,LocalStore};
use GrugletDB\Sql\{MySQLDialect,SQLiteDialect,SqlError};
use function GrugletDB\openSql;
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);}
foreach ([new MemoryStore(),new LocalStore($argv[1])] as $store) {
    $db=openSql($store,'lsm-o1',0,0,dialect:new MySQLDialect());
    ck($db->dialectName()==='mysql-subset','frontend identity');
    $db->execute('CREATE TABLE `t`(`id` INTEGER PRIMARY KEY,`v` TEXT)');
    $db->execute("INSERT INTO t VALUES(1,'START TRANSACTION'),(2,'IGNORE'),(3,'a''b')");
    $db->execute('/* START TRANSACTION */ START /* ordinary */ TRANSACTION');
    $db->execute('UPDATE t SET v=? WHERE id=?',['pending',1]);
    ck($db->query('SELECT v FROM t WHERE id=1')->rows===[['pending']],'transaction visibility');
    $db->execute('ROLLBACK');
    ck($db->query('SELECT `v` FROM `t` ORDER BY `id` LIMIT ?,?',[1,2])->rows===[['IGNORE'],["a'b"]],'limit order and quoting');
    ck($db->query('SELECT v FROM t WHERE id=1')->rows===[['START TRANSACTION']],'rollback');
    $db->execute('START TRANSACTION');
    $db->execute('UPDATE t SET v=? WHERE id=?',['committed',1]);
    $db->execute('COMMIT');
    foreach ([
        'INSERT IGNORE INTO t VALUES(1,2)',
        'INSERT OR IGNORE INTO t VALUES(1,2)',
        'INSERT INTO t VALUES(1,2) ON DUPLICATE KEY UPDATE v=3',
        'CREATE TABLE x(id INT AUTO_INCREMENT)',
        'CREATE TABLE x(id INT UNSIGNED)',
        'SELECT 1 || 2',
        'SELECT "ambiguous"',
        "SELECT 'a\\b'",
        'SELECT 1--2',
        'SELECT 1 # comment',
        'SELECT :x',
        'SELECT ?2',
        '/*! SELECT 1 */ SELECT 2',
        'SELECT /*+ hint */ 1',
        'SELECT 1 /* unterminated',
        'START TRANSACTION READ ONLY',
        'START TRANSACTION; SELECT 1',
        'REPLACE INTO t VALUES(1,2)'
    ] as $bad) {
        $rejected=false;
        try{$db->prepare($bad);}catch(SqlError){$rejected=true;}
        ck($rejected,'unsupported syntax accepted: '.$bad);
    }
    ck(!$db->inTransaction(),'rejected statements do not start transactions');
    $native=openSql($store,'lsm-o1',0,0);
    ck($native->query('SELECT v FROM t WHERE id=1')->rows===[['committed']],'native reader');
    $rejected=false;
    try{$native->prepare('START TRANSACTION');}catch(SqlError){$rejected=true;}
    ck($rejected,'default dialect unchanged');
}
echo "PASS restricted MySQL syntax frontend\n";
