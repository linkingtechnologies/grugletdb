<?php
declare(strict_types=1);
require __DIR__.'/../../src/Integrity.php';
use GrugletDB\{Integrity,MemoryStore,LocalStore,Aes256Gcm,Conflict};use GrugletDB\Sql\SqlError;use function GrugletDB\{openDatabase,openSql};
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);echo "PASS $label\n";}
function reject(callable $f,string $type,string $label):void{try{$f();}catch(Throwable $e){if(!$e instanceof $type)throw $e;ck(true,$label);return;}throw new RuntimeException('Unexpected acceptance '.$label);}
foreach(['memory','plain','encrypted'] as $mode){$s=match($mode){'memory'=>new MemoryStore(),'plain'=>new LocalStore($argv[1].'/plain'),default=>new LocalStore($argv[1].'/encrypted',encryption:new Aes256Gcm(random_bytes(32)))};
 $a=openSql($s,'lsm-o1',0);$b=openSql($s,'lsm-o1',0);$kv=openDatabase('lsm-o1',$s,0);
 $a->execute('CREATE TABLE p(id INTEGER PRIMARY KEY)');$a->execute('CREATE TABLE c(id INTEGER PRIMARY KEY,pid INTEGER REFERENCES p(id) ON DELETE CASCADE ON UPDATE CASCADE)');$a->execute('CREATE INDEX ix ON c(pid)');$a->execute('INSERT INTO p VALUES(1),(2),(3),(4)');
 $a->beginTransaction();$b->beginTransaction();$a->execute('INSERT INTO c VALUES(1,1)');$b->execute('INSERT INTO c VALUES(2,2)');$a->commit();$b->commit();ck($a->query('SELECT * FROM c ORDER BY id')->rows===[[1,1],[2,2]],"$mode disjoint child inserts both commit");
 $a->beginTransaction();$b->beginTransaction();$a->execute('DELETE FROM p WHERE id=1');$b->execute('INSERT INTO c VALUES(3,3)');$b->commit();$a->commit();ck($a->query('SELECT * FROM c ORDER BY id')->rows===[[2,2],[3,3]],"$mode unrelated indexed child insertion does not invalidate cascade");
 $a->beginTransaction();$b->beginTransaction();$a->execute('DELETE FROM p WHERE id=2');$b->execute('INSERT INTO c VALUES(4,2)');$b->commit();reject(fn()=>$a->commit(),Conflict::class,"$mode matching phantom aborts cascade");
 $a->beginTransaction();$b->beginTransaction();$a->execute('DELETE FROM p WHERE id=2');$b->execute('INSERT INTO c VALUES(5,2)');$a->commit();reject(fn()=>$b->commit(),Conflict::class,"$mode deleted parent aborts child insert");
 $a->beginTransaction();$b->beginTransaction();$a->execute('ALTER TABLE c ADD COLUMN n INT DEFAULT 9');$b->execute('INSERT INTO c VALUES(6,3)');$b->commit();reject(fn()=>$a->commit(),Conflict::class,"$mode concurrent insert aborts ALTER rewrite");
 $a->beginTransaction();$b->beginTransaction();$a->execute('ALTER TABLE c ADD COLUMN n INT DEFAULT 9');$b->execute('INSERT INTO c VALUES(7,3)');$a->commit();reject(fn()=>$b->commit(),Conflict::class,"$mode ALTER aborts stale writer");
 ck($a->query('SELECT id,n FROM c ORDER BY id')->rows===[[3,9],[6,9]],"$mode ALTER values");
 $a->beginTransaction();$b->beginTransaction();$r=$a->query('SELECT id FROM p WHERE id IN (SELECT pid FROM c)');ck($r->rows===[[3]],"$mode subquery reads snapshot");$a->execute('INSERT INTO p VALUES(9)');$b->execute('INSERT INTO c VALUES(8,4,9)');$b->commit();reject(fn()=>$a->commit(),Conflict::class,"$mode subquery read dependency");
 ck($a->query('SELECT id FROM p WHERE EXISTS (SELECT id FROM c WHERE c.pid=p.id) ORDER BY id')->rows===$a->query('SELECT id FROM p WHERE id IN (SELECT pid FROM c) ORDER BY id')->rows,"$mode correlated query agrees with IN");
 ck(Integrity::check($kv)['ok'],"$mode integrity");
}
