<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
// Durable scale regression: bounded batches, deterministic independent oracle.
require __DIR__.'/../../src/GrugletDB.php';
use GrugletDB\{LocalStore,Aes256Gcm,Integrity,Transaction};
use function GrugletDB\openDatabase;
[$script,$dir,$profile,$mode,$size]=$argv;
$n=(int)$size;
if($n<1000 || $n>1000000 || !in_array($profile,['lsm-packed','lsm-o1'],true) || !in_array($mode,['plain','encrypted'],true) || file_exists($dir))throw new InvalidArgumentException('fresh directory, profile, mode, size 1000..1000000 required');
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);}
function footprint(string $dir):array{
 $bytes=0;$objects=0;
 foreach(new FilesystemIterator($dir.'/objects',FilesystemIterator::SKIP_DOTS) as $f){if($f->isFile()){$bytes+=$f->getSize();++$objects;}}
 return ['bytes'=>$bytes,'objects'=>$objects];
}
function keyAt(int $i):string{return sprintf('k%012d',$i);}
function valueAt(int $i,int $epoch):?string{
 if($epoch && $i%10===0)return null;
 return hash('sha256',($epoch && $i%10===1?'updated:':'initial:').$i);
}
function verifyRows($t,int $n,int $epoch):array{
 $actual=hash_init('sha256');$count=0;
 foreach($t->rows() as $k=>$v){hash_update($actual,$k."\0".$v."\n");++$count;}
 $expected=hash_init('sha256');$want=0;
 for($i=0;$i<$n;++$i){$v=valueAt($i,$epoch);if($v===null)continue;hash_update($expected,keyAt($i)."\0".$v."\n");++$want;}
 $digest=hash_final($actual);
 ck($count===$want && $digest===hash_final($expected),'dataset count/digest mismatch');
 return ['rows'=>$count,'sha256'=>$digest];
}
$enc=$mode==='encrypted'?new Aes256Gcm(random_bytes(32)):null;
$s=new LocalStore($dir,encryption:$enc);$d=openDatabase($profile,$s,0);
$times=[];$start=hrtime(true);
for($i=0;$i<$n;$i+=1000){
 $t=$d->begin();
 for($j=$i;$j<min($n,$i+1000);++$j)$t->put(keyAt($j),valueAt($j,0));
 $t->commit();
}
$times['seed_ms']=(hrtime(true)-$start)/1e6;
$seed=$s->createCheckpoint('scale-seed');$initial=footprint($dir);
$start=hrtime(true);
for($i=0;$i<$n;$i+=1000){
 $t=$d->begin();
 for($j=$i;$j<min($n,$i+1000);++$j){
  if($j%10===0)$t->delete(keyAt($j));
  elseif($j%10===1)$t->put(keyAt($j),valueAt($j,1));
 }
 $t->commit();
}
$times['churn_ms']=(hrtime(true)-$start)/1e6;
$before=footprint($dir);
$start=hrtime(true);ck($d->compact(),'compaction did not publish');$times['compact_ms']=(hrtime(true)-$start)/1e6;
$compacted=footprint($dir);
$start=hrtime(true);$pinned=$d->collect(1);$times['pinned_gc_ms']=(hrtime(true)-$start)/1e6;
ck(!$pinned['busy'],'unexpected busy GC');
$old=new Transaction($d,$seed);$historical=verifyRows($old,$n,0);$old->rollback();
$s->deleteCheckpoint('scale-seed');
$start=hrtime(true);$gc=$d->collect(1);$times['gc_ms']=(hrtime(true)-$start)/1e6;
ck(!$gc['busy'] && $gc['deleted']>0,'unpin did not reclaim history');
$after=footprint($dir);ck($after['bytes']<$compacted['bytes'],'history was not reclaimed');
unset($t,$old,$d,$s);
$start=hrtime(true);$s=new LocalStore($dir,encryption:$enc);$d=openDatabase($profile,$s,0);$times['open_ms']=(hrtime(true)-$start)/1e6;
$start=hrtime(true);$t=$d->begin();$final=verifyRows($t,$n,1);$t->rollback();$times['scan_ms']=(hrtime(true)-$start)/1e6;
ck(Integrity::check($d,false)['ok'],'physical integrity');
echo json_encode(['profile'=>$profile,'mode'=>$mode,'seed_rows'=>$n,'historical'=>$historical,'final'=>$final,'initial'=>$initial,'before_compaction'=>$before,'after_compaction'=>$compacted,'after_gc'=>$after,'times'=>$times,'peak_bytes'=>memory_get_peak_usage(true),'verified'=>true],JSON_THROW_ON_ERROR),"\n";
