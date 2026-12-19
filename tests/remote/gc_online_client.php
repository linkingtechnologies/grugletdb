<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/Remote/Remote.php';
use GrugletDB\{S3Store,S3HttpTransport,S3Signer,Aes256Gcm,RemoteGarbageCollector as GC,Codec,Integrity,StorageError,Conflict};
use function GrugletDB\{openDatabase,openSql};
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);echo "PASS $label\n";}
function reject(callable $f,string $label):void{try{$f();}catch(StorageError|Conflict|LogicException){ck(true,$label);return;}throw new RuntimeException('Unexpected success: '.$label);}
[$script,$prefix,$mode,$action]=$argv;
if(getenv('GRUGLETDB_M123_CONFIRM')==='disposable-synthetic-only'){require_once __DIR__.'/s3_endpoint.php';$http=m123Transport($prefix);}else{$http=new S3HttpTransport(S3Signer::fromEnvironmentVariables('us-east-1'),getenv('M117F_ENDPOINT'),'test-bucket',10,true);}
$enc=$mode==='encrypted'?new Aes256Gcm(hash('sha256','M117e test only'.$prefix,true)):null;
$s=new S3Store($http,$prefix,$enc,create:in_array($action,['init','capacity','range'],true),rangePacks:true);
$db=openDatabase('lsm-o1',$s,0);$sql=openSql($s,'lsm-o1',0);$token=str_repeat('a',32);
if($action==='init'){
 $sql->execute('CREATE TABLE ledger (id INTEGER PRIMARY KEY, v TEXT UNIQUE)');$sql->execute('INSERT INTO ledger VALUES (1,?)',['before']);$old=$s->pin('old');$sql->execute('UPDATE ledger SET v=? WHERE id=1',['after']);
 reject(fn()=>$s->objectId('outside'),'physical ID requires writer scope');$orphan=$s->withWriter(function()use($s,$prefix){$bytes='orphan-'.$prefix;$a=$s->objectId($bytes);$b=$s->put($bytes);ck($a===$b&&$s->put($bytes)===$b,'dedup and prediction within generation');return $a;});ck(substr($orphan,0,16)==='0000000000000001','initial physical generation');$e=$s->acquireGcBarrier($token);$p=GC::plan($db,[$orphan,$s->head()],$e,$token);
 ck(count($p['candidates'])===1&&$p['candidates'][0]['id']===$orphan,'only orphan selected; current HEAD excluded');ck($p['checkpoints']===1,'checkpoint retained');
 echo json_encode(['epoch'=>$e,'old'=>$old,'head'=>$s->head(),'orphan'=>$orphan,'plan'=>$p])."\n";exit;
}
$info=Codec::decode(file_get_contents($argv[4]));$e=$info['epoch'];$p=$info['plan'];$digest=$p['digest'];$id=$info['orphan'];
if($action==='prepare'){
 $bad=$p;$bad['candidates'][0]['id']=$info['head'];reject(fn()=>$s->beginGcIntent($bad,$e,$token,$digest),'altered plan rejected');
 $s->beginGcIntent($p,$e,$token,$digest);$c=$s->control();ck($c['object_generation']===2&&!isset($c['retired'])&&$c['gc_intent']['digest']===$digest,'intent and generation atomically advanced');
 ck($c['gc_barrier']===null&&$c['owner']===null,'prepare reopens admissions atomically');reject(fn()=>$s->releaseGcBarrier($e,$token),'obsolete release rejected');reject(fn()=>$s->acquireGcBarrier(str_repeat('b',32)),'second GC blocked');reject(fn()=>$s->get($id),'scheduled object blocked');reject(fn()=>$s->verifiedRange($id,0,1,str_repeat('0',64)),'scheduled range blocked');reject(fn()=>$s->finishGcIntent($e,$token,$digest),'finish before deletion rejected');reject(fn()=>$s->sweepGcTarget($e,$token,$digest,$info['head']),'unlisted live ID cannot be deleted');
 reject(fn()=>$s->sweepGcTarget($e,str_repeat('b',32),$digest,$id),'wrong token rejected');$s->withWriter(function()use($s,$id){$raw=Codec::decode($s->get($s->head()));$raw['state']=['run_refs'=>[$id]];$raw['format']=2;$raw['parent']=$s->head();$next=$s->put(Codec::encode($raw));reject(fn()=>$s->compareAndSwap($s->head(),$next),'publication cannot reference scheduled descriptor');});exit;
}
if($action==='prepare-uncertain'){reject(fn()=>$s->beginGcIntent($p,$e,$token,$digest),'uncertain intent publication stopped');exit;}
if($action==='status'){echo json_encode($s->control())."\n";exit;}
if($action==='sweep'){echo json_encode(['outcome'=>$s->sweepGcTarget($e,$token,$digest,$id)])."\n";exit;}
if($action==='sweep-error'||$action==='sweep-stale'){reject(fn()=>$s->sweepGcTarget($e,$token,$digest,$id),'unconfirmed DELETE stops');if($action==='sweep-error')ck($s->control()['gc_intent']!==null,'intent retained');exit;}
if($action==='finish-uncertain'){reject(fn()=>$s->finishGcIntent($e,$token,$digest),'uncertain intent completion stopped');exit;}
if($action==='finish'){$s->finishGcIntent($e,$token,$digest);ck($s->control()['gc_intent']===null&&$s->control()['object_generation']===2,'intent cleared; generation persists');exit;}
if($action==='release'){$s->releaseGcBarrier($e,$token);exit;}
if($action==='online'){
 ck($s->control()['gc_intent']!==null,'intent still active');ck(Integrity::check($db,true,$info['old'])['rows']===1,'old checkpoint readable during sweep');
 $new=$s->withWriter(fn()=>$s->put('orphan-'.$prefix));ck($new!==$id&&substr($new,0,16)==='0000000000000002'&&$s->get($new)==='orphan-'.$prefix,'same content rewritten while intent active');
 ck($sql->query('SELECT v FROM ledger')->rows===[['after']],'query during sweep');$sql->execute('INSERT INTO ledger VALUES (2,?)',['online']);ck(Integrity::check($db,true)['rows']===2,'group commit during sweep');
 $direct=openDatabase('lsm-o1',$s,0);$tx=$direct->begin();$tx->put('direct-test','new');$tx->commit();$tx=$direct->begin();ck($tx->get('direct-test')==='new','direct commit during sweep');$tx->rollback();
 ck($db->compact(),'compaction during sweep');ck(Integrity::check($db,false)['ok'],'physical integrity during sweep');ck($s->control()['gc_intent']['digest']===$digest&&$s->control()['epoch']>$e,'GC identity independent of writer epoch');echo json_encode(['new'=>$new])."\n";exit;
}
if($action==='hold'){
 $tx=$db->begin();$s->withWriter(function()use($s,$tx){echo "READY\n";flush();fgets(STDIN);ck($s->control()['gc_intent']===null,'finish completed while writer registered');ck(count($s->control()['writers'])===1&&count($s->control()['readers'])===1,'finish preserves writer and reader registrations');$s->put('held-writer');});$tx->rollback();exit;
}
if($action==='verify'){
 ck($s->control()['gc_intent']===null,'intent absent');ck($sql->query('SELECT v FROM ledger ORDER BY id')->rows===[['after'],['online']],'rows preserved after sweep');ck(Integrity::check($db,true,$info['old'])['rows']===1,'historical checkpoint preserved');reject(fn()=>$s->get($id),'deleted object absent');reject(fn()=>$s->sweepGcTarget($e,$token,$digest,$id),'stale sweep rejected');
 $new=$s->withWriter(fn()=>$s->put('orphan-'.$prefix));ck($s->get($new)==='orphan-'.$prefix,'new incarnation preserved');$sql->execute('INSERT INTO ledger VALUES (3,?)',['finished']);ck($sql->query('SELECT COUNT(*) FROM ledger')->rows===[[3]],'commit after finish');exit;
}
throw new RuntimeException('unknown action');
