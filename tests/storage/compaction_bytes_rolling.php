<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require $argv[1];
use GrugletDB\{LocalStore,Aes256Gcm,Integrity,Transaction};
use function GrugletDB\openDatabase;
$dir=$argv[2];$n=0;function ck($ok,$msg){global $n;if(!$ok)throw new RuntimeException($msg);$n++;}
foreach(['plain','encrypted'] as $mode){
 $enc=$mode==='encrypted'?new Aes256Gcm(str_repeat('R',32)):null;$s=($argv[3]??'0')==='1'?new LocalStore($dir.'/'.$mode,encryption:$enc,compactionByteBudget:32768):new LocalStore($dir.'/'.$mode,encryption:$enc,compactionByteBudget:0);$d=openDatabase('lsm-o1',$s,8);$expected=[];
 $t=$d->begin();for($i=0;$i<2048;$i++){$k=sprintf('k%05d',$i);$expected[$k]=str_repeat('a',64);$t->put($k,$expected[$k]);}$t->commit();$seed=$s->createCheckpoint('seed');$oldExpected=$expected;
 mt_srand(1134);$writes=0;$start=hrtime(true);
 for($r=0;$r<120;$r++){$t=$d->begin();$size=$r%2?25:1;for($j=0;$j<$size;$j++){ $k=sprintf('k%05d',mt_rand(0,2300));if(mt_rand(0,4)===0){$t->delete($k);unset($expected[$k]);}else{$v='v'.pack('NN',$r,$j);$t->put($k,$v);$expected[$k]=$v;}$writes++;}$t->commit();ck($d->maintenanceError===null,'maintenance');ck(count($d->state($s->head())['runs'])<8,'bounded runs');
  if($r%10===0){ksort($expected,SORT_STRING);$t=$d->begin();ck(iterator_to_array($t->rows())===$expected,'rolling rows');$t->rollback();}
 }
 $ms=(hrtime(true)-$start)/1e6;$paths=glob($dir.'/'.$mode.'/objects/*')?:[];$bytes=array_sum(array_map('filesize',$paths));
 $t=new Transaction($d,$seed);ck(iterator_to_array($t->rows())===$oldExpected,'checkpoint snapshot exact');$t->rollback();
 ksort($expected,SORT_STRING);$t=$d->begin();ck(iterator_to_array($t->rows())===$expected,'final rows');$t->rollback();ck(Integrity::check($d,false)['ok'],'integrity');
 $s->deleteCheckpoint('seed');$d->compact();$d->collect(1);$t=$d->begin();ck(iterator_to_array($t->rows())===$expected,'post compact GC');$t->rollback();ck(Integrity::check($d,false)['ok'],'post GC integrity');
 echo json_encode(['mode'=>$mode,'transactions'=>120,'mutations'=>$writes,'elapsed_ms'=>$ms,'bytes_before_gc'=>$bytes,'objects_before_gc'=>count($paths),'checks_cumulative'=>$n,'compaction'=>$d->compactionMetrics??null],JSON_THROW_ON_ERROR),"\n";
}
