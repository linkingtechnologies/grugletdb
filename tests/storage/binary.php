<?php
declare(strict_types=1);
require __DIR__.'/../../src/Database.php';
use GrugletDB\{BinaryLsm,LocalStore,Database,MemoryStore,StorageError};
function check(bool $c,string $message):void{if(!$c)throw new RuntimeException($message);}
$store=new LocalStore($argv[1]);$engine=new BinaryLsm($store,512,1024);$db=new Database($store,$store,$engine,0);
$t=$db->begin();$expected=[];for($i=0;$i<1000;$i++){$k=sprintf('k%05d',$i);$v=str_repeat(chr($i%256),64);$expected[$k]=$v;$t->put($k,$v);}foreach([''=>"\0",'0'=>'zero','10'=>'ten','2'=>'two','007'=>'bond',"\xff\0"=>"\xfe\xff",'empty'=>'','big'=>str_repeat('z',2000)] as $k=>$v){$expected[$k]=$v;$t->put((string)$k,$v);}$t->commit();ksort($expected,SORT_STRING);
$state=$db->state($store->head());$blocks=count($state['runs'][0]['blocks']);check($blocks>100,'multiple blocks');
$reader=$db->begin();foreach($expected as $k=>$v)check($reader->get((string)$k)===$v,'binary value or bloom false negative');check(iterator_to_array($reader->rows())===$expected,'binary scan/order');check($engine->cacheBytes()<=1024,'cache payload limit');
$t=$db->begin();$t->delete('k00001');$t->put('k00002',"\xff");$t->put('k00001a','insert');check($t->get('k00001')===null,'read own tombstone');$t->commit();$new=$expected;unset($new['k00001']);$new['k00002']="\xff";$new['k00001a']='insert';ksort($new,SORT_STRING);check($db->compact(),'compact');$t=$db->begin();check(iterator_to_array($t->rows())===$new,'merge order/tombstone');$t->rollback();check(iterator_to_array($reader->rows())===$expected,'old snapshot');
$backup=new MemoryStore();$db->backup($backup,$backup,$reader->snapshot);$restored=new Database($backup,$backup,new BinaryLsm($backup),0);check(iterator_to_array($restored->begin()->rows())===$expected,'binary snapshot backup');check($db->collect(1)['busy'],'pin');$reader->rollback();check(!$db->collect(1)['busy'],'GC');$t=$db->begin();check(iterator_to_array($t->rows())===$new,'GC data');$t->rollback();
$fresh=new BinaryLsm($store,512,1024);$db2=new Database($store,$store,$fresh,0);$t=$db2->begin();check($t->get('k00500')===$new['k00500'],'point read');check($fresh->metrics['block_reads']===1,'point lookup must read one block');$t->rollback();$t=$db2->begin();check($t->get('k00500')===$new['k00500'],'cache read');check($fresh->metrics['block_reads']===1&&$fresh->metrics['cache_hits']===1,'cache hit');$t->rollback();
$t=$db2->begin();for($i=0;$i<100;$i++)check($t->get(sprintf('k%05d',$i).'x')===null,'missing key');check($fresh->metrics['bloom_skips']>0,'bloom never skipped');$t->rollback();
echo json_encode(['status'=>'PASS','initial_blocks'=>$blocks,'keys'=>count($expected),'cache_bytes'=>$fresh->cacheBytes(),'metrics'=>$fresh->metrics],JSON_THROW_ON_ERROR).PHP_EOL;
