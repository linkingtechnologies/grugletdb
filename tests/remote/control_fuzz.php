<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/Remote/Remote.php';
use GrugletDB\{Codec,DistributedControl,StorageError};
set_error_handler(static function($severity,$message,$file,$line){if(error_reporting()&$severity)throw new ErrorException($message,0,$severity,$file,$line);return false;});
mt_srand(12505,MT_RAND_MT19937);$stats=[];$errors=[];
foreach([9] as $v){
 $c=DistributedControl::initial();$raw=Codec::encode($c);
 $stats[$v]=['accepted'=>0,'rejected'=>0,'unexpected'=>0,'invalid_targeted'=>0];
 $check=function(string $bytes,bool $reject=false)use(&$stats,&$errors,$v){try{DistributedControl::decode($bytes);if($reject)throw new RuntimeException('Unexpected acceptance of invalid fixture');$stats[$v]['accepted']++;}catch(StorageError $e){$stats[$v]['rejected']++;}catch(Throwable $e){$stats[$v]['unexpected']++;if(count($errors)<20)$errors[]=['version'=>$v,'exception'=>get_class($e),'message'=>$e->getMessage(),'sample'=>substr(bin2hex($bytes),0,400)];}if($reject)$stats[$v]['invalid_targeted']++;};
 $check($raw);
 foreach(['revision'=>null,'epoch'=>-1,'owner'=>str_repeat('a',32),'head'=>'bad','writers'=>['w:bad'=>true],'gc_barrier'=>str_repeat('a',32),'readers'=>['t:bad'=>['snapshot'=>null]],'queue'=>['t:'.str_repeat('b',32)=>['object'=>str_repeat('a',64),'bytes'=>0,'snapshot'=>null]],'receipts'=>['t:'.str_repeat('c',32)=>['object'=>str_repeat('a',64),'status'=>'ok','head'=>null]],'pins'=>['cp:bad name'=>['manifest_id'=>str_repeat('a',64),'created_us'=>1]]] as $key=>$value){$x=$c;$x[$key]=$value;$check(Codec::encode($x),true);}
 {foreach([0,-1,'1',null] as $gen){$x=$c;$x['object_generation']=$gen;$check(Codec::encode($x),true);}$x=$c;$x['head']='0000000000000002'.str_repeat('a',48);$check(Codec::encode($x),true);}
 {$x=$c;$x['gc_intent']=['digest'=>str_repeat('a',64),'targets'=>['bad'=>'"etag"']];$check(Codec::encode($x),true);}
 $check(str_repeat(' ',65537),true);
 for($i=0;$i<5000;$i++){
  $x=$raw;$j=mt_rand(0,strlen($x)-1);switch(mt_rand(0,3)){case 0:$x[$j]=chr(ord($x[$j])^(1<<mt_rand(0,7)));break;case 1:$x=substr($x,0,$j);break;case 2:$x=substr($x,0,$j).chr(mt_rand(0,255)).substr($x,$j);break;case 3:$k=array_keys($c);$y=$c;$y[$k[mt_rand(0,count($k)-1)]]=[null,true,0,-1,[],['x'=>1],'bad'][mt_rand(0,6)];$x=Codec::encode($y);break;}
  $check($x);
 }
}
$out=['seed'=>12505,'profiles'=>$stats,'total'=>array_sum(array_map(fn($x)=>$x['accepted']+$x['rejected']+$x['unexpected'],$stats)),'unexpected'=>array_sum(array_column($stats,'unexpected')),'examples'=>$errors];echo json_encode($out,JSON_PRETTY_PRINT|JSON_INVALID_UTF8_SUBSTITUTE),"\n";exit($out['unexpected']?1:0);
