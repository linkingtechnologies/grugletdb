<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/Remote/Remote.php'; require __DIR__.'/s3_endpoint.php';
use GrugletDB\{Aes256Gcm,S3Store,LocalStore,PortableBackup,Integrity,Conflict,RemoteGarbageCollector};
use function GrugletDB\{openDatabase,openSql};
function need(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
function out(array $v):void {echo json_encode($v,JSON_THROW_ON_ERROR),"\n";flush();}
function store(string $prefix,string $mode,bool $create=false):S3Store {
 $enc=$mode==='encrypted'?new Aes256Gcm(hash('sha256','M124 synthetic only '.$prefix,true)):null;
 return new S3Store(m123Transport($prefix),$prefix,$enc,create:$create,rangePacks:true,transactionReaderLimit:(int)(getenv('GRUGLETDB_M124_READER_LIMIT')?:0));
}
function counts(S3Store $s):array {$c=$s->control();return ['writers'=>count($c['writers']),'readers'=>count($c['readers']),'queue'=>count($c['queue']),'receipts'=>count($c['receipts']),'receipt_ok'=>count(array_filter($c['receipts'],fn($r)=>$r['status']==='ok')),'receipt_conflict'=>count(array_filter($c['receipts'],fn($r)=>$r['status']==='conflict')),'owner'=>$c['owner']!==null,'barrier'=>$c['gc_barrier']!==null,'intent'=>$c['gc_intent']!==null,'generation'=>$c['object_generation']];}
[$script,$prefix,$mode,$op]=$argv;need(in_array($mode,['plain','encrypted'],true),'invalid mode');$s=store($prefix,$mode,$op==='seed');$db=openDatabase('lsm-o1',$s,0);$sql=openSql($s,'lsm-o1',0);
if($op==='seed'){need($s->head()===null,'not fresh');$sql->execute('CREATE TABLE ledger (id INTEGER PRIMARY KEY, v TEXT UNIQUE)');$sql->execute('INSERT INTO ledger VALUES (0,?)',['seed']);$s->pin('seed');out(counts($s));exit;}
if($op==='status'){out(counts($s));exit;}
if($op==='prepare'){$token=bin2hex(random_bytes(16));$id=$s->withWriter(fn()=>$s->put('orphan-'.$prefix.'-'.$argv[4]));$e=$s->acquireGcBarrier($token);$p=RemoteGarbageCollector::plan($db,[$id],$e,$token);need(count($p['candidates'])===1,'orphan not selected');$s->beginGcIntent($p,$e,$token,$p['digest']);out(['epoch'=>$e,'token'=>$token,'digest'=>$p['digest'],'id'=>$id,'bytes'=>$p['candidate_bytes'],'manifests'=>$p['manifests']]);exit;}
if(in_array($op,['sweep','finish'],true)){$p=json_decode(file_get_contents($argv[4]),true,512,JSON_THROW_ON_ERROR);if($op==='sweep')out(['outcome'=>$s->sweepGcTarget($p['epoch'],$p['token'],$p['digest'],$p['id'])]);else{$s->finishGcIntent($p['epoch'],$p['token'],$p['digest']);out(counts($s));}exit;}
if($op==='worker'){
 $first=(int)$argv[4];$n=(int)$argv[5];need($first>0&&$n>0&&$n<=100,'bounds');need($s->control()['gc_intent']!==null,'intent required');echo "READY\n";flush();need(trim((string)fgets(STDIN))==='GO','missing gate');
 for($i=0;$i<$n;$i++){$id=$first+$i;$t=hrtime(true);$retry=0;while(true){try{$sql->execute('INSERT INTO ledger VALUES (?,?)',[$id,'event-'.$id]);break;}catch(Conflict $e){if(++$retry>40)throw $e;usleep(random_int(1000,10000));}}
 out(['ack'=>[$id,'event-'.$id],'us'=>(hrtime(true)-$t)/1000,'conflicts'=>$retry]);}
 $s->retryClosedPinCleanup();$s->retryReceiptCleanup();need($s->control()['gc_intent']!==null,'intent closed early');out(['peak_php_bytes'=>memory_get_peak_usage(true),'receipt_cleanup'=>$s->receiptCleanupStatus(),'control_contention'=>$s->controlContentionStatus(),'unresolved_reader_pins'=>count($s->unresolvedReaderPins),'unresolved_writer_pins'=>count($s->unresolvedWriterPins)]);exit;
}
if($op==='verify'){$c=$s->control();$rows=$sql->query('SELECT id,v FROM ledger ORDER BY id')->rows;need(Integrity::check($db,true)['rows']===count($rows),'SQL integrity');need(Integrity::check($db,true,$c['pins']['cp:seed']['manifest_id'])['rows']===1,'seed checkpoint integrity');out(['rows'=>$rows,'control'=>counts($s),'integrity'=>true]);exit;}
if($op==='backup'){
 $path=$argv[4];$dest=$argv[5];need($prefix!==$dest,'same destination');$token=bin2hex(random_bytes(16));$e=$s->acquireGcBarrier($token);$key=$mode==='encrypted'?new Aes256Gcm(hash('sha256','M124 archive '.$prefix,true)):null;$repo=new PortableBackup(new LocalStore($path,encryption:$key));$r=$repo->capture($db,$e,$token,2);$repo->verify();$s->releaseGcBarrier($e,$token);$d=store($dest,$mode,true);need($d->head()===null,'destination not fresh');$repo->restore($d,$r['catalog'],true);$copy=openSql($d,'lsm-o1',0);$rows=$copy->query('SELECT id,v FROM ledger ORDER BY id')->rows;$dc=$d->control();$dd=openDatabase('lsm-o1',$d,0);need(Integrity::check($dd,true)['rows']===count($rows),'restored integrity');need(Integrity::check($dd,true,$dc['pins']['cp:seed']['manifest_id'])['rows']===1,'restored checkpoint');out(['rows'=>$rows,'snapshots'=>$r['snapshots'],'control'=>counts($s)]);exit;
}
if($op==='crash'){$tx=$db->begin();$s->withWriter(function(){echo "READY\n";flush();while(true)sleep(1);});$tx->rollback();exit;}
if($op==='recover'){need(getenv('GRUGLETDB_M124_KNOWN_CHILD_DEAD')==='yes','explicit isolated child confirmation');$p=$s->lifecycleRecoveryPlan();$r=$s->applyLifecycleRecovery($p,$p['digest'],true);out(['removed_writers'=>$r['removed_writers'],'removed_readers'=>$r['removed_readers'],'control'=>counts($s)]);exit;}
throw new RuntimeException('unknown action');
