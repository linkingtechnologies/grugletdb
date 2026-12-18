<?php
declare(strict_types=1);
require __DIR__.'/../../src/Backup.php';require __DIR__.'/../../src/Sql.php';
use GrugletDB\{LocalStore,Aes256Gcm,BackupRepository,StorageError,Conflict,Codec,UnknownCommit,CheckpointRoots};
use function GrugletDB\{openDatabase,openSql};
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);}
function reject(callable $f,string $label):void{try{$f();throw new LogicException('Expected failure: '.$label);}catch(StorageError|Conflict){}}
function pass(string $s):void{echo "PASS $s\n";}
$dir=$argv[1];if(!is_dir($dir))mkdir($dir,0700,true);
foreach([false,true] as $encrypted){
    $root=$dir.'/'.($encrypted?'encrypted':'plain');$enc=$encrypted?new Aes256Gcm(random_bytes(32)):null;
    $local=fn($p)=>new LocalStore($root.'/'.$p,encryption:$enc);
    $src=$local('source');$db=openSql($src,'lsm-o1',0);$kv=openDatabase('lsm-o1',$src,0);
    $db->execute('CREATE TABLE customers(id INTEGER PRIMARY KEY,email TEXT UNIQUE,name TEXT)');
    $db->execute('CREATE INDEX ix ON customers(name)');$secret='SENSITIVE-'.bin2hex(random_bytes(16));
    $db->execute('INSERT INTO customers VALUES(?,?,?)',[1,'one@example.org',$secret]);
    $anchor=$src->createCheckpoint('backup-anchor');$src->createCheckpoint('duplicate','backup-anchor');
    $a=$local('archive');$repo=new BackupRepository($a);$full=$repo->capture($kv);
    ck($full['snapshot']===$anchor&&$full['new_snapshots']===1,'full');ck($repo->verify()['snapshots']===1,'verify');
    reject(fn()=>$repo->capture($kv),'second full');pass(($encrypted?'encrypted':'plain').' full and verify');
    $db->execute('UPDATE customers SET name=? WHERE id=1',['updated']);$middle=$src->head();
    $db->execute('INSERT INTO customers VALUES(?,?,?)',[2,'two@example.org','other']);$later=$src->head();
    $kv->compact();$kv->collect(1);ck($src->get($anchor)!=='','pinned');ck($src->get($middle)!=='','chain protected');
    $inc=$repo->capture($kv,true);ck($inc['new_snapshots']===3&&$inc['reused_objects']>0,'incremental reuse');
    ck($repo->capture($kv,true)['new_snapshots']===0,'idempotent');ck($repo->verify()['snapshots']===4,'archive continuity');pass('pin, compaction, GC, incremental continuity and dedup');
    $entries=$repo->entries();$times=array_column($entries,'time_us','snapshot');
    $r=$local('restore-original');$repo->restore($r,$anchor);ck(openSql($r,'lsm-o1')->query('SELECT id FROM customers WHERE name=?',[$secret])->rows===[[1]],'old index');
    $r=$local('restore-middle');$repo->restore($r,timeUs:$times[$middle]);ck(openSql($r,'lsm-o1')->query('SELECT id,name FROM customers ORDER BY id')->rows===[[1,'updated']],'time restore');
    $r=$local('restore-latest');$repo->restore($r);ck(openSql($r,'lsm-o1')->query('SELECT COUNT(*) FROM customers')->rows===[[2]],'latest');
    reject(fn()=>$repo->restore($local('future'),timeUs:max($times)+1),'outside coverage');reject(fn()=>$repo->restore($r),'nonempty');pass('snapshot, PITR, latest restore and range rejection');
    if($encrypted){reject(fn()=>$repo->restore(new LocalStore($root.'/plain-dest')),'wrong domain');foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS)) as $f){if($f->isFile())ck(!str_contains(file_get_contents($f->getPathname()),$secret),'plaintext sentinel');}pass('encrypted archives and metadata: no sentinel');}
    $src->deleteCheckpoint('backup-anchor');$src->deleteCheckpoint('duplicate');$kv->collect(1);reject(fn()=>$src->get($anchor),'unpinned GC');
    ck($repo->verify()['snapshots']===4,'independent archive');ck($repo->retain(2)===2,'retention');$gc=$repo->collect();ck(!$gc['busy']&&$gc['deleted']>0&&$repo->verify()['snapshots']===2,'archive GC');
    reject(fn()=>$repo->restore($local('pruned'),$anchor),'pruned snapshot');pass('source independence, retention and archive GC');
    // Corrupt an object in a retained manifest. GC must not delete even unrelated objects.
    $m=(new GrugletDB\ManifestMetadata($a))->read($later,'lsm-binary',true);$id=$m['state']['runs'][0]['blocks'][0]['id'];$path=$root.'/archive/objects/'.$id;$original=file_get_contents($path);$orphan=$a->put('unreferenced');file_put_contents($path,'bad');
    reject(fn()=>$repo->verify(),'corruption');reject(fn()=>$repo->collect(),'GC fail closed');ck($a->get($orphan)==='unreferenced','orphan not deleted');file_put_contents($path,$original);pass('corruption detected; GC fail closed');
    // Advance source beyond retained history without a pin; the archive must not claim gap-free PITR.
    $db->execute('UPDATE customers SET name=? WHERE id=1',['v3']);$db->execute('UPDATE customers SET name=? WHERE id=1',['v4']);$kv->collect(1);$old=$a->head();
    reject(fn()=>$repo->capture($kv,true),'history gap');ck($a->head()===$old,'catalog unchanged');pass('history gap rejected atomically');
    // Capture publication error: immutable orphan writes are harmless and old catalog remains valid.
    $fault=new LocalStore($root.'/fault',failpoint:static function($phase){if($phase==='before_head_rename')throw new StorageError('injected');},encryption:$enc);
    reject(fn()=>(new BackupRepository($fault))->capture($kv),'publication failure');ck($fault->head()===null,'unpublished archive');
    $reopened=$local('fault');$retry=new BackupRepository($reopened);$retry->capture($kv);ck($retry->verify()['snapshots']===1,'retry');pass('failed publication, reopen and retry');
}
// Actual port of SlateDB's reference-map deduplication: verify each distinct root read exactly once.
$id=str_repeat('a',64);$b=str_repeat('b',64);$reads=[];$roots=CheckpointRoots::readReferencedManifests($id,[['manifest_id'=>$id],['manifest_id'=>$b],['manifest_id'=>$b]],function($x)use(&$reads){$reads[]=$x;return ['root'=>$x];});ck(count($roots)===2&&$reads===[$id,$b],'donor dedup');pass('SlateDB referenced-manifest dedup port');
// Simulate an existing legacy manifest without a publication timestamp.
$legacy=new LocalStore($dir.'/legacy');$kv=openDatabase('lsm-o1',$legacy,0);$t=$kv->begin();$t->put('legacy','yes');$t->commit();
$old=$legacy->head();$m=Codec::decode($legacy->get($old));unset($m['time_us']);$oldId=$legacy->put(Codec::encode($m));ck($legacy->compareAndSwap($old,$oldId),'legacy fixture');
$repo=new BackupRepository(new LocalStore($dir.'/legacy-archive'));$repo->capture($kv);ck($repo->entries()[0]['time_us']===null,'no synthetic timestamp');
reject(fn()=>$repo->restore(new LocalStore($dir.'/legacy-timed'),timeUs:1),'legacy untimed');$rest=new LocalStore($dir.'/legacy-restored');$repo->restore($rest,$oldId);ck(openDatabase('lsm-o1',$rest)->begin()->get('legacy')==='yes','legacy restore');
$t=$kv->begin();$t->put('legacy','new');$t->commit();$repo->capture($kv,true);ck(count($repo->entries())===2&&is_int($repo->entries()[1]['time_us']),'legacy upgrade');pass('legacy timestamp compatibility and transition');
