<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/Remote/Remote.php';
use GrugletDB\{S3Store,S3Transport,S3Response,S3HttpTransport,S3Signer,Aes256Gcm,Conflict,UnknownCommit,Operations};
use function GrugletDB\{openDatabase,openSql};
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);echo "PASS $label\n";flush();}
final class PinFault implements S3Transport {
 public int $remaining=0,$injected=0;public string $fault='412';
 public function __construct(private S3HttpTransport $real){}
 public function request(string $method,string $key,array $headers=[],string $body=''):S3Response {
  if($method==='PUT'&&str_ends_with($key,'/HEAD')&&$this->remaining>0&&in_array('retryClosedPinCleanup',array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),'function'),true)){
   $this->remaining--;$this->injected++;
   if($this->fault==='after'){if($this->real->request($method,$key,$headers,$body)->status!==200)throw new RuntimeException('unexpected race');}
   return new S3Response($this->fault==='412'?412:503,'',[]);
  }
  return $this->real->request($method,$key,$headers,$body);
 }
}
[$script,$version,$mode,$fault]=$argv;$prefix='m124c-'.$version.'-'.$mode.'-'.$fault;
$real=new S3HttpTransport(S3Signer::fromEnvironmentVariables('us-east-1'),getenv('M124B_ENDPOINT'),'test-bucket',10,true);$h=new PinFault($real);
$enc=$mode==='encrypted'?new Aes256Gcm(hash('sha256','test-only-'.$prefix,true)):null;
function make($http,$prefix,$enc,$version,$create=false,$limit=0):S3Store {return new S3Store($http,$prefix,$enc,create:$create,rangePacks:true,transactionReaderLimit:$limit);}
$s=make($h,$prefix,$enc,$version,true);$peer=make($real,$prefix,$enc,$version,false,1);$db=openDatabase('lsm-o1',$s,0);$sql=openSql($s,'lsm-o1',0);$sql->execute('CREATE TABLE ledger (id INTEGER PRIMARY KEY, v TEXT)');
$live=openDatabase('lsm-o1',$peer,0)->begin();$pin='t:'.$live->id;$snap=$live->snapshot;
try{openDatabase('lsm-o1',$peer,0)->begin();throw new RuntimeException('admission limit ignored');}catch(Conflict){ck(true,'backpressure rejects excess transaction before admission');}
ck($peer->controlContentionStatus()['admission_waits']>0&&count($s->control()['readers'])===1,'admission wait metrics and no additional pin');
$before=$s->controlContentionStatus();$h->fault=in_array($fault,['before','after'],true)?$fault:'412';$h->remaining=match($fault){'20'=>20,'permanent'=>1000,default=>1};
$sql->execute('INSERT INTO ledger VALUES (?,?)',[1,'once']);$c=$s->control();$stats=$s->controlContentionStatus();
ck(isset($c['readers'][$pin])&&$c['readers'][$pin]['snapshot']===$snap,'foreign live reader preserved');ck(!$c['queue']&&$c['owner']===null,'confirmed commit and fence released');
if($fault==='permanent'){
 ck(count($c['writers'])===1&&count($c['readers'])===2&&$stats['deferred_writers']===1&&$stats['deferred_readers']===1,'bounded fault retains exact closed pins');
 $fresh=make($real,$prefix,$enc,$version);$fresh->retryClosedPinCleanup();ck($fresh->control()['writers']===$c['writers']&&$fresh->control()['readers']===$c['readers'],'new store cannot reap unknown pins');
 $h->remaining=0;$s->retryClosedPinCleanup();ck(!$s->control()['writers']&&count($s->control()['readers'])===1,'same process retry removes only closed pins');
}else{
 ck(!$c['writers']&&count($c['readers'])===1&&$stats['deferred_writers']===0&&$stats['deferred_readers']===0,'transient fault reconciled');
 ck($h->injected===($fault==='20'?20:1),'all intended faults injected');
 if($fault!=='after')ck($stats['pins_released']-$before['pins_released']===2,'two pins removed by successful combined CAS');
}
ck($s->control()['readers'][$pin]['snapshot']===$snap,'foreign snapshot still pinned');$live->rollback();
ck($s->lifecycleStatus()['barrier_ready_at_observation'],'maintenance ready after all own pins closed');
ck($sql->query('SELECT id,v FROM ledger')->rows===[[1,'once']],'ledger exact without replay');
// Unknown writer publication is not a closed writer and never becomes eligible for cooperative cleanup.
try{$s->withWriter(fn()=>throw new UnknownCommit('synthetic unknown publication'));throw new RuntimeException('expected unknown');}catch(UnknownCommit){ck(true,'unknown publication propagated');}
$c=$s->control();$s->retryClosedPinCleanup();ck(count($c['writers'])===1&&$s->control()['writers']===$c['writers'],'poisoned writer never reaped automatically');
ck(str_contains(Operations::prometheus($db),'grugletdb_control_contention_pin_batch_cas_total'),'control contention metrics exported');
echo json_encode($s->controlContentionStatus()),"\n";
