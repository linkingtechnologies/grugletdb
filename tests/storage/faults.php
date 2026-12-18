<?php
declare(strict_types=1);
require __DIR__.'/../../src/Database.php';
use GrugletDB\{ObjectStore,CommitStore,MemoryStore,Database,BinaryLsm,StorageError,UnknownCommit,LocalStore,Codec};
use function GrugletDB\openDatabase;
function check(bool $c,string $message):void{if(!$c)throw new RuntimeException($message);}
// Deliberately separate object and commit interfaces and inject faults at their boundaries.
final class FaultObjects implements ObjectStore {
 public bool $fail=false;
 public function __construct(private ObjectStore $backend){}
 public function get(string $id):string{return $this->backend->get($id);}
 public function getRange(string $id,int $offset,int $length):string{return $this->backend->getRange($id,$offset,$length);}
 public function put(string $bytes):string{if($this->fail)throw new StorageError('injected object write failure');return $this->backend->put($bytes);}
}
final class FaultCommits implements CommitStore {
 public bool $failBefore=false,$failAfter=false;
 public function __construct(private CommitStore $backend){}
 public function head():?string{return $this->backend->head();}
 public function compareAndSwap(?string $expected,string $next):bool{
  if($this->failBefore)throw new StorageError('injected pre-publication failure');
  $ok=$this->backend->compareAndSwap($expected,$next);
  if($ok&&$this->failAfter)throw new UnknownCommit('injected lost acknowledgement');return $ok;
 }
}
foreach(['lsm-binary'=>0,'lsm-packed'=>262144] as $name=>$pack){
 $mem=new MemoryStore();$obj=new FaultObjects($mem);$commits=new FaultCommits($mem);$db=new Database($obj,$commits,new BinaryLsm($obj,packTarget:$pack));
 $t=$db->begin();$t->put('a','1');$t->put('b','2');$t->commit();$before=$commits->head();
 foreach(['object','publication'] as $mode){$t=$db->begin();$t->put('a','3');$t->put('b','4');$obj->fail=$mode==='object';$commits->failBefore=$mode==='publication';try{$t->commit();throw new LogicException('Expected failure');}catch(StorageError){}$obj->fail=false;$commits->failBefore=false;check($commits->head()===$before,'HEAD changed despite failed publication');check($db->begin()->get('a')==='1'&&$db->begin()->get('b')==='2','partial visibility');}
 $t=$db->begin();$t->put('a','5');$commits->failAfter=true;try{$t->commit();throw new LogicException('Expected unknown outcome');}catch(UnknownCommit){}$commits->failAfter=false;check($db->committed($t->id)===true,'unknown outcome resolution');check($db->begin()->get('a')==='5','committed value absent');
 $store=new LocalStore($argv[1].'/'.$name);$local=openDatabase($name,$store);$t=$local->begin();$t->put('a','1');$head=$t->commit();$id=iterator_to_array($local->engine->objects($local->state($head)))[0];file_put_contents($argv[1].'/'.$name.'/objects/'.$id,'bad bytes');try{$local->begin()->get('a');throw new LogicException('Expected checksum rejection');}catch(StorageError){}
 echo "$name: injected object failure, pre-publication failure, lost acknowledgement, corruption detection PASS\n";
}
