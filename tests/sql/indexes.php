<?php
declare(strict_types=1);
require __DIR__.'/../../src/Sql.php';
use GrugletDB\{MemoryStore,LocalStore,Conflict,Codec};
use GrugletDB\Sql\{Connection,SqlError};
use function GrugletDB\openDatabase;
function ok(bool $yes,string $msg):void{if(!$yes)throw new RuntimeException($msg);}
function reject(callable $f,string $class):void{try{$f();}catch(Throwable $e){if($e instanceof $class)return;throw $e;}throw new RuntimeException('Expected '.$class);}
foreach(['lsm-binary','lsm-group'] as $engine)foreach(['memory','local'] as $backend){
    $store=$backend==='memory'?new MemoryStore():new LocalStore($argv[1].'/'.$engine);$db=openDatabase($engine,$store,8);$a=new Connection($db);$b=new Connection($db);
    $a->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, code TEXT UNIQUE, n INTEGER)');
    $a->execute('CREATE INDEX ix ON t(n,code)');$a->execute("INSERT INTO t VALUES(1,'one',1),(5,'five',5),(10,'ten',10)");
    ok($a->query('SELECT id FROM t WHERE n=5 AND code=\'five\'')->plan==='SEARCH UNIQUE INDEX sqlite_autoindex_t_1','unique beats compound plan');
    ok($a->query('SELECT id FROM t WHERE n=5')->rows===[[5]],'prefix plan');
    ok($a->query('SELECT id FROM t WHERE id BETWEEN 1 AND 5')->plan==='SEARCH INTEGER PRIMARY KEY RANGE','range plan');
    foreach(['id IN (1,5,7)'=>['SEARCH INTEGER PRIMARY KEY',[[1],[5]]],'n IN (10,1)'=>['SEARCH INDEX ix',[[1],[10]]],
        "code IN ('ten','one')"=>['SEARCH UNIQUE INDEX sqlite_autoindex_t_1',[[1],[10]]],"n=5 OR code='ten' OR id=1"=>['MULTI-INDEX OR',[[1],[5],[10]]],
        "id=1 OR code LIKE 'f%'"=>['SCAN',[[1],[5]]]] as $where=>[$plan,$rows]){
        $r=$a->query("SELECT id FROM t WHERE $where");ok($r->plan===$plan&&$r->rows===$rows,"plan and rows of $where: {$r->plan}");
    }
    ok($a->query('SELECT max(id) FROM t')->plan==='SCAN + MAX ROWID'&&$a->query('SELECT min(id) FROM t WHERE n>1')->rows===[[5]],'min/max rowid');
    // A row another connection adds where a lookup found none is a phantom, whichever lookup it was.
    foreach(['n IN (98,99)'=>"INSERT INTO t VALUES(20,'p1',99)","n=97 OR id=21"=>"INSERT INTO t VALUES(21,'p2',96)",
        'id IN (22,23)'=>"INSERT INTO t VALUES(23,'p3',1)"] as $where=>$insert){
        $a->beginTransaction();ok($a->query("SELECT id FROM t WHERE $where")->rows===[],"empty $where");$b->execute($insert);
        $a->execute('UPDATE t SET n=1 WHERE id=1');reject(fn()=>$a->commit(),Conflict::class);
    }
    $a->beginTransaction();$a->query('SELECT max(id) FROM t');$b->execute("INSERT INTO t VALUES(24,'p4',1)");$a->execute('UPDATE t SET n=1 WHERE id=1');reject(fn()=>$a->commit(),Conflict::class);
    $a->execute('DELETE FROM t WHERE id>=20');
    $a->beginTransaction();$b->beginTransaction();$a->execute("INSERT INTO t VALUES(2,'same',2)");$b->execute("INSERT INTO t VALUES(3,'same',3)");$a->commit();reject(fn()=>$b->commit(),Conflict::class);
    ok($a->query("SELECT id FROM t WHERE code='same'")->rows===[[2]],'unique race');
    $a->beginTransaction();$a->query('SELECT id FROM t WHERE id BETWEEN 3 AND 4 LIMIT 1');$b->execute("INSERT INTO t VALUES(3,'three',3)");$a->execute('UPDATE t SET n=100 WHERE id=10');reject(fn()=>$a->commit(),Conflict::class);
    $a->beginTransaction();$a->query('SELECT id FROM t WHERE id BETWEEN 1 AND 4 LIMIT 1');$b->execute('UPDATE t SET n=100 WHERE id=5');$a->execute('UPDATE t SET n=200 WHERE id=10');$a->commit(); // independent outside range
    $a->beginTransaction();$a->query('SELECT id FROM t WHERE n=99');$b->execute('UPDATE t SET n=99 WHERE id=5');$a->execute('UPDATE t SET n=201 WHERE id=10');reject(fn()=>$a->commit(),Conflict::class);
    $a->beginTransaction();$a->query('SELECT id FROM t WHERE n=99');$b->execute('DELETE FROM t WHERE id=5');$a->execute('UPDATE t SET n=201 WHERE id=10');reject(fn()=>$a->commit(),Conflict::class);
    $a->beginTransaction();$a->execute('UPDATE t SET n=202 WHERE id=10');reject(fn()=>$a->execute("INSERT INTO t VALUES(6,'new',6),(7,'same',7)"),SqlError::class);ok($a->query("SELECT id FROM t WHERE code='new'")->rows===[],'index undo');$a->commit();
    $a->execute('DELETE FROM t WHERE id=10');$a->execute("INSERT INTO t(code,n) VALUES('auto',4)");ok($a->lastInsertRowId()===4,'rowid after delete');
    $a->beginTransaction();$a->execute("INSERT INTO t(code,n) VALUES('auto2',5)");$b->execute("INSERT INTO t VALUES(100,'high',100)");reject(fn()=>$a->commit(),Conflict::class);
    $a->execute("INSERT INTO t(code,n) VALUES('auto3',5)");ok($a->lastInsertRowId()===101,'rowid after retry');
    $db->compact();$backup=new MemoryStore();$db->backup($backup,$backup);$copy=new Connection(openDatabase($engine,$backup));
    ok($copy->query("SELECT id FROM t WHERE code='auto3'")->rows===[[101]],'backup indexes');
    reject(fn()=>$copy->execute("INSERT INTO t VALUES(102,'auto3',7)"),SqlError::class);
    if($backend==='local')$db->collect(2);
    ok($a->query("SELECT id FROM t WHERE code='auto3'")->rows===[[101]],'post GC index');
    echo "$engine $backend: index plans, unique race, primary/index phantoms, disjoint range, statement undo, ROWID, compact/backup/GC PASS\n";
}
// Check selective range and reverse seek by counting actual block loads (cold caches).
$store=new MemoryStore();$db=openDatabase('lsm-o1',$store,0);$t=$db->begin();for($i=0;$i<10000;$i++)$t->put(sprintf('k%06d',$i),str_repeat('x',100));$t->commit();
$db=openDatabase('lsm-o1',$store,0);$t=$db->begin();$r=iterator_to_array($t->range('k005000','k005010'));ok(count($r)===10,'range count');$reads=$db->engine->metrics['block_reads'];ok($reads<=2,'range block pruning');$t->rollback();
$db=openDatabase('lsm-o1',$store,0);$t=$db->begin();$r=$t->lastInRange('k000000','k999999');ok($r[0]==='k009999','last');$lastReads=$db->engine->metrics['block_reads'];ok($lastReads<=2,'last seek block pruning');$t->rollback();
echo "10,000 keys: ten-key range $reads block(s), reverse maximum $lastReads block(s) PASS\n";
