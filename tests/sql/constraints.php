<?php
declare(strict_types=1);
require __DIR__.'/../../src/Integrity.php';
use GrugletDB\{Integrity,MemoryStore,LocalStore,Codec,StorageError,Aes256Gcm,Conflict};
use GrugletDB\Sql\{SqlError,Values};
use function GrugletDB\{openDatabase,openSql};
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);echo "PASS $label\n";}
function reject(callable $f,string $type,string $label):void{try{$f();}catch(Throwable $e){if(!$e instanceof $type)throw $e;ck(true,$label);return;}throw new RuntimeException('Unexpected acceptance '.$label);}
$dir=$argv[1];
foreach(['memory','plain','encrypted'] as $mode){$s=match($mode){'memory'=>new MemoryStore(),'plain'=>new LocalStore($dir.'/plain'),default=>new LocalStore($dir.'/encrypted',encryption:new Aes256Gcm(random_bytes(32)))};
 $a=openSql($s,'lsm-o1',0);$b=openSql($s,'lsm-o1',0);$kv=openDatabase('lsm-o1',$s,0);
 $a->execute('CREATE TABLE p(id INTEGER PRIMARY KEY)');$a->execute('CREATE TABLE c(id INTEGER PRIMARY KEY, pid INTEGER REFERENCES p(id), n INTEGER CHECK(n>=0), u TEXT UNIQUE)');$a->execute('INSERT INTO p VALUES(1),(2)');
 $a->beginTransaction();$b->beginTransaction();$a->execute("INSERT INTO c VALUES(1,1,1,'x')");$b->execute('DELETE FROM p WHERE id=1');$a->commit();reject(fn()=>$b->commit(),Conflict::class,"$mode child first / parent delete conflict");
 $a->beginTransaction();$b->beginTransaction();$a->execute("INSERT INTO c VALUES(2,2,1,'y')");$b->execute('DELETE FROM p WHERE id=2');$b->commit();reject(fn()=>$a->commit(),Conflict::class,"$mode parent first / child insert conflict");
 $a->beginTransaction();$b->beginTransaction();$a->execute("INSERT INTO c VALUES(3,1,2,'x') ON CONFLICT(u) DO UPDATE SET n=n+excluded.n");$b->execute("INSERT INTO c VALUES(4,1,3,'x') ON CONFLICT(u) DO UPDATE SET n=n+excluded.n");$a->commit();reject(fn()=>$b->commit(),Conflict::class,"$mode UPSERT conflict");
 ck($a->query('SELECT n FROM c WHERE id=1')->rows===[[3]],"$mode no lost upsert");
 $a->beginTransaction();$a->execute('SAVEPOINT s');$a->execute('UPDATE c SET n=4 WHERE id=1');reject(fn()=>$a->execute('UPDATE c SET n=-1'),SqlError::class,"$mode CHECK rejection");$a->execute('ROLLBACK TO s');$a->execute('RELEASE s');$a->commit();ck($a->query('SELECT n FROM c')->rows===[[3]],"$mode rollback");
 reject(fn()=>$a->execute('DROP TABLE p'),SqlError::class,"$mode referenced drop rejected");
 reject(fn()=>$a->execute('CREATE TABLE bad(id INTEGER REFERENCES p(id) ON DELETE SET DEFAULT)'),SqlError::class,"$mode unsupported SET DEFAULT fails closed");
 ck(Integrity::check($kv)['rows']===2,"$mode integrity");$kv->compact();ck(Integrity::check($kv)['rows']===2,"$mode compacted integrity");
 $t=$kv->begin();$all=iterator_to_array($t->rows());$schema=Codec::decode($all['sql:s:'.bin2hex('c')]);$k='sql:r:'.$schema['id'].':8000000000000001';$raw=$all[$k];$r=Values::decodeRow($raw);$r[2]=-1;$t->put($k,Values::encodeRow($r));$t->commit();ck(Integrity::check($kv,false)['ok'],"$mode physical valid despite CHECK corruption");reject(fn()=>Integrity::check($kv),StorageError::class,"$mode logical CHECK corruption detected");
 $t=$kv->begin();$r=Values::decodeRow($raw);$r[1]=999;$t->put($k,Values::encodeRow($r));$t->commit();reject(fn()=>Integrity::check($kv),StorageError::class,"$mode logical FK corruption detected");
}
