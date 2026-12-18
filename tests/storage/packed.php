<?php
declare(strict_types=1);
require __DIR__.'/../../src/DomainMigration.php';require __DIR__.'/../../src/Backup.php';require_once __DIR__.'/../../src/GcmBudget.php';
use GrugletDB\{Aes256Gcm,GcmBudget,LocalStore,MemoryStore,BackupRepository,DomainMigration,Integrity,Codec,StorageError,Conflict,BinaryLsm};
use function GrugletDB\{openDatabase,openSql};
$n=0;function ck($x,$s){global $n;if(!$x)throw new RuntimeException($s);$n++;echo "PASS $s\n";}
function reject(callable $f,string $s){try{$f();}catch(StorageError|Conflict $e){ck(true,$s);return;}throw new RuntimeException('Unexpected acceptance '.$s);}
$d=$argv[1];mkdir($d,0700);umask(0077);
foreach(['plain','encrypted'] as $mode){
 $key=$mode==='encrypted'?new Aes256Gcm(random_bytes(32)):null;
 $local=fn($p)=>new LocalStore($d.'/'.$mode.'/'.$p,encryption:$key);
 $store=$local('source');$db=openDatabase('lsm-o1',$store,0);$s=openSql($store,'lsm-o1',0);$s->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, v TEXT UNIQUE)');
 $s->execute('INSERT INTO t VALUES(1,?)',['legacy']);$old=$store->head();$store->createCheckpoint('old');$repo=new BackupRepository($local('archive'));$repo->capture($db);
 $packed=openDatabase('lsm-o1',$store,0);$s=openSql($store,'lsm-o1',0);$s->beginTransaction();$ins=$s->prepare('INSERT INTO t VALUES(?,?)');for($i=2;$i<=2000;$i++)$ins->execute([$i,'row-'.$i.str_repeat('x',96)]);$s->commit();
 $new=$store->head();$m=Codec::decode($store->get($new));ck($m['format']===4,"$mode v4 manifest");$state=$packed->state($new);$bs=$state['runs'][0]['blocks'];$unique=array_unique(array_column($bs,'id'));ck(count($unique)<count($bs)&&count($bs)>10,"$mode pack fewer objects");
 ck($s->query('SELECT v FROM t WHERE id=1234')->rows===[['row-1234'.str_repeat('x',96)]],"$mode point");ck($s->query('SELECT id FROM t WHERE id>=1995 ORDER BY id DESC')->rows===[[2000],[1999],[1998],[1997],[1996],[1995]],"$mode reverse range");
 $s->execute("UPDATE t SET v='new' WHERE id=1");$m=Codec::decode($store->get($store->head()));ck(is_string($m['state']['run_refs'][0])&&!isset($m['state']['run_entries']),"$mode descriptor by reference");$s->execute('DELETE FROM t WHERE id=2');ck($s->query('SELECT COUNT(*) FROM t')->rows===[[1999]],"$mode tombstone");
 ck(Integrity::check($packed)['rows']===1999,"$mode logical integrity");$repo->capture($packed,true);ck($repo->verify()['snapshots']===4,"$mode mixed history backup");$restore=$local('restore');$repo->restore($restore);ck(Integrity::check(openDatabase('lsm-o1',$restore,0))['rows']===1999,"$mode restore");$historical=$local('historic');$repo->restore($historical,$old);ck(openSql($historical,'lsm-o1')->query('SELECT v FROM t')->rows===[['legacy']],"$mode restore historical");
 $dest=new LocalStore($d.'/'.$mode.'/rekey',encryption:new Aes256Gcm(random_bytes(32)));DomainMigration::copy($packed,$dest);ck(Integrity::check(openDatabase('lsm-o1',$dest,0))['rows']===1999,"$mode rekey packed data");
 // Warm cache then corrupt physical packed object.
 $id=$bs[0]['id'];$file=$d.'/'.$mode.'/source/objects/'.$id;$raw=file_get_contents($file);$bad=$raw;$bad[20]=chr(ord($bad[20])^1);file_put_contents($file,$bad);reject(fn()=>Integrity::check($packed,false),"$mode corruption bypass cache");file_put_contents($file,$raw);
 // Wrong offset with an otherwise valid object ID must fail independently of hashing.
 $head=$store->head();$state=$packed->state($head,true);foreach($state['runs'] as &$run){foreach($run['blocks'] as &$b){if(isset($b['offset'])){$b['offset']++;unset($run['_ref']);break 2;}}unset($b);}unset($b,$run);$badHead=$packed->manifest($head,$state,null);reject(fn()=>Integrity::check($packed,false,$badHead),"$mode invalid block slice");
 $packed->compact();$packed->collect(1);ck(Integrity::check($packed)['rows']===1999,"$mode packed compaction GC");ck($store->get($old)!=='',"$mode pin survives");$store->deleteCheckpoint('old');$packed->collect(1);ck($s->query('SELECT v FROM t WHERE id=1')->rows===[['new']],"$mode after GC");
 // Overwrite a large individual record, which is deliberately kept as a standalone GDB3 object.
 $t=$packed->begin();$t->put('large-test',str_repeat('z',300000));$t->commit();$t=$packed->begin();ck(strlen($t->get('large-test'))===300000,"$mode oversize record");$t->rollback();
}
if(PHP_OS_FAMILY==='Windows'){echo "SKIP GCM budget ledger: POSIX file permissions only\n";}else{
$provider=new Aes256Gcm(random_bytes(32));$path=$d.'/ledger';GcmBudget::initialize($provider,$path,25,200);$g=GcmBudget::openLedger($provider,$path,5,40);
for($i=0;$i<7;$i++)ck($g->open('test',$g->seal('test','12345678'))==='12345678','reserved seal '.$i);
ck($g->status()['calls']===10&&$g->status()['bytes']===80,'reservation charged before use');unset($g);$g=GcmBudget::openLedger($provider,$path,5,40);for($i=0;$i<15;$i++)$g->seal('test','12345678');reject(fn()=>$g->seal('test','12345678'),'abandoned reservation not reclaimed');ck($g->status()['calls']===25&&$g->status()['bytes']===200,'quota not exceeded');
if(function_exists('pcntl_fork')){
 $p=new Aes256Gcm(random_bytes(32));GcmBudget::initialize($p,$d.'/fork',4,32);$g=GcmBudget::openLedger($p,$d.'/fork',4,32);$g->seal('fork','12345678');$pid=pcntl_fork();if($pid===0){try{$g->seal('fork','12345678');exit(2);}catch(StorageError){exit(0);}}pcntl_waitpid($pid,$status);ck(pcntl_wifexited($status)&&pcntl_wexitstatus($status)===0,'fork cannot reuse parent reservation');$g->seal('fork','12345678');ck($g->status()['calls']===4,'parent reserved capacity valid');
}
}
echo "TOTAL $n PASS\n";
