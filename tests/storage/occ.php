<?php
declare(strict_types=1);
require __DIR__.'/../../src/Sql.php';
use GrugletDB\{MemoryStore,LocalStore,Conflict,Aes256Gcm};use function GrugletDB\openDatabase;
function test(bool $x,string $s){if(!$x)throw new RuntimeException($s);echo "PASS $s\n";}
function reject(callable $f,string $s){try{$f();}catch(Conflict){test(true,$s);return;}throw new RuntimeException('Unexpected commit '.$s);}
$dir=$argv[1]??throw new InvalidArgumentException('Temporary directory required');
foreach(['memory','binary','group','encrypted'] as $mode){$s=match($mode){'memory'=>new MemoryStore(),'encrypted'=>new LocalStore($dir.'/'.$mode,encryption:new Aes256Gcm(random_bytes(32))),default=>new LocalStore($dir.'/'.$mode)};$d=openDatabase($mode==='binary'?'lsm-binary':'lsm-group',$s,0);
 $t=$d->begin();$t->put('a','1');$t->put('b','1');$t->commit();
 // Invariant: at least one of two doctors remains on call. Each transaction
 // sees both on call, then tries to take a different doctor off call.
 $a=$d->begin();$b=$d->begin();test($a->get('a')==='1'&&$a->get('b')==='1'&&$b->get('a')==='1'&&$b->get('b')==='1',"$mode shared snapshot");$a->put('a','0');$b->put('b','0');$a->commit();reject(fn()=>$b->commit(),"$mode write skew rejected");$t=$d->begin();test((int)$t->get('a')+(int)$t->get('b')===1,"$mode invariant preserved");$t->rollback();
 // Both transactions see an empty range, then write different keys inside it.
 $a=$d->begin();$b=$d->begin();iterator_to_array($a->range('slot:','slot;'));iterator_to_array($b->range('slot:','slot;'));$a->put('slot:a','1');$b->put('slot:b','1');$a->commit();reject(fn()=>$b->commit(),"$mode phantom write skew rejected");
}
