<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/Remote/Remote.php';
use GrugletDB\{S3Store,S3Transport,S3Response,S3HttpTransport,S3Signer,Aes256Gcm,RemoteGarbageCollector as GC,Codec,StorageError,Conflict,Integrity,Operations};
use function GrugletDB\{openDatabase,openSql};
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);echo "PASS $label\n";}
function reject(callable $f,string $label):void{try{$f();}catch(StorageError|Conflict){ck(true,$label);return;}throw new RuntimeException('Unexpected success: '.$label);}
final class Probe implements S3Transport {
 public array $reads=[];public ?string $trigger=null;public ?Closure $callback=null;
 public function __construct(private S3HttpTransport $real){}
 public function request(string $method,string $key,array $headers=[],string $body=''):S3Response{
  $r=$this->real->request($method,$key,$headers,$body);if($method==='GET'){$this->reads[$key]=($this->reads[$key]??0)+1;if($key===$this->trigger){$this->trigger=null;($this->callback)();}}return $r;
 }
}
[$script,$mode,$toggle]=$argv;$opt=$toggle==='on';$prefix='m124e-guard-'.$mode.'-'.$toggle;
$http=new S3HttpTransport(S3Signer::fromEnvironmentVariables('us-east-1'),getenv('M124B_ENDPOINT'),'test-bucket',10,true);
$enc=$mode==='encrypted'?new Aes256Gcm(hash('sha256','test-only-'.$prefix,true)):null;
function make($h,$prefix,$enc,$create,$opt){return new S3Store($h,$prefix,$enc,create:$create,rangePacks:true,requestOptimization:$opt);}
$admin=make($http,$prefix,$enc,true,$opt);$sql=openSql($admin,'lsm-o1',0);$sql->execute('CREATE TABLE ledger (id INTEGER PRIMARY KEY, v TEXT)');$sql->execute('INSERT INTO ledger VALUES (1,?)',['safe']);
$orphan=$admin->withWriter(fn()=>$admin->put('unreachable'));$epoch=$admin->acquireGcBarrier(str_repeat('a',32));$plan=GC::plan(openDatabase('lsm-o1',$admin,0),[$orphan],$epoch,str_repeat('a',32));$admin->beginGcIntent($plan,$epoch,str_repeat('a',32),$plan['digest']);
$probe=new Probe($http);$s=make($probe,$prefix,$enc,false,$opt);$head=$s->head();$manifest=Codec::decode($s->get($head));
$probe->reads=[];reject(fn()=>$s->get($orphan),'public GET rejects target');ck(($probe->reads[$prefix.'/HEAD']??0)===1,'public GET observes fresh HEAD');ck(!isset($probe->reads[$prefix.'/objects/'.$orphan]),'no target payload fetched');
$s->withWriter(function()use($s,$head,$manifest,$orphan,$probe,$prefix,$admin){
 $bad=$manifest;$bad['parent']=$head;$bad['format']=2;$bad['state']=['run_refs'=>[$orphan]];$id=$s->put(Codec::encode($bad));$probe->reads=[];reject(fn()=>$s->compareAndSwap($head,$id),'scheduled descriptor rejected inside validation');ck(!isset($probe->reads[$prefix.'/objects/'.$orphan]),'scheduled descriptor never fetched');ck($s->head()===$head,'invalid publication cannot change HEAD');
 $bad['state']=['run_refs'=>['0000000000000002'.str_repeat('f',48)]];$id=$s->put(Codec::encode($bad));reject(fn()=>$s->compareAndSwap($head,$id),'missing descriptor rejected');ck($s->head()===$head,'missing object cannot publish');
 $good=$manifest;$good['parent']=$head;$id=$s->put(Codec::encode($good));$probe->trigger=$prefix.'/objects/'.$id;$probe->callback=fn()=>$admin->pin('racing-checkpoint');ck(!$s->compareAndSwap($head,$id),'changed control revision defeats CAS');ck($s->head()===$head&&isset($s->control()['pins']['cp:racing-checkpoint']),'concurrent checkpoint retained');ck($s->compareAndSwap($head,$id),'fresh CAS succeeds');
});
ck($admin->sweepGcTarget($epoch,str_repeat('a',32),$plan['digest'],$orphan)==='deleted','conditional sweep');$admin->finishGcIntent($epoch,str_repeat('a',32),$plan['digest']);reject(fn()=>$s->get($orphan),'deleted target remains absent');$sql->execute('INSERT INTO ledger VALUES (2,?)',['after']);ck($sql->query('SELECT id,v FROM ledger ORDER BY id')->rows===[[1,'safe'],[2,'after']],'rows preserved');ck(Integrity::check(openDatabase('lsm-o1',$admin,0),true)['ok'],'integrity');ck($admin->lifecycleStatus()['barrier_ready_at_observation'],'maintenance ready');$m=$s->controlContentionStatus();ck(($m['gc_guard_reads_saved']>0)===$opt,'optimization toggle');ck(str_contains(Operations::prometheus(openDatabase('lsm-o1',$s,0)),'grugletdb_control_contention_gc_guard_reads_saved_total'),'metrics exported');echo json_encode($m),"\n";
