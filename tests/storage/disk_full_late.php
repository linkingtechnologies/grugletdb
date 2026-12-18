<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/Integrity.php';
use GrugletDB\{LocalStore,Aes256Gcm,UnknownCommit,Integrity};use function GrugletDB\openDatabase;
[$script,$dir,$phase]=$argv;$key=getenv('GRUGLETDB_TEST_KEY_FILE');$enc=$key?Aes256Gcm::fromKeyFile($key):null;
$seed=new LocalStore($dir,encryption:$enc);$d=openDatabase('lsm-o1',$seed,0);$t=$d->begin();$t->put('old','confirmed');$t->commit();$head=$seed->head();$filler=dirname($dir).'/filler';
$hook=static function($at)use($phase,$filler){if($at!==$phase)return;$f=fopen($filler,'xb');if(!$f)throw new RuntimeException('filler');$chunk=str_repeat('x',4096);while(($n=@fwrite($f,$chunk))===4096){}fclose($f);clearstatcache();if(disk_free_space(dirname($filler))>=4096)throw new RuntimeException('not full');};
$s=new LocalStore($dir,failpoint:$hook,encryption:$enc);$db=openDatabase('lsm-o1',$s,0);$t=$db->begin();$t->put('new','two');$t->put('new2','three');$id=$t->id;
try{$t->commit();throw new LogicException('Expected unknown outcome');}catch(UnknownCommit $e){if($e->transactionId!==$id)throw new RuntimeException('Wrong transaction id');$error=$e->getMessage();}
unlink($filler);$fresh=new LocalStore($dir,encryption:$enc);$db=openDatabase('lsm-o1',$fresh,0);$t=$db->begin();$expect=$phase==='after_group_publish';if($t->get('old')!=='confirmed'||$t->get('new')!==($expect?'two':null)||$t->get('new2')!==($expect?'three':null))throw new RuntimeException('Wrong final values');$t->rollback();
if($db->committed($id)!==$expect||($fresh->head()!==$head)!==$expect)throw new RuntimeException('Wrong reconciliation');$t=$db->begin();$t->put('retry','safe');$t->commit();if(!Integrity::check($db,false)['ok'])throw new RuntimeException('Bad integrity');
echo json_encode(['phase'=>$phase,'transaction_id'=>$id,'outcome'=>'UnknownCommit','reconciled_committed'=>$expect,'recovered'=>true,'message'=>$error]),"\n";
