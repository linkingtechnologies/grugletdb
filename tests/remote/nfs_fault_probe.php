<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/GrugletDB.php';
use GrugletDB\{LocalStore,Aes256Gcm,Operations,Integrity};
use function GrugletDB\openDatabase;
function emit(array $a):void {echo json_encode($a,JSON_THROW_ON_ERROR),"\n";fflush(STDOUT);}
[$script,$dir,$mode,$run,$action]=$argv;
// Test fixture key only; never use for real data.
$enc=$mode==='encrypted'?new Aes256Gcm(hash('sha256','PUBLIC M122 TEST '.$run,true)):null;
if($action==='gated-write') {emit(['ready'=>true,'pid'=>getmypid()]);if(trim((string)fgets(STDIN))!=='GO')throw new RuntimeException('gate');}
$s=new LocalStore($dir,encryption:$enc);$d=openDatabase('lsm-o1',$s,0);
if($action==='seed'||$action==='gated-write'||$action==='write'){
 $t=$d->begin();$t->put($argv[5],$argv[6]);$id=$t->id;$t->commit();emit(['ack'=>$id]);
}elseif($action==='inspect'){
 $t=$d->begin();$rows=iterator_to_array($t->rows());$t->rollback();$check=Integrity::check($d,false);$statuses=[];foreach(array_slice($argv,5) as $id)$statuses[$id]=Operations::transactionStatus($s,$id)['status'];emit(['rows'=>$rows,'integrity'=>$check['ok'],'statuses'=>$statuses]);
}else throw new InvalidArgumentException('action');
