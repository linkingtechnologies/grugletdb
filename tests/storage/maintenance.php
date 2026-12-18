<?php
declare(strict_types=1);
require __DIR__.'/../../src/Database.php';
use GrugletDB\{LocalStore,MemoryStore,ObjectStore,Database,BinaryLsm,Transaction,StorageError,Codec};
use function GrugletDB\openDatabase;
function check(bool $c,string $message):void{if(!$c)throw new RuntimeException($message);}
function write($db,string $k,?string $v): string {$t=$db->begin();if($v===null)$t->delete($k);else $t->put($k,$v);$id=$t->commit();return $id;}
function rows($db):array{$t=$db->begin();try{return iterator_to_array($t->rows());}finally{$t->rollback();}}
$engine=$argv[2]??'lsm-binary';$root=$argv[1];$store=new LocalStore($root.'/db');$db=openDatabase($engine,$store,4);
$oldHead=write($db,'a','0');$old=$db->begin();$oldId=$old->snapshot;
for($i=1;$i<=20;$i++)write($db,'a',(string)$i);
check(count($db->state($store->head())['runs'])<4,'automatic compaction threshold');
check($db->maintenanceError===null,'maintenance failure');check($old->get('a')==='0','old snapshot changed');
check($db->collect(1)['busy']===true,'GC must skip pinned snapshot');
$backup=new LocalStore($root.'/backup');$db->backup($backup,$backup,$oldId);check(rows(openDatabase($engine,$backup))===['a'=>'0'],'pinned historical backup');
$old->rollback();$old=null;
$t=$db->begin();$t->put('b','x');check($db->collect(1)['busy']===true,'active writer');$t->commit();$txid=$t->id;
$orphan=$store->put('unreferenced data');file_put_contents($root.'/db/objects/.tmp-'.str_repeat('a',32),'partial');
$expected=rows($db);$result=$db->collect(2);check(!$result['busy']&&$result['deleted']>0&&$result['temps']===1,'sweep');check(rows($db)===$expected,'current data after GC');check($db->committed($txid)===true,'current transaction resolved');check($db->committed('unknown')===null,'pruned history must be unknown');
try{$store->get($orphan);throw new LogicException('orphan not deleted');}catch(StorageError){}
try{new Transaction($db,$oldHead);throw new LogicException('old snapshot retained unexpectedly');}catch(StorageError){}
check(rows(openDatabase($engine,$backup))===['a'=>'0'],'independent restored backup');
echo 'automatic compaction, snapshot retention, active writer exclusion, backup, sweep, history semantics PASS '.json_encode($result)."\n";
// Validate the full retained graph before deleting even an orphan.
$corrupt=$store->put('orphan to retain on failed mark');$id=iterator_to_array($db->engine->objects($db->state($store->head())))[0];file_put_contents($root.'/db/objects/'.$id,'bad');
try{$db->collect(1);throw new LogicException('GC accepted corruption');}catch(StorageError){}check($store->get($corrupt)==='orphan to retain on failed mark','GC deleted before validation');
echo "fail-closed GC on live-object corruption PASS\n";
// Inject a writer between merge preparation and publication through an independent backend adapter.
final class HookStore implements ObjectStore {
 public ?Closure $hook=null;
 public function __construct(private MemoryStore $store){}
 public function put(string $b):string{$id=$this->store->put($b);if($this->hook!==null){$h=$this->hook;$this->hook=null;$h();}return $id;}
 public function get(string $id):string{return $this->store->get($id);}
 public function getRange(string $id,int $o,int $l):string{return $this->store->getRange($id,$o,$l);}
}
$m=new MemoryStore();$obj=new HookStore($m);$db=new Database($obj,$m,new BinaryLsm($obj,packTarget:$engine==='lsm-packed'?262144:0),0);write($db,'a','1');write($db,'b','2');$old=$db->begin();
$obj->hook=function()use($db){$t=$db->begin();$t->delete('a');$t->put('c','3');$t->commit();};check($db->compact(),'rebase should succeed');check(rows($db)===['b'=>'2','c'=>'3'],'rebase lost write or resurrected delete');check(iterator_to_array($old->rows())===['a'=>'1','b'=>'2'],'snapshot after rebase');$old->rollback();
echo "compaction rebased over concurrent insert and delete PASS\n";
// Inject a competing compaction: stale merged state must not be published.
write($db,'d','4');$obj->hook=function()use($db){check($db->compact(),'competing compaction');};check(!$db->compact(),'stale compaction should fail');check(rows($db)===['b'=>'2','c'=>'3','d'=>'4'],'competing compaction changed data');
echo "stale compaction rejected PASS\n";
