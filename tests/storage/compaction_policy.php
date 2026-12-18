<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require $argv[1];
use GrugletDB\{CompactionPolicy,LocalStore,Aes256Gcm,Conflict,Integrity};
use function GrugletDB\openDatabase;
$dir=$argv[2];$new=method_exists(CompactionPolicy::class,'selectAdaptive');$n=0;
function ck($ok,$msg){global $n;if(!$ok)throw new RuntimeException($msg);$n++;}
if($new){
 // Adapt SlateDB test_consolidation_source_limit_keeps_newest_sources:
 // cap the newest consecutive sources by needed reduction and configured limit.
 $runs=array_map(fn($c)=>['count'=>$c],[1,8,64,512,4096,32768,262144,2097152]);
 foreach([2,3,4,5,8,32] as $limit)ck(CompactionPolicy::selectAdaptive($runs,8,$limit)===[0,min($limit,5)],'source limit');
 ck(CompactionPolicy::selectAdaptive(array_fill(0,8,['count'=>10]),8)===[0,8],'normal tiered first');
 ck(CompactionPolicy::selectAdaptive(array_merge($runs,array_fill(0,8,['count'=>10])),8,4)===[7,4],'later similar group');
 for($i=8;$i<=80;$i++){ $r=array_map(fn($j)=>['count'=>($j%2?100:1)],range(0,$i-1));[$off,$len]=CompactionPolicy::selectAdaptive($r,8);ck($off>=0&&$len>=2&&$len<=32&&$off+$len<=$i,'bounded progress');}
}
$reports=[];
foreach(['plain','encrypted'] as $mode){
 $s=new LocalStore($dir.'/'.$mode,encryption:$mode==='encrypted'?new Aes256Gcm(str_repeat('M',32)):null);$d=openDatabase('lsm-o1',$s,0);$expected=[];
 $t=$d->begin();for($i=0;$i<4000;$i++){$k=sprintf('k%05d',$i);$expected[$k]=str_repeat('a',64);$t->put($k,$expected[$k]);}$t->commit();$seed=$s->head();$s->createCheckpoint('seed');
 // Oldest large run followed by alternating small and large updates; newest is small.
 for($r=0;$r<7;$r++){ $t=$d->begin();$size=$r%2?24:1;for($j=0;$j<$size;$j++){ $k=sprintf('k%05d',$r*50+$j);if($j===0){$t->delete($k);unset($expected[$k]);}else{$t->put($k,'new'.$r);$expected[$k]='new'.$r;}}$t->commit();}
 ksort($expected,SORT_STRING);$before=$d->state($s->head());ck(count($before['runs'])===8,'eight runs');$old=$d->begin();$old->get('k00000');
 $measure=fn()=>array_sum(array_map('filesize',glob($dir.'/'.$mode.'/objects/*')?:[]));$bytesBefore=$measure();
 $start=hrtime(true);ck($d->compact(8,true),'compacted');$ms=(hrtime(true)-$start)/1e6;$bytesAdded=$measure()-$bytesBefore;$after=$d->state($s->head());$want=$new?4:1;ck(count($after['runs'])===$want,'run reduction');
 $t=$d->begin();ck(iterator_to_array($t->rows())===$expected,'exact visible records');$t->rollback();
 ck($old->get('k00000')===null,'old snapshot tombstone');$old->put('unrelated','x');$old->commit();$expected['unrelated']='x';ksort($expected,SORT_STRING);
 ck(Integrity::check($d,false)['ok'],'physical integrity');$s->deleteCheckpoint('seed');$d->collect(1);$t=$d->begin();ck(iterator_to_array($t->rows())===$expected,'post GC rows');$t->rollback();
 $reports[$mode]=['ms'=>$ms,'before_runs'=>count($before['runs']),'after_runs'=>count($after['runs']),'immutable_bytes_added'=>$bytesAdded,'before_records'=>array_sum(array_column($before['runs'],'count')),'metrics'=>$d->compactionMetrics??null,'input_records'=>$new?$d->compactionMetrics['input_records']:array_sum(array_column($before['runs'],'count'))];
 if($new){$called=0;$s->withKeyLocks(['x','y','x'],function()use(&$called){$called++;});ck($called===1,'dedup lock set');
 try{$s->withKeyLocks(['x'],fn()=>$s->withKeyLocks(['y'],fn()=>null));throw new RuntimeException('nested allowed');}catch(LogicException){ck(true,'nested refused');}
 $another=new LocalStore($dir.'/'.$mode,encryption:$mode==='encrypted'?new Aes256Gcm(str_repeat('M',32)):null);try{$s->withKeyLocks(['x'],fn()=>$another->withKeyLock('x',fn()=>null));throw new RuntimeException('cross-instance nested allowed');}catch(LogicException){ck(true,'cross-instance nested refused');}
 try{$s->withKeyLocks(['x','y'],fn()=>throw new RuntimeException('callback'));}catch(RuntimeException $e){ck($e->getMessage()==='callback','callback exception');}
 ck($s->withKeyLocks(['y','x'],fn()=>42)===42,'locks released');
 foreach([[],['x'=>1],[1],array_fill(0,257,'x')] as $bad){try{$s->withKeyLocks($bad,fn()=>null);throw new RuntimeException('invalid allowed');}catch(InvalidArgumentException){ck(true,'invalid lock keys');}}
 }
}
echo json_encode(['checks'=>$n,'reports'=>$reports],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),"\n";
