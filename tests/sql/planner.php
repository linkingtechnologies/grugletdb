<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/GrugletDB.php';
use GrugletDB\{MemoryStore,LocalStore,Aes256Gcm,Conflict};
use GrugletDB\Sql\{Connection,SqlError};
use function GrugletDB\openDatabase;
$n=0;function ck($v,$msg){global $n;if(!$v)throw new RuntimeException($msg);++$n;echo "PASS $msg\n";}
function reject(callable $f,string $class):bool{try{$f();return false;}catch(Throwable $e){if(!$e instanceof $class)throw $e;return true;}}
foreach(['memory','local','encrypted'] as $mode)foreach(['lsm-binary','lsm-packed'] as $engine){
 $store=$mode==='memory'?new MemoryStore():new LocalStore($argv[1].'/'.$mode.'-'.$engine,encryption:$mode==='encrypted'?new Aes256Gcm(str_repeat('q',32)):null);
 $db=openDatabase($engine,$store,0);$a=new Connection($db);$b=new Connection($db);$tag="$mode/$engine";
 $a->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, code TEXT UNIQUE, g INTEGER, h INTEGER, v TEXT)');
 $a->execute('CREATE INDEX ix ON t(g,h)');$a->execute("INSERT INTO t VALUES(-5,'a',1,2,'x'),(0,'b',1,2,'x'),(3,'c',1,2,'z'),(8,NULL,1,2,'a'),(9,NULL,1,2,'b')");
 ck(str_starts_with($a->query("SELECT id FROM t WHERE g=1 AND h=2 AND code='c'")->plan,'SEARCH UNIQUE INDEX'),"$tag unique beats composite prefix");
 ck($a->query("SELECT id FROM t WHERE id>=-100 AND code='c'")->rows===[[3]],"$tag unique beats rowid range");
 ck($a->query("SELECT id FROM t WHERE code IS NULL ORDER BY id")->rows===[[8],[9]],"$tag NULL unique guard excluded");
 ck($a->query('SELECT id FROM t ORDER BY id ASC LIMIT 2 OFFSET 1')->rows===[[0],[3]],"$tag ascending limit offset");
 ck($a->query('SELECT id FROM t ORDER BY id DESC LIMIT 2 OFFSET 1')->rows===[[8],[3]],"$tag descending limit offset");
 ck($a->query('SELECT id AS x FROM t WHERE id BETWEEN -5 AND 8 ORDER BY x DESC LIMIT 2')->rows===[[8],[3]],"$tag rowid range reverse alias");
 ck($a->query('SELECT id FROM t ORDER BY -id LIMIT 2')->rows===[[9],[8]],"$tag expression sort fallback");
 ck($a->query('SELECT DISTINCT v FROM t ORDER BY id DESC')->plan==='SCAN',"$tag distinct sort fallback");
 ck($a->query('SELECT id FROM t WHERE g=1 AND h=2 ORDER BY id DESC LIMIT 2')->rows===[[9],[8]],"$tag secondary index sort fallback");
 $head=$store->head();$plan=$a->query('EXPLAIN QUERY PLAN SELECT id FROM t WHERE rowid=?',[3]);ck($plan->rows===[[0,0,0,'SEARCH INTEGER PRIMARY KEY']]&&$store->head()===$head,"$tag SQLite eqp-2.4.1 adapted read-only");
 ck(count($a->query('EXPLAIN QUERY PLAN SELECT id FROM t ORDER BY +id')->rows)===2,"$tag SQLite eqp-1.4 adapted explicit sort");
 ck(count($a->query('EXPLAIN QUERY PLAN SELECT id FROM t ORDER BY id DESC LIMIT 1')->rows)===1,"$tag SQLite eqp-1.3 adapted rowid order");
 ck(reject(fn()=>$a->query('EXPLAIN QUERY PLAN SELECT (SELECT id FROM t)'),SqlError::class),"$tag explain rejects subquery");
 ck(reject(fn()=>$a->query('EXPLAIN QUERY PLAN DELETE FROM t'),SqlError::class),"$tag explain rejects DML");
 $a->beginTransaction();$a->execute('DELETE FROM t WHERE id=9');$a->execute("INSERT INTO t VALUES(11,'e',2,3,'w')");$a->execute('UPDATE t SET id=10 WHERE id=3');
 ck($a->query('SELECT id FROM t ORDER BY id DESC LIMIT 4')->rows===[[11],[10],[8],[0]],"$tag reverse merge tentative writes and tombstones");$a->rollBack();
 ck($a->query('SELECT id FROM t ORDER BY id DESC LIMIT 3')->rows===[[9],[8],[3]],"$tag reverse rollback");
 $a->beginTransaction();$a->query('SELECT id FROM t WHERE id BETWEEN -10 AND 10 ORDER BY id DESC LIMIT 1');$b->execute("INSERT INTO t VALUES(7,'g',1,2,'n')");$a->execute("INSERT INTO t VALUES(20,'out',2,3,'m')");ck(reject(fn()=>$a->commit(),Conflict::class),"$tag reverse LIMIT detects phantom");
 $a->beginTransaction();$a->query("SELECT id FROM t WHERE code='new'");$b->execute("INSERT INTO t VALUES(12,'new',2,3,'m')");$a->execute('UPDATE t SET g=3 WHERE id=0');ck(reject(fn()=>$a->commit(),Conflict::class),"$tag missing unique guard detects phantom");
 $a->beginTransaction();$a->query("SELECT v FROM t WHERE code='new'");$b->execute("UPDATE t SET v='changed' WHERE id=12");$a->execute('UPDATE t SET g=3 WHERE id=0');ck(reject(fn()=>$a->commit(),Conflict::class),"$tag unique guard row update conflict");
 $a->execute('CREATE TABLE p(id INTEGER PRIMARY KEY, g INTEGER)');$a->execute('INSERT INTO p VALUES(1,2),(2,3),(3,NULL)');$a->execute('CREATE TABLE c(id INTEGER PRIMARY KEY,pid INTEGER,g INTEGER)');$a->execute('CREATE INDEX cix ON c(pid,g)');$a->execute('INSERT INTO c VALUES(1,1,2),(2,1,3),(3,2,3),(4,3,NULL)');
 ck($a->query('SELECT p.id,c.id FROM p LEFT JOIN c ON p.id=c.pid AND p.g=c.g WHERE p.id>=1 ORDER BY p.id')->rows===[[1,1],[2,3],[3,null]],"$tag composite LEFT JOIN and NULL");
 ck($a->query('SELECT p.id,c.id FROM p LEFT JOIN c ON p.id=c.pid AND p.g=c.g WHERE c.id=3 ORDER BY p.id')->rows===[[2,3]],"$tag nullable side WHERE residual");
 ck($a->query('SELECT p.id,c.id FROM p JOIN c ON p.id=c.pid AND p.g=c.g WHERE p.id=2 ORDER BY p.id')->rows===[[2,3]],"$tag outer point predicate and compound join");
 ck($a->query('SELECT p.id,c.id FROM p JOIN c ON p.id=c.pid OR p.g=c.g WHERE p.id=1 ORDER BY p.id,c.id')->rows===[[1,1],[1,2]],"$tag OR residual fallback");
 $a->execute('CREATE TABLE u(id INTEGER PRIMARY KEY,a INTEGER,b TEXT)');$a->execute('CREATE UNIQUE INDEX ux ON u(a,b)');$a->execute("INSERT INTO u VALUES(1,1,'x'),(2,1,'y'),(3,1,NULL),(4,1,NULL)");
 ck(str_starts_with($a->query("SELECT id FROM u WHERE a=1 AND b='x'")->plan,'SEARCH UNIQUE INDEX ux'),"$tag composite unique full equality");
 ck($a->query('SELECT id FROM u WHERE a=1 ORDER BY id')->rows===[[1],[2],[3],[4]],"$tag composite unique partial prefix");
 ck($a->query('SELECT id FROM u WHERE a=1 AND b IS NULL ORDER BY id')->rows===[[3],[4]],"$tag nullable composite guard fallback");
 $a->execute("UPDATE u SET b='z' WHERE a=1 AND b='x'");ck($a->query("SELECT id FROM u WHERE a=1 AND b='z'")->rows===[[1]],"$tag unique guard DML");
 ck($a->query('EXPLAIN QUERY PLAN SELECT replace(?,?,?)',[str_repeat('a',1024),'a',str_repeat('b',17000)])->rows===[[0,0,0,'CONSTANT']],"$tag explain does not evaluate projection");
 $db->compact();ck($a->query('SELECT id FROM t ORDER BY id DESC LIMIT 1')->rows===[[12]],"$tag post-compaction reverse");
}
echo "$n/$n PASS\n";
