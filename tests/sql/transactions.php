<?php
declare(strict_types=1);
require __DIR__.'/../../src/Sql.php';
use GrugletDB\{MemoryStore,LocalStore,Conflict};
use GrugletDB\Sql\{Connection,Blob,Values,SqlError};
use function GrugletDB\{openDatabase,openSql};
function check(bool $c,string $message):void{if(!$c)throw new RuntimeException($message);}
function throws(callable $f,string $class):void{try{$f();}catch(Throwable $e){if($e instanceof $class)return;throw $e;}throw new RuntimeException('Expected '.$class);}
foreach([new MemoryStore(),new LocalStore($argv[1])] as $store){
    $db=openDatabase('lsm-o1',$store,32);$a=new Connection($db);$b=new Connection($db);
    $a->execute('CREATE TABLE t(id INTEGER PRIMARY KEY,n INTEGER NOT NULL,v BLOB)');
    $a->execute('INSERT INTO t VALUES(1,0,NULL),(2,0,NULL),(3,0,NULL)');
    $a->beginTransaction();$b->beginTransaction();$a->execute('UPDATE t SET n=n+1 WHERE id=1');$b->execute('UPDATE t SET n=n+1 WHERE id=2');$a->commit();$b->commit();
    check($a->query('SELECT n FROM t ORDER BY id')->rows===[[1],[1],[0]],'Independent SQL writers');
    $a->beginTransaction();$b->beginTransaction();$a->execute('UPDATE t SET n=n+1 WHERE id=1');$b->execute('UPDATE t SET n=n+2 WHERE id=1');$a->commit();throws(fn()=>$b->commit(),Conflict::class);
    check(!$b->inTransaction(),'Failed commit closes transaction');check($a->query('SELECT n FROM t WHERE id=1')->rows===[[2]],'Conflicting SQL writers');
    $a->beginTransaction();$old=$a->query('SELECT * FROM t ORDER BY id')->rows;$b->execute('UPDATE t SET n=10 WHERE id=2');check($a->query('SELECT * FROM t ORDER BY id')->rows===$old,'SQL read snapshot');$a->rollBack();
    $a->beginTransaction();$a->execute('UPDATE t SET n=20 WHERE id=2');throws(fn()=>$a->execute('INSERT INTO t VALUES(4,4,NULL),(1,9,NULL)'),SqlError::class);check($a->query('SELECT n FROM t WHERE id=2')->rows===[[20]],'Preserve earlier write');check($a->query('SELECT * FROM t WHERE id=4')->rows===[],'Undo earlier row of failed statement');$a->commit();
    $a->beginTransaction();$a->execute('UPDATE t SET n=21 WHERE id=2');throws(fn()=>$a->execute('UPDATE t SET n=99 WHERE nosuchfunction(n)'),SqlError::class);check($a->query('SELECT n FROM t WHERE id=2')->rows===[[21]],'Unsupported syntax must not modify data');$a->rollBack();
    $a->beginTransaction();$a->execute('UPDATE t SET n=30 WHERE id=1');throws(fn()=>$a->execute('UPDATE t SET n=NULL WHERE id=1'),SqlError::class);check($a->query('SELECT n FROM t WHERE id=1')->rows===[[30]],'Undo existing tentative key');$a->rollBack();
    $a->beginTransaction();$a->execute('INSERT INTO t VALUES(4,0,NULL)');$a->execute('DELETE FROM t WHERE id=4');throws(fn()=>$a->execute('INSERT INTO t VALUES(4,5,NULL),(2,1,NULL)'),SqlError::class);check($a->query('SELECT * FROM t WHERE id=4')->rows===[],'Restore tombstone');$a->commit();
    $a->execute('UPDATE t SET v=? WHERE id=1',[new Blob("\0\xff")]);
    $backup=new MemoryStore();$db->backup($backup,$backup);$copy=openSql($backup,'lsm-o1');
    $expected=$a->query('SELECT * FROM t ORDER BY id')->rows;$actual=$copy->query('SELECT * FROM t ORDER BY id')->rows;
    check(array_map(Values::encodeRow(...),$actual)===array_map(Values::encodeRow(...),$expected),'SQL backup and restore');
    $b->execute('UPDATE t SET n=99 WHERE id=1');check($copy->query('SELECT n FROM t WHERE id=1')->rows===[[2]],'Backup independent');
    check($a->query('SELECT * FROM t WHERE id=1 AND n>0')->plan==='SEARCH INTEGER PRIMARY KEY','Point plan');
    foreach(['CREATE TABLE u(id INTEGER PRIMARY KEY) STRICT, STRICT','SELECT * FROM t RIGHT JOIN t AS t2 ON 1','SELECT * FROM t; DROP TABLE t','SELECT phpinfo()','SELECT ?'] as $sql)throws(fn()=>$a->execute($sql),SqlError::class);
    check($a->query('SELECT count(*) FROM t')->rows===[[3]],'Unsupported operations failed closed');
    echo get_class($store)." SQL transactions, conflict, statement rollback, backup, indexed plan, unsupported syntax PASS\n";
}
$binary=Values::encodeRow([null,PHP_INT_MIN,PHP_INT_MAX,1.25,'',"a\0b",new Blob("\xff\0")]);
check(Values::encodeRow(Values::decodeRow($binary))===$binary,'binary record roundtrip');
foreach(['',substr($binary,0,-1),$binary.'x','GRS2'.substr($binary,4)] as $bad)throws(fn()=>Values::decodeRow($bad),SqlError::class);
echo "Binary row format and truncation checks PASS\n";
