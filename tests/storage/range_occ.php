<?php declare(strict_types=1);
require __DIR__.'/../../src/Integrity.php';
use GrugletDB\{MemoryStore,LocalStore,Aes256Gcm,Conflict,Integrity};
use function GrugletDB\openDatabase;
$n=0;function ck($x,$s){global $n;if(!$x)throw new RuntimeException($s);$n++;echo "PASS $s\n";}
foreach(['memory','plain','encrypted'] as $mode){
 $store=match($mode){'memory'=>new MemoryStore(),'plain'=>new LocalStore($argv[1].'/plain'),default=>new LocalStore($argv[1].'/encrypted',encryption:new Aes256Gcm(random_bytes(32)))};
 $db=openDatabase('lsm-o1',$store,0);$t=$db->begin();foreach(['a','b','c','z'] as $k)$t->put($k,$k);$base=$t->commit();$db->compact();
 $t=$db->begin();$t->put('zz','out');$new=$t->commit();
 ck($db->sameRange($db->state($base),$db->state($new),'a','d'),"$mode disjoint range");ck($db->validationMetrics['range_fast']===1,"$mode fast path used");
 $t=$db->begin();$t->delete('b');$deleted=$t->commit();ck(!$db->sameRange($db->state($new),$db->state($deleted),'a','d'),"$mode tombstone conflict");
 $t=$db->begin();$t->put('bb','phantom');$inserted=$t->commit();ck(!$db->sameRange($db->state($deleted),$db->state($inserted),'a','d'),"$mode phantom conflict");
 $t=$db->begin();$t->put('c','c');$noop=$t->commit();ck($db->sameRange($db->state($inserted),$db->state($noop),'a','d'),"$mode same value fallback");
 $old=$db->commits->head();$db->compact();ck($db->sameRange($db->state($old),$db->state($db->commits->head()),'a','d'),"$mode compaction fallback");
 $s=$db->commits->head();$encode=fn($k,$v)=>[base64_encode($k),$v===null?null:base64_encode($v)];$request=fn($k,$v)=>['snapshot'=>$s,'scanned'=>false,'ranges'=>[],'reads'=>[$encode('a','a')],'writes'=>[$encode($k,$v)]];
 $req=['t1'=>$request('x','1'),'t2'=>$request('y','2'),'t3'=>$request('a','changed'),'t4'=>$request('w','3')];[$manifest,$results]=$db->planGroup($s,$req);
 $outcome=fn($r)=>[$r['t1']['status'],$r['t2']['status'],$r['t3']['status'],$r['t4']['status']];
 ck($outcome($results)===['ok','ok','ok','conflict'],"$mode group overlay precedence");ck($db->validationMetrics['group_base_hits']===0,"$mode current reads not looked up again");
 // The same requests once the head has moved on: each base value is read once and then reused.
 $t=$db->begin();$t->put('later','v');$head=$t->commit();[$manifest,$results]=$db->planGroup($head,$req);
 ck($outcome($results)===['ok','ok','ok','conflict'],"$mode stale group overlay precedence");ck($db->validationMetrics['group_base_hits']===2,"$mode memo hits");
 ck($db->commits->compareAndSwap($head,$manifest),"$mode publish group");ck(Integrity::check($db,false)['visible_keys']===8,"$mode integrity");
}echo "TOTAL $n PASS\n";
