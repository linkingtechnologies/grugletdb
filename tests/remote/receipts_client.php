<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/Remote/Remote.php';
use GrugletDB\{S3Store,S3Transport,S3Response,S3HttpTransport,S3Signer,Aes256Gcm,Conflict,Operations};
use function GrugletDB\{openDatabase,openSql};
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);echo "PASS $label\n";flush();}
final class FaultTransport implements S3Transport {
 public int $remaining=0,$injected=0;public string $fault='412';
 public function __construct(private S3HttpTransport $real){}
 public function request(string $method,string $key,array $headers=[],string $body=''):S3Response {
  // Fault restricted to the exact acknowledgement call, never publication.
  if($method==='PUT'&&str_ends_with($key,'/HEAD')&&$this->remaining>0&&in_array('acknowledgeReceipt',array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),'function'),true)){
   $this->remaining--;$this->injected++;
   if($this->fault==='after'){$r=$this->real->request($method,$key,$headers,$body);if($r->status!==200)throw new RuntimeException('unexpected race in isolated test');}
   return new S3Response($this->fault==='412'?412:503,'',[]);
  }
  return $this->real->request($method,$key,$headers,$body);
 }
}
[$script,$version,$mode,$fault]=$argv;$prefix='m124b-'.$version.'-'.$mode.'-'.$fault;
$real=new S3HttpTransport(S3Signer::fromEnvironmentVariables('us-east-1'),getenv('M124B_ENDPOINT'),'test-bucket',10,true);$h=new FaultTransport($real);
$enc=$mode==='encrypted'?new Aes256Gcm(hash('sha256','test-only-'.$prefix,true)):null;
$s=new S3Store($h,$prefix,$enc,create:true,rangePacks:true);
$db=openDatabase('lsm-o1',$s,0);$sql=openSql($s,'lsm-o1',0);$sql->execute('CREATE TABLE ledger (id INTEGER PRIMARY KEY, v TEXT)');
// Create an unobserved terminal result; automated cleanup must never touch it.
$t=$db->begin();$t->put('unobserved','value');$r=$t->batchRequest($db);$t->rollback();$s->withWriter(fn()=>$s->enqueue($r));$s->drainQueue($db->planGroup(...));$unobserved=$s->queueResult($r['id']);ck($unobserved['status']==='ok','unobserved terminal receipt created');
$h->fault=in_array($fault,['before','after'],true)?$fault:'412';$h->remaining=match($fault){'20'=>20,'permanent'=>1000,default=>1};
$sql->execute('INSERT INTO ledger VALUES (?,?)',[1,'once']);ck($sql->query('SELECT id,v FROM ledger')->rows===[[1,'once']],'commit confirmed exactly once');
$c=$s->control();$stats=$s->receiptCleanupStatus();ck(!$c['writers']&&!$c['readers']&&!$c['queue']&&$c['owner']===null,'no leaked writer or reader');ck($s->queueResult($r['id'])===$unobserved,'unobserved receipt unchanged');
if($fault==='permanent'){
 ck($stats['deferred']===1&&$stats['failures']>=1&&count($c['receipts'])===2,'bounded exhaustion preserves receipt and local evidence');
 $pending=$s->deferredReceiptInventory();$id=array_key_first($pending);ck($s->queueResult($id)===$pending[$id],'deferred identity exact');
 $fresh=new S3Store($real,$prefix,$enc,rangePacks:true);
 ck($fresh->retryReceiptCleanup()['deferred']===0&&$fresh->queueResult($id)===$pending[$id],'new store has no evidence to consume deferred receipt');
 $h->remaining=0;$s->retryReceiptCleanup();ck($s->queueResult($id)===null&&$s->receiptCleanupStatus()['deferred']===0,'same process retry removes only observed receipt');
}else{
 ck($stats['deferred']===0&&count($c['receipts'])===1,'transient cleanup reconciled');
 ck($h->injected===($fault==='20'?20:1),'all intended faults injected');
 ck(($fault==='20'?$stats['cas_rejected']>=20:$stats['uncertain_updates']>=1),'fault metric recorded');
}
ck($s->queueResult($r['id'])===$unobserved,'unobserved receipt survives retry');
ck(str_contains(Operations::prometheus($db),'grugletdb_receipt_cleanup_attempts_total')&&str_contains($s->lifecyclePrometheus(),'grugletdb_remote_receipt_ok 1'),'redacted operational metrics');
try{$s->acquireGcBarrier(str_repeat('b',32));throw new RuntimeException('barrier unexpectedly available');}catch(Conflict){ck(true,'unknown client delivery still blocks maintenance');}
$s->acknowledge($r['id'],$unobserved['object']);$e=$s->acquireGcBarrier(str_repeat('b',32));$s->releaseGcBarrier($e,str_repeat('b',32));ck($s->lifecycleStatus()['barrier_ready_at_observation'],'maintenance available after explicit consumed acknowledgement');
ck($sql->query('SELECT id,v FROM ledger')->rows===[[1,'once']],'ledger remains exact');
// A conflict result remains a conflict, even with a fault on receipt cleanup.
$a=$db->begin();$b=$db->begin();$a->put('same-key','winner');$b->put('same-key','loser');$a->commit();
$h->fault='412';$h->remaining=20;
try{$b->commit();throw new RuntimeException('unexpected conflict success');}catch(Conflict){ck(true,'terminal conflict remains conflict');}
ck($h->remaining===0&&$s->queueResult($b->id)===null,'conflict receipt cleanup survives 20 CAS rejections');
$t=$db->begin();ck($t->get('same-key')==='winner','conflicting transaction not replayed');$t->rollback();
ck($s->lifecycleStatus()['barrier_ready_at_observation'],'all consumed receipts and pins drained');
echo json_encode($s->receiptCleanupStatus()),"\n";
