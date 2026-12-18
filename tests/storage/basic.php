<?php
declare(strict_types=1);
require __DIR__.'/../../src/GrugletDB.php';
use GrugletDB\{MemoryStore,LocalStore,Conflict,StorageError};
use function GrugletDB\openDatabase;
function check(bool $c,string $message):void{if(!$c)throw new RuntimeException($message);}
function conflict(callable $f):void{try{$f();throw new RuntimeException('Conflict missing');}catch(Conflict){}}
function run(string $engine,$store):void{
 $db=openDatabase($engine,$store);$t=$db->begin();for($i=0;$i<500;$i++)$t->put(sprintf('%05d',$i),'v'.$i);$t->commit();
 $old=$db->begin();$a=$db->begin();$b=$db->begin();$a->put('a','1');$b->put('b','2');$a->commit();$b->commit();check($old->get('a')===null,'snapshot isolation');$old->rollback();
 $a=$db->begin();$b=$db->begin();$a->put('a','3');$b->put('a','4');$a->commit();conflict(fn()=>$b->commit());
 $a=$db->begin();$b=$db->begin();$a->get('a');$a->put('b','5');$b->put('a','6');$b->commit();conflict(fn()=>$a->commit());
 $a=$db->begin();iterator_to_array($a->rows());$a->put('c','7');$b=$db->begin();$b->put('d','8');$b->commit();conflict(fn()=>$a->commit());
 $t=$db->begin();$t->delete('00000');$t->put('rollback','x');$t->rollback();check($db->begin()->get('00000')==='v0','rollback');
 $t=$db->begin();$t->delete('00000');$t->commit();check($db->begin()->get('00000')===null,'delete');
 $snap=$db->begin();$backup=new MemoryStore();$t=$db->begin();$t->put('after','x');$t->commit();$db->backup($backup,$backup,$snap->snapshot);$restored=openDatabase($engine,$backup);check(iterator_to_array($snap->rows())===iterator_to_array($restored->begin()->rows()),'snapshot backup restore');
 mt_srand(7);$expected=iterator_to_array($db->begin()->rows());for($round=0;$round<20;$round++){ $t=$db->begin();for($i=0;$i<40;$i++){$k='key'.mt_rand(0,200);if(mt_rand(0,3)===0){$t->delete($k);unset($expected[$k]);}else{$v=(string)mt_rand();$t->put($k,$v);$expected[$k]=$v;}}$t->commit();ksort($expected,SORT_STRING);check(iterator_to_array($db->begin()->rows())===$expected,'random differential round '.$round);}
 foreach($expected as $k=>$v)check($db->begin()->get((string)$k)===$v,'point lookup');
 $old=$db->begin();check($db->compact(),'compact');check(iterator_to_array($old->rows())===iterator_to_array($db->begin()->rows()),'compact snapshot');
 echo $engine.' '.get_class($store)." PASS\n";
}
foreach(['lsm-binary','lsm-group','lsm-packed','lsm-o1'] as $e){run($e,new MemoryStore());run($e,new LocalStore($argv[1].'/'.$e));}

// Established stores admit another reader while a shared commit lock is held.
// Recovery of a missing marker must still require the exclusive lock.
foreach ([false,true] as $encrypted) {
 $dir=$argv[1].'/shared-open-'.(int)$encrypted;
 $cipher=$encrypted?new GrugletDB\Aes256Gcm(random_bytes(32)):null;
 $store=new LocalStore($dir,encryption:$cipher);
 $db=openDatabase('lsm-o1',$store);
 $t=$db->begin();$t->put('open-test','one');$t->commit();
 $lock=fopen($dir.'/commit.lock','r+b');
 check($lock!==false && flock($lock,LOCK_SH),'hold shared commit lock');
 try {
  $reopened=new LocalStore($dir,encryption:$cipher,nonBlockingOpen:true);
  check($reopened->head()===$store->head(),'shared initialized open');
  if ($encrypted) {
   try {new LocalStore($dir,encryption:new GrugletDB\Aes256Gcm(random_bytes(32)),nonBlockingOpen:true);throw new RuntimeException('wrong key accepted');}
   catch(StorageError $e){check(str_contains($e->getMessage(),'mode or key mismatch'),'wrong key rejected');}
  }
 } finally {flock($lock,LOCK_UN);fclose($lock);}
 $t=$db->begin();$t->put('open-test','two');$t->commit();
 $t=openDatabase('lsm-o1',$reopened)->begin();
 check($t->get('open-test')==='two','fresh HEAD after shared open');$t->rollback();
 unlink($dir.'/INITIALIZED');
 $lock=fopen($dir.'/commit.lock','r+b');
 check($lock!==false && flock($lock,LOCK_SH),'hold shared lock for recovery');
 try {
  try {new LocalStore($dir,encryption:$cipher,nonBlockingOpen:true);throw new RuntimeException('recovery bypassed exclusive lock');}
  catch(GrugletDB\StorageBusy $e){}
 } finally {flock($lock,LOCK_UN);fclose($lock);}
 $recovered=new LocalStore($dir,encryption:$cipher);
 check($recovered->hasInitializationMarker(),'marker recovered');
 echo "PASS shared initialized open encrypted=".(int)$encrypted."\n";
}

// Coordinated publication batches object directory barriers, not file fsyncs.
// Exercise successful, aborted and reused objects with plain and sealed stores.
foreach ([false,true] as $encrypted) {
 $dir=$argv[1].'/publish-batch-'.(int)$encrypted;
 $cipher=$encrypted?new GrugletDB\Aes256Gcm(random_bytes(32)):null;
 $stages=[];
 $store=new LocalStore($dir,failpoint:static function($stage)use(&$stages){$stages[]=$stage;},encryption:$cipher);
 $db=openDatabase('lsm-o1',$store,0);
 $t=$db->begin();$t->put('seed','v');$t->commit();
 $head=$store->head();
 $stages=[];
 $before=$store->syncMetrics;
 $id=$store->publish(function($current)use($store,$head,$before){
  check($current===$head,'publish current head');
  for($i=0;$i<5;$i++)$store->put('batch-object-'.$i);
  if(PHP_OS_FAMILY!=='Windows')check($store->syncMetrics['directory_syncs']===$before['directory_syncs'],'deferred directory barrier');
  check($store->syncMetrics['file_syncs']===$before['file_syncs']+5,'individual file barriers retained');
  return $current;
 });
 check($id===$head && $store->head()===$head,'unchanged logical head');
 if(PHP_OS_FAMILY!=='Windows')check($store->syncMetrics['directory_syncs']===$before['directory_syncs']+2,'one object barrier plus HEAD barrier');
 check(array_search('after_object_batch_sync',$stages,true)!==false && array_search('after_object_batch_sync',$stages,true)<array_search('before_head_rename',$stages,true),'object barrier before HEAD');
 $orphan=null;
 try {
  $store->publish(function()use($store,&$orphan){$orphan=$store->put('orphan-after-abort');throw new LogicException('abort build');});
  throw new RuntimeException('build unexpectedly succeeded');
 } catch(LogicException $e){check($e->getMessage()==='abort build','original build failure');}
 check($store->head()===$head,'failed build preserves HEAD');
 $before=$store->syncMetrics;
 check($store->put('orphan-after-abort')===$orphan,'orphan reused');
 if(PHP_OS_FAMILY!=='Windows')check($store->syncMetrics['directory_syncs']===$before['directory_syncs']+1,'reuse establishes barrier after abort');
 $t=$db->begin();$t->put('next','v2');$t->commit();
 check($db->begin()->get('next')==='v2','commit after failed build');
 check(GrugletDB\Integrity::check($db,false)['ok'],'batch integrity');
 echo "PASS coordinated directory barriers encrypted=".(int)$encrypted."\n";
}

// A decoded state is reusable only for the exact freshly observed HEAD.
// Exercise both binary profiles, two independent connections and fresh reads.
foreach (['lsm-group','lsm-o1'] as $profile) foreach ([false,true] as $encrypted) {
 $dir=$argv[1].'/state-cache-'.$profile.'-'.(int)$encrypted;
 $cipher=$encrypted?new GrugletDB\Aes256Gcm(random_bytes(32)):null;
 $s=new LocalStore($dir,encryption:$cipher);
 $d=openDatabase($profile,$s,0);
 $t=$d->begin();$t->put('k','one');$t->commit();
 $t=$d->begin();$first=$t->snapshot;check($t->get('k')==='one','initial value');$t->rollback();
 $before=$d->stateMetrics;
 $t=$d->begin();check($t->get('k')==='one','warm state value');$t->rollback();
 check($d->stateMetrics['hits']===$before['hits']+1 && $d->stateMetrics['reads']===$before['reads'],'same HEAD state reused');
 $other=openDatabase($profile,new LocalStore($dir,encryption:$cipher),0);
 $old=$d->begin();$t=$other->begin();$t->put('k','two');$t->commit();
 $t=$d->begin();check($t->snapshot!==$first && $t->get('k')==='two','other writer visible');$t->rollback();
 check($old->get('k')==='one','old snapshot retained');$old->rollback();
 $head=$s->head();$before=$d->stateMetrics;$state=$d->state($head,true);
 check($d->stateMetrics['fresh_reads']===$before['fresh_reads']+1,'fresh state bypass');
 check($d->state($head)===$state && $d->stateMetrics['reads']===$before['reads']+1,'fresh invalidates cached state');
 check(GrugletDB\Integrity::check($d,false)['ok'],'cache integrity');
 echo "PASS local immutable state cache $profile encrypted=".(int)$encrypted."\n";
}
