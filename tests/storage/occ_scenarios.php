<?php declare(strict_types=1);
// Adapted test scenarios from HC-tree test/hct_conflict1.test, 1.integer.1.0-1.8.
// Original query text preserved; Tcl harness replaced with two GrugletDB connections.
// Public-domain notice in preserved original. No HC-tree runtime code incorporated.
require __DIR__.'/../../src/Integrity.php';
use GrugletDB\{MemoryStore,LocalStore,Aes256Gcm,Conflict};use function GrugletDB\openSql;
$n=0;function ck($ok,$msg){global $n;if(!$ok)throw new RuntimeException($msg);echo "PASS $msg\n";$n++;}
function conflict($a,$label){try{$a->commit();}catch(Conflict){ck(true,$label);return;}throw new RuntimeException('Unexpected commit');}
foreach(['memory','plain','encrypted'] as $mode){$s=match($mode){'memory'=>new MemoryStore(),'plain'=>new LocalStore($argv[1].'/plain'),default=>new LocalStore($argv[1].'/encrypted',encryption:new Aes256Gcm(random_bytes(32)))};
 $a=openSql($s,'lsm-o1',0);$b=openSql($s,'lsm-o1',0);$a->execute('CREATE TABLE x1(i INTEGER PRIMARY KEY, j)');foreach([['one',1],['two',2],['three',3],['four',4]] as [$v,$id])$a->execute('INSERT INTO x1 VALUES(?,?)',[$id,$v]);
 $a->beginTransaction();$a->execute("UPDATE x1 SET j='iii' WHERE i=3");$b->execute("UPDATE x1 SET j='THREE' WHERE i=3");conflict($a,"$mode HC-tree stale update");
 $a->beginTransaction();$a->execute("UPDATE x1 SET j='ii' WHERE i=2");$a->execute("UPDATE x1 SET j='iii' WHERE i=3");$b->execute('DELETE FROM x1 WHERE i=3');conflict($a,"$mode HC-tree stale delete");
 foreach([$a,$b] as $c){ck($c->query('SELECT * FROM x1 ORDER BY i')->rows===[[1,'one'],[2,'two'],[4,'four']],"$mode HC-tree atomic rollback");ck($c->query('SELECT * FROM x1 ORDER BY 1 DESC')->rows===[[4,'four'],[2,'two'],[1,'one']],"$mode HC-tree reverse order");}
}echo "TOTAL $n PASS\n";
