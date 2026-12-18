<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/GrugletDB.php';
use GrugletDB\{BinaryLsm,Database,MemoryStore,LocalStore,Aes256Gcm,Conflict,Integrity,StorageError,Codec};
use function GrugletDB\openDatabase;
$n=0;function ck($ok,$msg){global $n;if(!$ok)throw new RuntimeException($msg);$n++;}
foreach(['memory','plain','encrypted'] as $mode){
 $s=match($mode){'memory'=>new MemoryStore(),'plain'=>new LocalStore($argv[1].'/plain'),default=>new LocalStore($argv[1].'/encrypted',encryption:new Aes256Gcm(str_repeat('z',32)))};
 $e=new BinaryLsm($s,blockSize:1024,cacheLimit:2048,packTarget:16384);$d=new Database($s,$s,$e,0);$t=$d->begin();$expected=[];
 for($i=0;$i<320;$i++){$k="k".pack('n',$i);$v=str_repeat(chr($i%256),32);$expected[$k]=$v;$t->put($k,$v);}$t->commit();
 $t=$d->begin();for($i=0;$i<320;$i+=7){$k="k".pack('n',$i);unset($expected[$k]);$t->delete($k);}for($i=1;$i<320;$i+=11){$k="k".pack('n',$i);$expected[$k]='changed';$t->put($k,'changed');}$t->commit();ksort($expected,SORT_STRING);
 $d->compact();$state=$d->state($s->head());$key="k".pack('n',153);$v=$expected[$key]??null;
 ck($e->get($state,$key)===$v,"$mode point");$first=$e->metrics['block_reads'];for($i=0;$i<20;$i++)ck($e->get($state,$key)===$v,"$mode warm point");ck($e->metrics['block_reads']===$first&&$e->metrics['slice_hits']>=20,"$mode pack larger than cache, cached slices");
 for($i=0;$i<320;$i+=13){$k="k".pack('n',$i);ck($e->get($state,$k)===($expected[$k]??null),"$mode point after eviction");ck($e->cacheBytes()<=2048,"$mode shared byte ceiling");}
 mt_srand(1133);for($i=0;$i<100;$i++){$a=mt_rand(0,320);$b=mt_rand($a,321);$lo=$i%7===0?null:"k".pack('n',$a);$hi=$i%11===0?null:"k".pack('n',$b);$want=array_filter($expected,fn($k)=>Database::inRange($k,$lo,$hi),ARRAY_FILTER_USE_KEY);$got=iterator_to_array($e->range($state,$lo,$hi));ck($got===$want,"$mode forward $i");ck(iterator_to_array($e->range($state,$lo,$hi,true))===array_reverse($want,true),"$mode reverse $i");}
 ck($e->metrics['range_seeks']>0&&$e->metrics['cache_evictions']>0,"$mode seek/evict exercised");
 $no=new BinaryLsm($s,1024,0,16384);ck($no->get($state,$key)===$v&&$no->get($state,$key)===$v&&$no->cacheBytes()===0,"$mode disabled payload cache");
 $t=$d->begin();$t->get($key);$other=$d->begin();$other->put($key,'new');$other->commit();$t->put('other','v');try{$t->commit();throw new LogicException('Expected conflict');}catch(Conflict){ck(true,"$mode conflict");}
 ck(Integrity::check($d,false)['ok'],"$mode fresh physical integrity");echo "$mode cache/range PASS ".json_encode($e->metrics)."\n";
}
foreach(['plain','encrypted'] as $mode){$enc=$mode==='encrypted'?new Aes256Gcm(str_repeat('w',32)):null;
 $dir=$argv[1].'/group-'.$mode;$s=new LocalStore($dir,encryption:$enc);$d=openDatabase('lsm-o1',$s,0);$ids=[];
 for($i=0;$i<20;$i++){$t=$d->begin();$t->put('k'.pack('n',$i),str_repeat('x',$i));$t->commit();$ids[]=$t->id;}
 ck($s->groupMetrics['direct_groups']===20&&$s->groupMetrics['queued_requests']===0,"$mode direct group");ck(glob($dir.'/group/*')===[],"$mode no queue files");
 if(PHP_OS_FAMILY==='Windows'){echo "SKIP local group queue: Windows does not have it\n";$old=openDatabase('lsm-o1',new LocalStore($dir,encryption:$enc),0);}else{
 // A dead request must trigger queued collection, not be bypassed.
 $dead=$dir.'/group/request-'.str_repeat('a',32);file_put_contents($dead,'orphan');$t=$d->begin();$t->put('pending','v');$t->commit();$ids[]=$t->id;
 ck($s->groupMetrics['queued_requests']===1&&!file_exists($dead),"$mode pending gate fallback");
 // A leader stopped after notifying leaves a live, answered request: the next one withdraws it unprocessed.
 if($enc===null){$answered=str_repeat('b',32);file_put_contents($dir.'/group/request-'.$answered,'never decoded');file_put_contents($dir.'/group/result-'.$answered,Codec::encode(['status'=>'ok','head'=>$s->head()]));$owner=fopen($dir.'/group/request-'.$answered,'r+b');ck(flock($owner,LOCK_EX),'owner lock');
  $t=$d->begin();$t->put('answered','v');$t->commit();$ids[]=$t->id;ck(!file_exists($dir.'/group/request-'.$answered)&&file_exists($dir.'/group/result-'.$answered),'answered request withdrawn, result kept for its owner');fclose($owner);unlink($dir.'/group/result-'.$answered);}
 $q=new LocalStore($dir,encryption:$enc,fastLocalGroup:false);$old=openDatabase('lsm-o1',$q,0);$t=$old->begin();$t->put('queued','v');$t->commit();$ids[]=$t->id;ck($q->groupMetrics['queued_requests']===1&&$q->groupMetrics['direct_groups']===0,"$mode explicit queued profile");
 }
 foreach($ids as $id)ck($d->committed($id)===true,"$mode confirmed $id");
 $a=$d->begin();$b=$old->begin();$a->put('pending','direct');$b->put('pending','conflict');$a->commit();try{$b->commit();throw new LogicException('Expected conflict');}catch(Conflict){ck(true,"$mode conflict across modes");}
 ck(Integrity::check($d,false)['ok'],"$mode integrity");echo "$mode direct/queued PASS ".json_encode($s->groupMetrics)."\n";
}
// Adaptation of JDBM3 DBCacheMRUTest.testCacheMaxSize: insert more than
// the configured entry maximum, fetch every item, assert the bound and
// check that a recently touched entry survives eviction of the oldest one.
$s=new MemoryStore();$e=new BinaryLsm($s,256,4194304,0);$d=new Database($s,$s,$e,0);$t=$d->begin();
for($i=0;$i<1100;$i++)$t->put(sprintf('m%05d',$i),str_repeat('a',240));$t->commit();$state=$d->state($s->head());
for($i=0;$i<1024;$i++)ck($e->get($state,sprintf('m%05d',$i))===str_repeat('a',240),'MRU seed read');
$e->get($state,'m00000');$e->get($state,'m01024');$r=$e->metrics['block_reads'];$e->get($state,'m00000');ck($e->metrics['block_reads']===$r,'recent entry retained');$e->get($state,'m00001');ck($e->metrics['block_reads']===$r+1,'oldest evicted');
for($i=1025;$i<1100;$i++)ck($e->get($state,sprintf('m%05d',$i))===str_repeat('a',240),'MRU overflow read');ck($e->cacheEntries()<=1024&&$e->cacheBytes()<=4194304,'MRU entry/byte ceilings');
echo "TOTAL $n PASS\n";
