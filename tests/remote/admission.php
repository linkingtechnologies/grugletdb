<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/Remote/Remote.php';
use GrugletDB\{S3Store,S3HttpTransport,S3Signer,Aes256Gcm,StorageError,Conflict,Integrity};
use function GrugletDB\{openDatabase,openSql};
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);echo "PASS $label\n";flush();}
function reject(callable $f,string $label):void{try{$f();}catch(StorageError|Conflict|LogicException|InvalidArgumentException){ck(true,$label);return;}throw new RuntimeException('Unexpected success: '.$label);}
[$script,$prefix,$mode,$action]=$argv;
$http=new S3HttpTransport(S3Signer::fromEnvironmentVariables('us-east-1'),getenv('M117E_ADMISSION_ENDPOINT'),'test-bucket',10,true);
$enc=$mode==='encrypted'?new Aes256Gcm(hash('sha256','M117e admission test only'.$prefix,true)):null;
function store(bool $create=false):S3Store{global $http,$prefix,$enc;return new S3Store($http,$prefix,$enc,create:$create,rangePacks:true);}
$s=store(in_array($action,['init','empty'],true));$token=str_repeat('a',32);
if($action==='init'){
 ck($s->control()['format']==='grugletdb-control-v6','v9 control format');
 reject(fn()=>$s->put('unadmitted'),'raw put without admission');reject(fn()=>$s->compareAndSwap(null,str_repeat('0',64)),'CAS without admission');
 reject(fn()=>$s->acquireFence($token),'ordinary fence without admission');reject(fn()=>clone $s,'clone refused');reject(fn()=>serialize($s),'serialization refused');
 $peer=store();$s->withWriter(function()use($s,$peer,$token){ck(count($peer->control()['writers'])===1,'admission visible before upload');reject(fn()=>$peer->acquireGcBarrier($token),'writer blocks barrier');
  $s->withWriter(function()use($s){$a=$s->objectId('nested');ck(substr($a,0,16)==='0000000000000001'&&$s->put('nested')===$a,'writer generation fixed before upload');});ck(count($peer->control()['writers'])===1,'nested scope shares token');
  $f=new Fiber(fn()=>reject(fn()=>$s->put('fiber bypass'),'other fiber refused'));$f->start();
 });ck(!$peer->control()['writers'],'writer release observed');
 $db=openDatabase('lsm-o1',$s,0);$sql=openSql($s,'lsm-o1',0);$sql->execute('CREATE TABLE ledger (id INTEGER PRIMARY KEY, v TEXT UNIQUE)');$sql->execute('INSERT INTO ledger VALUES (1,?)',['alpha']);$sql->execute('INSERT INTO ledger VALUES (2,?)',['beta']);ck($db->compact(),'compaction admitted');
 ck(!$s->control()['writers']&&!$s->control()['readers'],'SQL and compaction clean up');ck(Integrity::check($db,true)['rows']===2,'SQL indexes valid');
 $t=$db->begin();reject(fn()=>$peer->acquireGcBarrier($token),'reader blocks barrier');$t->rollback();
 $head=$s->head();$epoch=$s->acquireGcBarrier($token);ck($peer->control()['gc_barrier']===$token,'barrier persists across instances');
 reject(fn()=>$peer->withWriter(fn()=>$peer->put('blocked')),'barrier blocks writer');reject(fn()=>$peer->pinReader(str_repeat('b',32)),'barrier blocks reader');reject(fn()=>$peer->pin('blocked'),'barrier blocks checkpoint');
 reject(fn()=>$peer->releaseFence($epoch,$token),'ordinary release cannot remove barrier');reject(fn()=>$peer->releaseGcBarrier($epoch+1,$token),'wrong epoch refused');
 $peer->releaseGcBarrier($epoch,$token);ck($s->head()===$head&&!$s->control()['gc_barrier'],'barrier release preserves head');
 $sql->execute('UPDATE ledger SET v=? WHERE id=1',['updated']);ck($sql->query('SELECT v FROM ledger ORDER BY id')->rows===[['updated'],['beta']],'writes resume');exit;
}
if($action==='empty')exit;
if($action==='hold'){$s->withWriter(function()use($s){echo "READY\n";flush();sleep(60);$s->put('late');});exit;}
if($action==='barrier'){reject(fn()=>$s->acquireGcBarrier($token),'persistent writer blocks barrier');exit;}
if($action==='fault-admission'){
 reject(fn()=>$s->withWriter(fn()=>$s->put('must-not-upload')),'admission response uncertain');ck(count($s->unresolvedWriterPins)===1,'uncertain admission recorded');echo json_encode(['writers'=>count($s->control()['writers'])])."\n";exit;
}
if($action==='fault-put'){
 reject(fn()=>$s->withWriter(fn()=>$s->put('fault-object')),'PUT response uncertain');ck(count($s->unresolvedWriterPins)===1,'uncertain upload recorded');ck(count($s->control()['writers'])===1,'uncertain upload retains registration');reject(fn()=>$s->acquireGcBarrier($token),'uncertain upload blocks barrier');exit;
}
if($action==='race-writer'){
 try{$s->withWriter(function(){echo "WIN\n";flush();sleep(1);});}catch(Conflict){echo "LOSE\n";}exit;
}
if($action==='race-barrier'){
 try{$e=$s->acquireGcBarrier($token);echo "WIN\n";flush();sleep(1);$s->releaseGcBarrier($e,$token);}catch(Conflict){echo "LOSE\n";}exit;
}
if($action==='fault-barrier'){
 reject(fn()=>$s->acquireGcBarrier($token),'barrier response uncertain');echo json_encode(['barrier'=>$s->control()['gc_barrier']!==null])."\n";exit;
}
if($action==='fault-release'){
 $id=$s->withWriter(function()use($s){$id=$s->put('confirmed-object');echo "READY\n";flush();fgets(STDIN);return $id;});
 ck($s->get($id)==='confirmed-object','confirmed upload result survives release error');ck(!$s->unresolvedWriterPins&&$s->controlContentionStatus()['deferred_writers']===0,'lost release reply reconciled');echo json_encode(['writers'=>count($s->control()['writers'])])."\n";exit;
}
if($action==='queue-guards'){
 $db=openDatabase('lsm-o1',$s,0);$t=$db->begin();$t->put('queued-key','queued-value');$request=$t->batchRequest($db);$s->withWriter(fn()=>$s->enqueue($request));$t->rollback();
 reject(fn()=>$s->acquireGcBarrier($token),'pending queue blocks barrier');ck($s->drainQueue($db->planGroup(...))===1,'standalone drain admitted');
 reject(fn()=>$s->acquireGcBarrier($token),'unacknowledged receipt blocks barrier');$r=$s->queueResult($request['id']);$s->acknowledge($request['id'],$r['object']);
 $e=$s->acquireGcBarrier($token);$s->releaseGcBarrier($e,$token);ck(true,'barrier after queue and receipt drained');exit;
}
if($action==='direct'){
 $db=openDatabase('lsm-o1',$s,0);$t=$db->begin();$t->put('direct','value');$t->commit();$r=$db->begin();ck($r->get('direct')==='value','direct commit path admitted');$r->rollback();ck(!$s->control()['writers'],'direct commit scope released');exit;
}
if($action==='worker'){
 $sql=openSql($s,'lsm-o1',0);$id=(int)$argv[4];$sql->execute('INSERT INTO ledger VALUES (?,?)',[$id,'worker-'.$id]);ck(true,'independent writer committed');exit;
}
if($action==='verify-workers'){
 $sql=openSql($s,'lsm-o1',0);ck(count($sql->query('SELECT id FROM ledger ORDER BY id')->rows)===6,'four concurrent inserts reconciled');ck(!$s->control()['writers']&&!$s->control()['readers'],'concurrent writer pins drained');ck(Integrity::check(openDatabase('lsm-o1',$s,0),true)['rows']===6,'concurrent SQL indexes valid');exit;
}
throw new RuntimeException('unknown action');
