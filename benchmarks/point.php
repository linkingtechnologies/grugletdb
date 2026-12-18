<?php
declare(strict_types=1);
require __DIR__.'/../src/Database.php';
use GrugletDB\{LocalStore,BinaryLsm};use function GrugletDB\openDatabase;
[$script,$name,$dir,$count,$reads]=$argv;$count=(int)$count;$reads=(int)$reads;
$store=new LocalStore($dir);$db=openDatabase($name,$store,0);$t=$db->begin();$value=str_repeat('v',128);$start=hrtime(true);
for($i=0;$i<$count;$i++)$t->put(sprintf('k%08d',$i),$value);$t->commit();$seed=(hrtime(true)-$start)/1e9;unset($t,$db);
$db=openDatabase($name,$store,0);$state=$db->state($store->head());$start=hrtime(true);$lat=[];mt_srand(123);
for($i=0;$i<$reads;$i++){$k=sprintf('k%08d',mt_rand(0,$count-1));$t=$db->begin();$s=hrtime(true);if($t->get($k)!==$value)throw new RuntimeException('invalid value');$lat[]=(hrtime(true)-$s)/1e6;$t->rollback();}
$wall=(hrtime(true)-$start)/1e9;sort($lat,SORT_NUMERIC);$start=hrtime(true);$t=$db->begin();$seen=0;foreach($t->rows() as $k=>$v){if($k!==sprintf('k%08d',$seen)||$v!==$value)throw new RuntimeException('invalid scan');$seen++;}$t->rollback();if($seen!==$count)throw new RuntimeException('invalid count');$scan=(hrtime(true)-$start)/1e9;
echo json_encode(['engine'=>$name,'rows'=>$count,'point_reads'=>$reads,'value_bytes'=>strlen($value),'seed_seconds'=>$seed,'point_ops_s'=>$reads/$wall,'point_p50_ms'=>$lat[(int)ceil(count($lat)*.5)-1],'point_p95_ms'=>$lat[(int)ceil(count($lat)*.95)-1],'scan_seconds'=>$scan,'block_count'=>isset($state['runs'][0]['blocks'])?count($state['runs'][0]['blocks']):1,'metrics'=>$db->engine instanceof BinaryLsm?$db->engine->metrics:null,'peak_php_bytes'=>memory_get_peak_usage(true),'verified'=>true],JSON_THROW_ON_ERROR).PHP_EOL;
