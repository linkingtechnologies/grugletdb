<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/GrugletDB.php';
use GrugletDB\{LocalStore,Aes256Gcm,UnknownCommit,StorageError,Operations,Integrity};
use function GrugletDB\openDatabase;
function need(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
[$script,$dir,$mode,$profile]=$argv;$enc=$profile==='encrypted'?new Aes256Gcm(hash('sha256','test-only '.$dir,true)):null;
$s=new LocalStore($dir,encryption:$enc,fastLocalGroup:false);$d=openDatabase($mode==='head'?'lsm-binary':'lsm-packed',$s,0);
$t=$d->begin();$t->put('a','old');$t->commit();need(file_put_contents(getenv('GDB_M115_ARM'),'1')===1,'arm');
if($mode==='checkpoint'){
 try{$s->createCheckpoint('lost-reply');throw new LogicException('Expected unknown');}catch(UnknownCommit){}
 need(isset($s->checkpoints()['cp:lost-reply']),'applied checkpoint absent');
}else{
 $t=$d->begin();$t->put('a','new');$id=$t->id;$status='ack';
 try{$t->commit();}catch(UnknownCommit $e){$status='unknown';need($e->transactionId===$id,'tx id');}catch(StorageError $e){$status='error';}
 $want=$mode==='normal'?'ack':($mode==='request-sync'?'error':'unknown');need($status===$want,'outcome '.$status.' expected '.$want);
 $applied=in_array($mode,['head','normal'],true);$r=$d->begin();need($r->get('a')===($applied?'new':'old'),'unexpected value');$r->rollback();
 $r=Operations::transactionStatus($s,$id);need($r['status']===($applied?'committed':'not_found'),'transaction reconciliation');
 need(glob($dir.'/group/request-*')===[],'request leak');
}
need(Integrity::check($d,false)['ok'],'integrity');echo "PASS $profile $mode\n";
