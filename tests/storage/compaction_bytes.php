<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require $argv[1];
use GrugletDB\{CompactionPolicy,LocalStore,Aes256Gcm,Integrity,Transaction,Conflict};
use function GrugletDB\openDatabase;
$dir=$argv[2];$enabled=($argv[3]??'0')==='1';$n=0;
function ck($ok,$msg){global $n;if(!$ok)throw new RuntimeException($msg);$n++;}
if($enabled){
 ck(CompactionPolicy::selectBytes([100,100,100,100,100,100,100,100],8,400)===[0,4],'tier budget');
 ck(CompactionPolicy::selectBytes([10000,100,100,100,100,100,100,100],8,400)===[1,4],'skip huge newest');
 ck(CompactionPolicy::selectBytes([10000,5000,100,1000,100,1000,100,1000],8,200)===[2,2],'cheapest pair above budget');
 ck(CompactionPolicy::selectBytes([1,8,64,512,4096,32768,262144,2097152],8,80)===[0,3],'bounded prefix');
 ck(CompactionPolicy::selectBytes(array_fill(0,8,10),8,1000,2)===[0,2],'source bound');
 foreach([[[],8,100],[[0,1,1,1,1,1,1,1],8,100],[array_fill(0,8,1),8,0],[array_fill(0,8,1),7,100]] as $bad){try{CompactionPolicy::selectBytes(...$bad);throw new RuntimeException('invalid policy accepted');}catch(InvalidArgumentException){ck(true,'invalid policy');}}
 mt_srand(1135);for($i=0;$i<250;$i++){$sizes=[];for($j=0;$j<8+$i%60;$j++)$sizes[]=mt_rand(1,100000);$budget=mt_rand(1,300000);[$off,$len]=CompactionPolicy::selectBytes($sizes,8,$budget);$cost=array_sum(array_slice($sizes,$off,$len));ck($off>=0&&$len>=2&&$len<=32&&$off+$len<=count($sizes),'consecutive bounded progress');if($cost>$budget){ck($len===2,'over budget only pair');for($k=0;$k<count($sizes)-1;$k++)ck($cost<=$sizes[$k]+$sizes[$k+1],'minimum pair');}}
}
$reports=[];
foreach(['plain','encrypted'] as $mode)foreach(['lsm-binary','lsm-packed'] as $engine){
 $path="$dir/$mode/$engine";$enc=$mode==='encrypted'?new Aes256Gcm(str_repeat('E',32)):null;
 $s=$enabled?new LocalStore($path,encryption:$enc,compactionByteBudget:32768):new LocalStore($path,encryption:$enc,compactionByteBudget:0);$d=openDatabase($engine,$s,0);$expected=[];
 // Same record count, radically different bytes. Older and newer giant runs surround tiny updates.
 for($r=0;$r<8;$r++){$t=$d->begin();for($j=0;$j<12;$j++){$k=sprintf('k%03d',$r===0||$r===7?$j:$j+12*$r);$v=str_repeat(chr(65+$r),$r===0||$r===7?8192:32);if($r===7&&$j===1)$k='k099';if($r===6&&$j===0){$t->delete('k001');unset($expected['k001']);}else{$t->put($k,$v);$expected[$k]=$v;}}$t->commit();if($r===0){$seed=$s->createCheckpoint('seed');$oldExpected=$expected;}}
 ksort($expected,SORT_STRING);$before=$d->state($s->head());ck(count($before['runs'])===8,'eight runs');$old=$d->begin();ck($old->get('k000')===$expected['k000'],'old view');ck($old->get('k001')===null,'tombstone before compaction');
 $measure=fn()=>array_sum(array_map('filesize',glob($path.'/objects/*')?:[]));$initial=$measure();
 if($enabled){$lease=$d->protect();try{$sizes=$s->storedRunBytes($before['runs']);foreach($before['runs'] as $i=>$run){$ids=array_unique(array_column($run['blocks'],'id'));ck($sizes[$i]===array_sum(array_map(fn($id)=>filesize($path.'/objects/'.$id),$ids)),'physical size and pack dedup');}}finally{$lease?->release();}}
 ck($d->compact(8,true),'compaction');$added=$measure()-$initial;$after=$d->state($s->head());$metrics=$d->compactionMetrics;
 ck(count($after['runs'])<8,'progress');if($enabled){ck($metrics['planned_input_bytes']<=32768,'within budget');ck($metrics['byte_budget_exceeded']===0,'no override');ck($d->engine->verifyState($after)['tombstones']===1,'physical tombstone retained');ck(count($after['runs'])===3,'six tiny runs merged');}
 $t=$d->begin();ck(iterator_to_array($t->rows())===$expected,'current exact rows');ck($t->get('k001')===null,'tombstone retained across partial merge');$t->rollback();
 $old->put('unrelated','x');$old->commit();$expected['unrelated']='x';ksort($expected,SORT_STRING);
 $old=new Transaction($d,$seed);ck(iterator_to_array($old->rows())===$oldExpected,'historical exact rows');$old->rollback();ck(Integrity::check($d,false)['ok'],'integrity');
 $s->deleteCheckpoint('seed');$d->compact();$d->collect(1);$t=$d->begin();ck(iterator_to_array($t->rows())===$expected,'post GC exact rows');$t->rollback();ck(Integrity::check($d,false)['ok'],'post GC integrity');
 $reports[]=['mode'=>$mode,'engine'=>$engine,'before_runs'=>8,'after_runs'=>count($after['runs']),'added_bytes'=>$added,'metrics'=>$metrics];
}
if($enabled){$s=new LocalStore("$dir/oversized",compactionByteBudget:1);$d=openDatabase('lsm-o1',$s,0);for($i=0;$i<8;$i++){$t=$d->begin();$t->put('k'.$i,'v');$t->commit();}ck($d->compact(8,true),'soft budget progress');ck($d->compactionMetrics['byte_budget_exceeded']===1,'override metric');ck(count($d->state($s->head())['runs'])===7,'two runs');}
echo json_encode(['checks'=>$n,'reports'=>$reports],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),"\n";
