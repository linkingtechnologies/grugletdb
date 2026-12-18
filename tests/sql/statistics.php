<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/GrugletDB.php';
use GrugletDB\{MemoryStore,LocalStore,Aes256Gcm,Conflict,Codec,Integrity};use GrugletDB\Sql\Connection;use function GrugletDB\openDatabase;
$n=0;function ck($v,$msg){global $n;if(!$v)throw new RuntimeException($msg);++$n;echo "PASS $msg\n";}
foreach(['memory','local','encrypted'] as $mode)foreach(['lsm-binary','lsm-packed'] as $engine){
 $tag="$mode/$engine";$store=$mode==='memory'?new MemoryStore():new LocalStore($argv[1].'/'.$mode.'-'.$engine,encryption:$mode==='encrypted'?new Aes256Gcm(str_repeat('q',32)):null);$db=openDatabase($engine,$store,0);$a=new Connection($db);$b=new Connection($db);
 $a->execute('CREATE TABLE t(id INTEGER PRIMARY KEY,a INTEGER,b INTEGER,c INTEGER,v TEXT)');$a->execute('CREATE INDEX ab ON t(a,b)');$a->execute('CREATE INDEX cx ON t(c)');$q='SELECT id FROM t WHERE a=1 AND b=1 AND c=42 ORDER BY id';
 $a->execute('ANALYZE t');ck($a->query($q)->rows===[],"$tag empty ANALYZE");
 $args=[];for($i=1;$i<=100;$i++)array_push($args,$i,1,1,$i,'v'.($i%4));$a->execute('INSERT INTO t VALUES '.implode(',',array_fill(0,100,'(?,?,?,?,?)')),$args);
 $a->execute('BEGIN');$a->execute('ANALYZE t');ck(str_starts_with($a->query($q)->plan,'SEARCH INDEX cx'),"$tag selective index");$a->execute('ROLLBACK');
 $a->execute('ANALYZE t');$r=$a->query($q);ck($r->rows===[[42]]&&str_starts_with($r->plan,'SEARCH INDEX cx'),"$tag analyzed result");
 $tx=$db->begin();$s=Codec::decode($tx->get('sql:s:'.bin2hex('t')));$tx->rollback();$stats=$s['planner_stats'];$idx=array_column($s['indexes'],'id','name');ck($stats['rows']===100&&$stats['indexes'][$idx['ab']]['mean']===[100,100]&&$stats['indexes'][$idx['cx']]['mean']===[1],"$tag exact prefix counts");
 ck($a->query('SELECT id FROM t WHERE a=1 AND b=1')->plan==='SCAN',"$tag scan cheaper");
 ck($a->query('SELECT id FROM t WHERE id=42 AND a=1')->plan==='SEARCH INTEGER PRIMARY KEY',"$tag rowid priority");
 $head=$store->head();$r=$a->query('EXPLAIN QUERY PLAN '.$q);ck($store->head()===$head&&str_contains($r->rows[0][3],'cx'),"$tag explain read-only");
 $a->execute('BEGIN');$a->execute('UPDATE t SET c=42 WHERE id=43');$a->execute('ANALYZE t');ck($a->query($q)->rows===[[42],[43]],"$tag analyze tentative rows");$a->execute('ROLLBACK');ck($a->query($q)->rows===[[42]],"$tag rollback");
 $a->execute('UPDATE t SET c=42 WHERE id=43');ck($a->query($q)->rows===[[42],[43]],"$tag stale statistics safe");
 $a->execute('BEGIN');$a->execute('ANALYZE t');$b->execute('INSERT INTO t VALUES(101,1,1,42,\'v\')');try{$a->execute('COMMIT');$conflict=false;}catch(Conflict){$conflict=true;}ck($conflict,"$tag ANALYZE phantom conflict");
 $a->execute('DROP INDEX cx');ck($a->query($q)->rows===[[42],[43],[101]],"$tag dropped index safe");
 $a->execute('CREATE INDEX cx ON t(c)');ck(str_starts_with($a->query($q)->plan,'SEARCH INDEX cx'),"$tag DDL drops stats; O1 samples counts instead");$a->execute('ANALYZE t');
 $all=$a->query('SELECT id,v FROM t ORDER BY v DESC,id ASC')->rows;ck($a->query('SELECT id,v FROM t ORDER BY v DESC,id ASC LIMIT 7 OFFSET 3')->rows===array_slice($all,3,7),"$tag top-N vs full sort");
 ck(str_contains($a->query('EXPLAIN QUERY PLAN SELECT id FROM t ORDER BY v LIMIT 2')->rows[1][3],'TOP-N'),"$tag explain top-N");
 ck($a->query('SELECT id FROM t ORDER BY v LIMIT 0')->rows===[],"$tag LIMIT zero");
 $all=$a->query('SELECT id FROM t ORDER BY v')->rows;ck($a->query('SELECT id FROM t ORDER BY v LIMIT 10 OFFSET 4')->rows===array_slice($all,4,10),"$tag stable ties");
 $a->execute('BEGIN');$a->query('SELECT id FROM t ORDER BY v LIMIT 2');$b->execute('INSERT INTO t VALUES(102,1,1,200,\'a\')');$a->execute('UPDATE t SET v=\'x\' WHERE id=42');try{$a->execute('COMMIT');$conflict=false;}catch(Conflict){$conflict=true;}ck($conflict,"$tag top-N OCC phantom");
 $db->compact();$a=new Connection(openDatabase($engine,$store,0));ck($a->query($q)->rows===[[42],[43],[101]],"$tag after compaction and reopen");
 // Historical SQLite analyze-3.1/3.2: prefix mean cardinalities on 2 and 4 rows.
 $a->execute('CREATE TABLE z(a INTEGER,b INTEGER)');$a->execute('CREATE INDEX za ON z(a)');$a->execute('CREATE INDEX zb ON z(b)');$a->execute('CREATE INDEX zab ON z(a,b)');$a->execute('INSERT INTO z VALUES(1,2),(1,3)');
 foreach([2,4] as $count){if($count===4)$a->execute('INSERT INTO z VALUES(1,4),(1,5)');$a->execute('ANALYZE z');$tx=$db->begin();$z=Codec::decode($tx->get('sql:s:'.bin2hex('z')));$tx->rollback();$m=[];foreach($z['indexes'] as $i)$m[$i['name']]=$z['planner_stats']['indexes'][$i['id']]['mean'];ck($m===['za'=>[$count],'zb'=>[1],'zab'=>[$count,1]],"$tag SQLite analyze-3.".($count===2?1:2)." adapted");}
}
$a=new Connection(openDatabase('lsm-o1',new MemoryStore(),0));$a->execute('CREATE TABLE budget(id INTEGER PRIMARY KEY,v TEXT)');$a->execute("INSERT INTO budget VALUES(1,'d'),(2,'c'),(3,'b'),(4,'a')");
$large=str_repeat('x',10000000);ck($a->query('SELECT ? FROM budget ORDER BY v LIMIT 1',[$large])->rows===[[$large]],'top-N bounds retained projection memory');
try{$a->query('SELECT ? FROM budget ORDER BY v',[$large]);$reject=false;}catch(\GrugletDB\Sql\SqlError){$reject=true;}ck($reject,'unbounded sort still enforces materialization budget');
echo "$n/$n PASS\n";
