<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
// Adapted HC-tree hct_conflict2.test 2.0-2.3, 3.0-3.3, 5.0-5.1, 6.0-6.4 and 6.5-6.8.
// Partial index replaced by full composite index; explicit ORDER BY; no Tcl runtime.
require __DIR__.'/../../src/Integrity.php';
use GrugletDB\{MemoryStore,LocalStore,Aes256Gcm,Conflict,Integrity};use function GrugletDB\{openSql,openDatabase};
$n=0;function ck($v,$msg){global $n;if(!$v)throw new RuntimeException($msg);echo "PASS $msg\n";$n++;}
function reject($db,$msg){try{$db->commit();}catch(Conflict){ck(true,$msg);return;}throw new RuntimeException('Unexpected commit '.$msg);}
foreach(['memory','plain','encrypted'] as $mode){
 $s=match($mode){'memory'=>new MemoryStore(),'plain'=>new LocalStore($argv[1].'/plain'),default=>new LocalStore($argv[1].'/encrypted',encryption:new Aes256Gcm(random_bytes(32)))};
 $a=openSql($s,'lsm-o1',0);$b=openSql($s,'lsm-o1',0);$a->execute('CREATE TABLE t1(a INTEGER PRIMARY KEY, b TEXT)');$a->execute("INSERT INTO t1 VALUES(1,'i'),(2,'ii'),(3,'iii')");
 $b->beginTransaction();$b->execute('UPDATE t1 SET b=a+1');$a->execute('DELETE FROM t1 WHERE a=2');reject($b,"$mode stale table update/delete");ck($a->query('SELECT * FROM t1 ORDER BY a')->rows===[[1,'i'],[3,'iii']],"$mode atomic multirow rollback");
 $a->execute("INSERT INTO t1 VALUES(2,'ii')");$a->beginTransaction();$a->execute("INSERT INTO t1 VALUES(5,'v')");$a->rollback();$b->execute("INSERT INTO t1 VALUES(4,'iv')");ck($a->query('SELECT * FROM t1 ORDER BY a')->rows===[[1,'i'],[2,'ii'],[3,'iii'],[4,'iv']],"$mode rollback then other writer");
 $a->execute('DELETE FROM t1');$a->execute("INSERT INTO t1 VALUES(5,'five'),(10,'ten'),(15,'fifteen'),(20,'twenty')");$a->beginTransaction();$a->execute("UPDATE t1 SET b='fifteen+' WHERE a=15");$b->execute("UPDATE t1 SET b='' WHERE a=15");$b->execute('DELETE FROM t1 WHERE a=15');reject($a,"$mode update then concurrent delete");
 $a->execute('CREATE TABLE jobs(jobID INTEGER PRIMARY KEY,parentJobID INTEGER NOT NULL DEFAULT 0,state TEXT NOT NULL)');$a->execute('CREATE INDEX jobs_idx ON jobs(parentJobID,state)');
 foreach([[6,8],[860,900]] as [$x,$y]){
  $a->execute('DELETE FROM jobs');$a->execute("INSERT INTO jobs VALUES(1,0,'QUEUED'),(2,1,'QUEUED'),(3,1,'QUEUED'),(4,1,'QUEUED'),(5,0,'QUEUED'),(?,5,'QUEUED'),(7,5,'FINISHED'),(?,5,'QUEUED'),(9,0,'QUEUED'),(10,9,'QUEUED'),(11,9,'QUEUED'),(12,9,'QUEUED')",[$x,$y]);
  $q="SELECT jobId FROM jobs WHERE parentJobID!=0 AND parentJobID=5 AND state IN ('QUEUED','RUNQUEUED','RUNNING','PAUSED') ORDER BY jobId LIMIT 1";
  $a->beginTransaction();$a->execute("UPDATE jobs SET state='FINISHED' WHERE jobId=?",[$x]);ck($a->query($q)->rows===[[$y]],"$mode predicate A $x");
  $b->beginTransaction();$b->execute("UPDATE jobs SET state='FINISHED' WHERE jobId=?",[$y]);ck($b->query($q)->rows===[[$x]],"$mode predicate B $x");$a->commit();reject($b,"$mode write skew prevented $x");ck($a->query($q)->rows===[[$y]],"$mode final predicate $x");
 }
 ck(Integrity::check(openDatabase('lsm-o1',$s,0))['ok'],"$mode integrity");
}echo "TOTAL $n PASS\n";
