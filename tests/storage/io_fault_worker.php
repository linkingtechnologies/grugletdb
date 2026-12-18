<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require $argv[1].'/src/GrugletDB.php';
use GrugletDB\{LocalStore,Aes256Gcm,UnknownCommit,Integrity,StorageError};
use function GrugletDB\openDatabase;
[$script,$runtime,$base,$mode,$engine,$action,$trace]=$argv;
$enc=$mode==='encrypted'?new Aes256Gcm(str_repeat('m',32)):null;
$dir=$base.'/db';
function arm(string $trace,string $op='',string $path='',int $nth=1):void {
    putenv('GRUGLET_IO_TRACE='.$trace);putenv('GRUGLET_IO_OP='.$op);putenv('GRUGLET_IO_PATH='.$path);putenv('GRUGLET_IO_NTH='.$nth);
}
function disarm():void {putenv('GRUGLET_IO_TRACE');}
function writePair($db,string $value):string {$t=$db->begin();$t->put('a',$value);$t->put('b',$value);return $t->commit();}
function values($db):array {$t=$db->begin();try{return [$t->get('a'),$t->get('b')];}finally{$t->rollback();}}
if($action==='nested-retry'){
    $path=$base.'/one/two/three/db';arm($trace,'fsync',$base.'/one');$failed=false;
    try{new LocalStore($path,encryption:$enc);}catch(StorageError){$failed=true;}
    $markerBefore=is_file($path.'/STORAGE_MODE');
    // Same path exists after the failed initialization. Do not mistake its
    // existing directory entries for a successfully provisioned ancestry.
    putenv('GRUGLET_IO_OP=');$s=new LocalStore($path,encryption:$enc);$d=openDatabase($engine,$s,0);writePair($d,'new');disarm();
    echo json_encode(['failed'=>$failed,'markerBefore'=>$markerBefore,'ok'=>Integrity::check($d,false)['ok']]),"\n";exit;
}
if($action==='nested'){
    arm($trace);$s=new LocalStore($base.'/one/two/three/db',encryption:$enc);$d=openDatabase($engine,$s,0);writePair($d,'new');disarm();echo json_encode(['ok'=>Integrity::check($d,false)['ok']]),"\n";exit;
}
$s=new LocalStore($dir,encryption:$enc);$d=openDatabase($engine,$s,0);$old=writePair($d,'old');
if($action==='checkpoint-gc'){
    $s->createCheckpoint('old');writePair($d,'new');
    // Fail both the pin-removal directory barrier and the subsequent GC barrier.
    putenv('GRUGLET_IO_PERSIST=1');arm($trace,'fsync',$dir);$removalUnknown=false;$gcError=null;
    try{$s->deleteCheckpoint('old');}catch(UnknownCommit){$removalUnknown=true;}
    try{$d->collect(1);}catch(StorageError $e){$gcError=$e->getMessage();}finally{disarm();}
    $oldExists=is_file($dir.'/objects/'.$old);$valid=Integrity::check($d,false)['ok'];$retry=$d->collect(1);
    echo json_encode(compact('removalUnknown','gcError','oldExists','valid','retry')),"\n";exit;
}
if($action==='gc-unlink'){
    writePair($d,'new');arm($trace,'unlink','*');$error=null;
    try{$d->collect(1);}catch(StorageError $e){$error=$e->getMessage();}finally{disarm();}
    $valid=values($d)===['new','new']&&Integrity::check($d,false)['ok'];$retry=$d->collect(1);
    echo json_encode(compact('error','valid','retry')),"\n";exit;
}
if($action==='gc' || $action==='reconcile'){
    // An already-open reader/maintenance process observes a writer's rename
    // without passing through a new constructor's directory fsync.
    $w=new LocalStore($dir,failpoint:static function($phase){if($phase==='after_head_rename')throw new StorageError('Simulated interruption after rename');},encryption:$enc);
    $other=openDatabase($engine,$w,0);$t=$other->begin();$id=$t->id;$t->put('a','new');$t->put('b','new');
    try{$t->commit();throw new LogicException('Expected UnknownCommit');}catch(UnknownCommit $e){if($e->transactionId!==$id)throw new LogicException('Wrong transaction ID');}
    if(values($d)!==['new','new'])throw new LogicException('Expected visible new state');
    arm($trace,'fsync',$dir);$error=null;$result=null;
    try{$result=$action==='gc'?$d->collect(1):$d->committed($id);}catch(Throwable $e){$error=get_class($e).': '.$e->getMessage();}finally{disarm();}
    $oldExists=is_file($dir.'/objects/'.$old);$reconciled=$d->committed($id);$valid=Integrity::check($d,false)['ok'];
    $retry=$action==='gc'?$d->collect(1):null;
    echo json_encode(compact('oldExists','error','result','reconciled','valid','retry')),"\n";exit;
}
// Sweep an actual fsync/rename EIO through a single commit. The old and new
// snapshots are compared after reopening; partial writes are never accepted.
$op=$argv[7]??'';$nth=(int)($argv[8]??1);$path=$op==='rename'?$dir.'/HEAD':'*';
$t=$d->begin();$id=$t->id;$t->put('a','new');$t->put('b','new');$error=null;$acked=false;
if(($argv[9]??'0')==='1')putenv('GRUGLET_IO_PERSIST=1');arm($trace,$op,$path,$nth);
try{$t->commit();$acked=true;}catch(Throwable $e){$error=get_class($e).': '.$e->getMessage();}finally{disarm();}
$fresh=new LocalStore($dir,encryption:$enc);$freshDb=openDatabase($engine,$fresh,0);$v=values($freshDb);$confirmed=$freshDb->committed($id);$ok=Integrity::check($freshDb,false)['ok'];
writePair($freshDb,'retry');$recovered=values($freshDb)===['retry','retry']&&Integrity::check($freshDb,false)['ok'];
echo json_encode(compact('acked','error','v','confirmed','ok','recovered')),"\n";
