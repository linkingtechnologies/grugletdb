<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/Remote/Remote.php';
use GrugletDB\{S3Store,S3HttpTransport,S3Signer,Aes256Gcm,StorageError,Conflict,UnknownCommit,RemoteGarbageCollector};
use function GrugletDB\{openDatabase,openSql};
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);echo "PASS $label\n";flush();}
function reject(callable $f,string $label):void{try{$f();}catch(StorageError|Conflict){ck(true,$label);return;}throw new RuntimeException('Unexpected success: '.$label);}
function output(array $r):void{echo json_encode($r,JSON_THROW_ON_ERROR)."\n";flush();}
[$script,$op,$prefix,$version,$mode]=$argv;
if(getenv('GRUGLETDB_M123_CONFIRM')==='disposable-synthetic-only'){require_once __DIR__.'/s3_endpoint.php';$http=m123Transport($prefix);}else{$http=new S3HttpTransport(S3Signer::fromEnvironmentVariables('us-east-1'),getenv('M119_ENDPOINT'),'test-bucket',10,true);}
$enc=$mode==='encrypted'?new Aes256Gcm(hash('sha256','test-only-M119-'.$prefix,true)):null;
$s=new S3Store($http,$prefix,$enc,create:in_array($op,['seed','empty'],true),rangePacks:true);
$db=openDatabase('lsm-o1',$s,0);$token=str_repeat('a',32);
function request($db,string $key,string $value):array{$t=$db->begin();$t->put($key,$value);$r=$t->batchRequest($db);$t->rollback();return $r;}
if($op==='empty'){ck($s->lifecycleStatus()['barrier_ready_at_observation'],'empty status ready');reject(fn()=>$s->lifecycleRecoveryPlan(),'no-op recovery rejected');exit;}
if($op==='seed'){
 $sql=openSql($s,'lsm-o1',0);$sql->execute('CREATE TABLE ledger (id INTEGER PRIMARY KEY, v TEXT UNIQUE)');$sql->execute('INSERT INTO ledger VALUES (?,?)',[1,'before']);$s->pin('before');
 $r1=request($db,'test:race','first');$r2=request($db,'test:race','second');$s->withWriter(function()use($s,$r1,$r2){$s->enqueue($r1);$s->enqueue($r2);});
 ck($s->drainQueue($db->planGroup(...))===2,'two requests processed');ck($s->queueResult($r1['id'])['status']==='ok'&&$s->queueResult($r2['id'])['status']==='conflict','terminal success and conflict receipts');
 output(['ok'=>$r1['id'],'conflict'=>$r2['id']]);exit;
}
if($op==='crash'){
 $t=$db->begin();$t->put('test:pending','recover-once');$r=$t->batchRequest($db);
 $s->withWriter(function()use($s,$r,$token){$s->enqueue($r);$e=$s->acquireFence($token);output(['ready'=>true,'id'=>$r['id'],'epoch'=>$e]);while(true)sleep(1);});exit;
}
if($op==='pin'){$s->pinReader($token);exit;}
if($op==='repin'){$snap=$s->control()['readers']['t:'.$token]['snapshot'];$s->unpinReader($token,$snap);$s->pinReader($token);exit;}
if($op==='plan') { $c=$s->control();$p=$s->lifecycleRecoveryPlan();ck($c===$s->control(),'planning leaves control unchanged');output($p);exit; }
if($op==='guards'){
 $p=$s->lifecycleRecoveryPlan();$c=$s->control();reject(fn()=>$s->applyLifecycleRecovery($p,$p['digest'],false),'missing external exclusion rejected');$bad=$p;$bad['remove_writers']++;
 reject(fn()=>$s->applyLifecycleRecovery($bad,$p['digest'],true),'modified plan rejected');reject(fn()=>$s->applyLifecycleRecovery($p,str_repeat('0',64),true),'wrong approved digest rejected');
 reject(fn()=>$s->acquireGcBarrier($token),'abandoned pins block GC');ck($s->control()===$c,'negative operations never mutate control');exit;
}
if(in_array($op,['apply','fault','stale','foreign','reconcile'],true)){
 $p=json_decode(file_get_contents($argv[5]),true,512,JSON_THROW_ON_ERROR);$c=$s->control();
 if($op==='fault'){try{$s->applyLifecycleRecovery($p,$p['digest'],true);}catch(UnknownCommit){ck(true,'ambiguous CAS reported unknown');exit;}throw new RuntimeException('Expected unknown CAS');}
 if($op==='stale'||$op==='foreign'){reject(fn()=>$s->applyLifecycleRecovery($p,$p['digest'],true),'stale or foreign plan rejected');ck($c===$s->control(),'rejected plan leaves state unchanged');exit;}
 if($op==='reconcile'){$r=$s->reconcileLifecycleRecovery($p,$p['digest']);ck($s->control()===$c&&!$r['retry_authorized'],'reconcile read-only; never authorizes retry');output($r);exit;}
 try{$r=$s->applyLifecycleRecovery($p,$p['digest'],true);}catch(Conflict){output(['status'=>'conflict']);exit;}
 $next=$s->control();ck($next['epoch']===$c['epoch']+1&&$next['revision']!==$c['revision'],'epoch advanced and revision renewed');
 foreach(['head','pins','queue','receipts','object_generation','gc_intent','gc_barrier'] as $k)ck($next[$k]===$c[$k],"recovery preserves $k");
 ck(!$next['writers']&&!$next['readers']&&$next['owner']===null,'abandoned registrations removed');output($r);exit;
}
if($op==='status'){output($s->lifecycleStatus());exit;}
if($op==='inventory'){output($s->lifecycleInventory());exit;}
if($op==='drain'||$op==='fault-drain'){
 if($op==='fault-drain'){try{$s->drainQueue($db->planGroup(...));}catch(UnknownCommit){ck(true,'uncertain drain is not reported as failed');exit;}throw new RuntimeException('Expected unknown batch');}
 $n=$s->drainQueue($db->planGroup(...));output(['resolved'=>$n]);exit;
}
if($op==='verify'){
 $tx=$argv[5];$r=$s->queueResult($tx);ck($r!==null&&$r['status']==='ok'&&$db->committed($tx)===true,'pending request committed and history reconciled');
 $t=$db->begin();ck($t->get('test:pending')==='recover-once'&&$t->get('test:race')==='first','exact values preserved after queue recovery');$t->rollback();
 $m=GrugletDB\Codec::decode($s->get($r['head']));ck(count(array_filter($m['txs']??[],fn($v)=>$v===$tx))===1,'recovered request appears once in published batch');
 ck($db->committed(str_repeat('b',32))===null,'unknown transaction not classified as aborted');
 $sql=openSql($s,'lsm-o1',0);ck($sql->query('SELECT id,v FROM ledger')->rows===[[1,'before']],'SQL rows preserved');$sql->execute('INSERT INTO ledger VALUES (?,?)',[2,'after']);
 ck($sql->query('SELECT id,v FROM ledger ORDER BY id')->rows===[[1,'before'],[2,'after']],'new SQL writes succeed');
 ck(GrugletDB\Integrity::check($db,true)['rows']===2,'SQL indexes valid');
 $c=$s->control();$old=$c['pins']['cp:before']['manifest_id'];ck(GrugletDB\Integrity::check($db,true,$old)['rows']===1,'checkpoint preserved');exit;
}
if($op==='ack-all'){
 foreach($s->control()['receipts'] as $id=>$r)$s->acknowledge(substr($id,2),$r['object']);
 ck($s->lifecycleStatus()['barrier_ready_at_observation'],'drained after explicit receipt acknowledgement');$e=$s->acquireGcBarrier($token);reject(fn()=>$s->lifecycleRecoveryPlan(),'recovery cannot clear GC barrier');$s->releaseGcBarrier($e,$token);exit;
}
if($op==='gc-guard'){
 $id=$s->withWriter(fn()=>$s->put('test-orphan'));$e=$s->acquireGcBarrier($token);$p=RemoteGarbageCollector::plan($db,[$id],$e,$token);$s->beginGcIntent($p,$e,$token,$p['digest']);
 reject(fn()=>$s->lifecycleRecoveryPlan(),'recovery cannot clear active GC intent');$s->sweepGcTarget($e,$token,$p['digest'],$id);$s->finishGcIntent($e,$token,$p['digest']);if($version==='8')$s->releaseGcBarrier($e,$token);
 ck($s->lifecycleStatus()['barrier_ready_at_observation'],'existing GC protocol still finishes');exit;
}
throw new RuntimeException('unknown action');
