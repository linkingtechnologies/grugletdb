<?php
declare(strict_types=1);
require __DIR__.'/../../src/Integrity.php';
use GrugletDB\{LocalStore,MemoryStore,BinaryLsm,CompactionPolicy,Integrity,StorageError,UnknownCommit,Transaction};
use function GrugletDB\openDatabase;
function ok(bool $test,string $why):void {if(!$test)throw new RuntimeException($why);}
function snapshot($db):array {$t=$db->begin();try{return iterator_to_array($t->rows());}finally{$t->rollback();}}
function write($db,array $v):void {$t=$db->begin();foreach($v as $k=>$x){if($x===null)$t->delete((string)$k);else $t->put((string)$k,$x);}$t->commit();}
$counts=fn($n)=>array_map(fn($v)=>['count'=>$v],$n);
ok(CompactionPolicy::select($counts([2,2,1,3,200]))===[0,4],'similar newest');
ok(CompactionPolicy::select($counts([100,1,1,1,1,100]))===[0,5],'donor asymmetric ratio');
ok(CompactionPolicy::candidates($counts(array_fill(0,40,1)),0)===32,'limit');
ok(CompactionPolicy::select($counts([1,100,10000]))===[0,3],'fallback');
echo "4 policy cases PASS\n";
foreach([false,true] as $encrypted){
 $dir=$argv[1].'/'.(int)$encrypted;$key=$encrypted?new GrugletDB\Aes256Gcm(random_bytes(32)):null;
 $store=new LocalStore($dir,encryption:$key);$db=openDatabase('lsm-o1',$store,0);
 $seed=[];for($i=0;$i<500;$i++)$seed[sprintf('k%04d',$i)]='base';write($db,$seed);
 $old=$db->begin();write($db,['k0001'=>'x','new'=>'n']);write($db,['k0001'=>null]);write($db,['k0002'=>'b']);write($db,['k0003'=>null]);
 $before=snapshot($db);$state=$db->state($store->head());$base=$state['runs'][count($state['runs'])-1];
 ok($db->compact(2,true),'small threshold full');ok(snapshot($db)===$before,'full merge equality');
 // Build enough small runs for a selective merge, including tombstones.
 for($i=0;$i<7;$i++)write($db,['k'.sprintf('%04d',10+$i)=>($i%2===0?null:'changed')]);
 $before=snapshot($db);$state=$db->state($store->head());$base=$state['runs'][count($state['runs'])-1];
 ok($db->compact(8,true),'tiered merge');$after=$db->state($store->head());
 ok(count($after['runs'])<count($state['runs'])&&end($after['runs'])===$base,'large base preserved');
 ok(snapshot($db)===$before,'partial merge retains tombstones');ok($old->get('k0001')==='base','historical snapshot');$old->rollback();
 ok($db->engine->verifyState($after)['tombstones']>0,'physical tombstones');
 ok($db->compact(),'manual full merge');ok(snapshot($db)===$before,'full merge result');
 ok($db->engine->verifyState($db->state($store->head()))['tombstones']===0,'full purge');
 $db->collect(1);ok(snapshot($db)===$before,'post-GC result');
 // New group barrier failpoints: before/after object-directory fsync,
 // neither may advance HEAD, and failures must never return success.
 foreach(['before_object_batch_sync','after_object_batch_sync'] as $stage){
  $head=$store->head();$fault=new LocalStore($dir,true,static function($at)use($stage){if($at===$stage)throw new StorageError('injected '.$at);},$key);
  $fdb=openDatabase('lsm-o1',$fault,0);$t=$fdb->begin();$t->put('fault','bad');
  try{$t->commit();throw new LogicException('Expected unknown');}catch(UnknownCommit $e){ok($e->transactionId===$t->id,'transaction id');}
  ok($store->head()===$head&&$db->committed($t->id)!==true&&$db->begin()->get('fault')===null,'unpublished failure');
  write($db,['recovered'=>'yes']);ok($db->begin()->get('recovered')==='yes','subsequent commit');
 }
 echo ($encrypted?'encrypted':'plain')." partial compaction, tombstones, snapshots, GC, two injected barrier failures PASS\n";
}
// Randomized regression for automatic tiered compaction, including ranges and
// reverse scans. Seed fixed; compare every visible record with independent map.
foreach(['memory','local'] as $mode){
 $s=$mode==='memory'?new MemoryStore():new LocalStore($argv[1].'/random');$d=openDatabase('lsm-o1',$s,8);$expected=[];mt_srand(921);
 for($i=0;$i<240;$i++){
  $updates=[];for($j=0;$j<4;$j++){$k=sprintf('k%03d',mt_rand(0,79));$updates[$k]=mt_rand(0,3)===0?null:(string)mt_rand(0,999);}
  write($d,$updates);foreach($updates as $k=>$v){if($v===null)unset($expected[$k]);else $expected[$k]=$v;}ksort($expected,SORT_STRING);
  ok(snapshot($d)===$expected,"random scan $mode $i");
  $t=$d->begin();$state=$d->state($t->snapshot);$r=iterator_to_array($d->engine->range($state,'k020','k060',true));$want=array_filter($expected,fn($k)=>$k>='k020'&&$k<'k060',ARRAY_FILTER_USE_KEY);ok($r===array_reverse($want,true),"random reverse $mode $i");
  $t->rollback();
  if($i%40===0){$d->engine->verifyState($state);if($s instanceof LocalStore)$d->collect(4);}
 }
 echo "$mode 240 randomized transactions, forward/reverse range verification PASS\n";
}

// A multi-block compaction stages output outside the commit lock and uses
// one directory barrier for the merged blocks before publication.
foreach ([false,true] as $encrypted) {
 $dir=$argv[1].'/staged-'.(int)$encrypted;
 $cipher=$encrypted?new GrugletDB\Aes256Gcm(random_bytes(32)):null;
 $stages=[];
 $faultStage=null;
 $store=new LocalStore($dir,encryption:$cipher,failpoint:static function($stage)use(&$stages,&$faultStage){
  $stages[]=$stage;
  if($stage===$faultStage)throw new StorageError('injected '.$stage);
 });
 $engine=new BinaryLsm($store,blockSize:1024);
 $db=new GrugletDB\Database($store,$store,$engine,0);
 for($r=0;$r<4;$r++){
  $updates=[];
  for($i=0;$i<30;$i++)$updates[sprintf('k%04d',$i*4+$r)]=str_repeat(chr(65+$r),160);
  write($db,$updates);
 }
 $before=snapshot($db);$head=$store->head();$old=$db->begin();
 foreach(['before_object_batch_sync','after_object_batch_sync'] as $faultStage){
  try{$db->compact();throw new LogicException('Expected stage failure');}
  catch(StorageError $e){ok($e->getMessage()==='injected '.$faultStage,'stage error');}
  ok($store->head()===$head && snapshot($db)===$before,'failed stage never publishes');
 }
 $faultStage=null;$stages=[];$metrics=$store->syncMetrics;
 ok($db->compact(),'staged merge');
 ok(snapshot($db)===$before && iterator_to_array($old->rows())===$before,'staged merge snapshots');
 $old->rollback();
 ok(count(array_filter($stages,fn($x)=>$x==='after_object_batch_sync'))===2,'output and manifest batches');
 if(PHP_OS_FAMILY!=='Windows')ok($store->syncMetrics['directory_syncs']-$metrics['directory_syncs']===3,'two object barriers plus HEAD');
 ok(Integrity::check($db,false)['ok'],'staged integrity');
 $db->collect(1);
 ok(snapshot($db)===$before,'staged post GC');
 echo "PASS staged compaction encrypted=".(int)$encrypted."\n";
}
