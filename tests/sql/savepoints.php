<?php
declare(strict_types=1);
require __DIR__.'/../../src/Sql.php';
use GrugletDB\{MemoryStore,LocalStore,Conflict};
use function GrugletDB\{openDatabase,openSql};
function check(bool $c,string $s):void{if(!$c)throw new RuntimeException($s);}
foreach([new MemoryStore(),new LocalStore($argv[1])] as $store){
 $a=openSql($store);$b=openSql($store);
 $a->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, code TEXT UNIQUE, n INTEGER)');
 $a->execute("INSERT INTO t VALUES(1,'one',1),(2,'two',2)");
 $a->execute('SAVEPOINT outer');$a->execute("UPDATE t SET code='new' WHERE id=1");$a->execute('SAVEPOINT inner');$a->execute("UPDATE t SET code='temp' WHERE id=2");$a->execute('ROLLBACK TO inner');$a->execute('RELEASE inner');
 check($b->query("SELECT id FROM t WHERE code='new'")->rows===[],'Uncommitted write invisible');$a->execute('RELEASE outer');check($b->query("SELECT id FROM t WHERE code='new'")->rows===[[1]],'Root release committed');check($b->query("SELECT id FROM t WHERE code='temp'")->rows===[],'Undone index absent');check($b->query("SELECT id FROM t WHERE code='two'")->rows===[[2]],'Original index restored');
 $a->beginTransaction();$a->execute('SAVEPOINT sp');$a->query('SELECT n FROM t WHERE id=1');$a->execute('ROLLBACK TO sp');$a->execute('UPDATE t SET n=10 WHERE id=2');$b->execute('UPDATE t SET n=20 WHERE id=1');try{$a->commit();throw new RuntimeException('Expected OCC conflict');}catch(Conflict){}check($b->query('SELECT n FROM t ORDER BY id')->rows===[[20],[2]],'Rollback does not discard OCC dependencies');
 $a->beginTransaction();$a->execute('SAVEPOINT sp');$a->execute('UPDATE t SET n=100 WHERE id=1');$a->execute('ROLLBACK TO sp');$a->execute('RELEASE sp');$a->execute('UPDATE t SET n=30 WHERE id=1');$b->execute('UPDATE t SET n=40 WHERE id=2');$a->commit();check($b->query('SELECT n FROM t ORDER BY id')->rows===[[30],[40]],'Independent commit with savepoint');
 $db=openDatabase('lsm-o1',$store);$backup=new MemoryStore();$db->backup($backup,$backup);$copy=openSql($backup);check($copy->query('SELECT a.id,b.code FROM t a JOIN t b ON a.id=b.id ORDER BY a.id')->rows===[[1,'new'],[2,'two']],'Backup after savepoint');
 echo get_class($store)." savepoint visibility, index rollback, OCC, independent commit, backup PASS\n";
}
