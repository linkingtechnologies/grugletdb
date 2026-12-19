<?php
declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/GrugletDB.php';
use GrugletDB\{MemoryStore,LocalStore};
use GrugletDB\Sql\SqlError;
use function GrugletDB\openSql;
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);}
function fails(callable $f,string $label):void{try{$f();}catch(SqlError){return;}throw new RuntimeException($label);}
foreach ([new MemoryStore(),new LocalStore($argv[1])] as $store) {
    $db=openSql($store);
    $db->execute('CREATE TABLE s(id INTEGER PRIMARY KEY, n INT, r REAL, t TEXT, b BLOB, a ANY) STRICT');
    $db->execute("INSERT INTO s VALUES (1,'42',3,'x',x'00ff',7)");
    ck($db->query('SELECT n,r,t,typeof(a) FROM s')->rows===[[42,3.0,'x','integer']],'coerced');
    fails(fn()=>$db->execute("INSERT INTO s(id,n) VALUES (2,'abc')"),'text into int');
    fails(fn()=>$db->execute("INSERT INTO s(id,b) VALUES (2,'abc')"),'text into blob');
    fails(fn()=>$db->execute("UPDATE s SET n='zz' WHERE id=1"),'update checked');
    $db->execute("INSERT INTO s(id,t) VALUES (3,5)");
    ck($db->query('SELECT typeof(t) FROM s WHERE id=3')->rows===[['text']],'int into text coerced');
    fails(fn()=>$db->execute('CREATE TABLE bad(x VARCHAR(5)) STRICT'),'unknown type');
    fails(fn()=>$db->execute('CREATE TABLE bad(x) STRICT'),'missing type');
    fails(fn()=>$db->execute('ALTER TABLE s ADD COLUMN z NUMERIC'),'alter type');
    $db->execute('ALTER TABLE s ADD COLUMN z INTEGER DEFAULT 0');
    $db->execute('CREATE TABLE loose(x NUMERIC)');
    $db->execute("INSERT INTO loose VALUES ('abc')");
    ck($db->query('SELECT x FROM loose')->rows===[['abc']],'non-strict unchanged');
}
echo "OK\n";
