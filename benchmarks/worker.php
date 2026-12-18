<?php
declare(strict_types=1);
require __DIR__.'/../src/Database.php';
use GrugletDB\{LocalStore,Conflict};
use function GrugletDB\openDatabase;
[$script,$action,$engine,$dir]=$argv;
$hook=$action==='crash'?static function(string $stage)use($argv){if($stage===$argv[4]){echo "READY\n";fflush(STDOUT);while(true)usleep(100000);}}:null;
$keyfile=getenv('GRUGLETDB_TEST_KEY_FILE');$enc=$keyfile?GrugletDB\Aes256Gcm::fromKeyFile($keyfile):null;$store=new LocalStore($dir,true,$hook,$enc);$threshold=getenv('GRUGLETDB_COMPACT_THRESHOLD');$db=openDatabase($engine,$store,$threshold===false?32:(int)$threshold);
$key=static fn(int $i):string=>sprintf('r%08d',$i);
if($action==='init'){
 $count=(int)$argv[4];$start=hrtime(true);for($i=0;$i<$count;$i+=100){$t=$db->begin();for($j=$i;$j<min($count,$i+100);$j++)$t->put($key($j),'0');$t->commit();}echo json_encode(['seconds'=>(hrtime(true)-$start)/1e9,'rows'=>$count]);
}elseif($action==='worker'){
 [$n,$worker,$workers,$ops,$mode,$barrier]=array_slice($argv,4);$n=(int)$n;$worker=(int)$worker;$workers=(int)$workers;$ops=(int)$ops;
 $lat=[];$conflicts=0;$cas=0;$writes=0;$reads=0;echo "READY\n";fflush(STDOUT);while(!file_exists($barrier)){clearstatcache(true,$barrier);usleep(1000);}
 $ioBefore=$store->ioMetrics;$syncBefore=$store->syncMetrics;$logicalBytes=0;$hotBytes=0;
 $begin=hrtime(true);
 for($i=0;$i<$ops;$i++){
  $k=in_array($mode,['hot','hot-locked'],true)?$key(0):$key(($worker+($i*$workers))%$n);$write=$mode!=='mixed'||$i%5===0;$start=hrtime(true);
  if($mode==='hot-locked'){ $calls=0;$db->mutateKey($k,static function($v)use(&$calls,&$hotBytes,$k){$calls++;if($v===null)throw new RuntimeException('missing seed');$next=(string)((int)$v+1);$hotBytes=strlen($k)+strlen($next);return $next;});$logicalBytes+=$hotBytes;$writes++;$conflicts+=$calls-1;$lat[]=(hrtime(true)-$start)/1e6;continue;}
  for($retry=0;;$retry++){
   $t=$db->begin();$v=$t->get($k);if($v===null)throw new RuntimeException('missing seed');
   if(!$write){$t->rollback();$reads++;break;}
   $next=(string)((int)$v+1);$t->put($k,$next);try{$t->commit();$cas+=$t->casRetries;$writes++;$logicalBytes+=strlen($k)+strlen($next);break;}catch(Conflict){$cas+=$t->casRetries;$conflicts++;if($retry>=500)throw new RuntimeException('retry budget');usleep(min(2000,50*($retry+1)));}
  }$lat[]=(hrtime(true)-$start)/1e6;
 }
 echo json_encode(['lat_ms'=>$lat,'writes'=>$writes,'reads'=>$reads,'conflicts'=>$conflicts,'cas_retries'=>$cas,'seconds'=>(hrtime(true)-$begin)/1e9,'peak_bytes'=>memory_get_peak_usage(true),'group_metrics'=>$store->groupMetrics,'sync_metrics'=>array_combine(array_keys($syncBefore),array_map(fn($k)=>$store->syncMetrics[$k]-$syncBefore[$k],array_keys($syncBefore))),'io_metrics'=>array_combine(array_keys($ioBefore),array_map(fn($k)=>$store->ioMetrics[$k]-$ioBefore[$k],array_keys($ioBefore))),'logical_write_bytes'=>$logicalBytes,'compaction_metrics'=>$db->compactionMetrics,'transaction_metrics'=>$db->transactionMetrics])."\n";
}elseif($action==='verify'){
 $n=(int)$argv[4];$rows=0;$sum=0;$digest=hash_init('sha256');foreach($db->begin()->rows() as $k=>$v){if(!str_starts_with((string)$k,'r'))throw new RuntimeException('unexpected key');$rows++;$sum+=(int)$v;hash_update($digest,$k.'='.$v."\n");}if($rows!==$n)throw new RuntimeException('row count');echo json_encode(['rows'=>$rows,'sum'=>$sum,'hot'=>(int)$db->begin()->get($key(0)),'digest'=>hash_final($digest)]);
}elseif($action==='crash'){
 $t=$db->begin();$t->put($key(0),'123');$t->put($key(1),'456');$t->commit();throw new RuntimeException('failpoint not hit');
}elseif($action==='get'){
 $t=$db->begin();echo json_encode([$t->get($key(0)),$t->get($key(1))]);
}elseif($action==='history'){
 $h=$store->head();$ids=[];while($h!==null){$m=GrugletDB\Codec::decode($store->get($h));$ids=array_merge($ids,$m['txs']??[]);$h=$m['parent']??null;}echo json_encode($ids);
}elseif($action==='backup'){
 $dest=new LocalStore($argv[4],encryption:$enc);$head=$db->backup($dest,$dest);$restored=openDatabase($engine,$dest);$rows=iterator_to_array($restored->begin()->rows());$source=new GrugletDB\Transaction($db,$head);if($rows!==iterator_to_array($source->rows()))throw new RuntimeException('backup mismatch');echo json_encode(['rows'=>count($rows),'sum'=>array_sum($rows),'head'=>$head]);
}else throw new InvalidArgumentException('unknown action');
