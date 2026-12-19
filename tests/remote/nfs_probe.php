<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/GrugletDB.php';
use GrugletDB\{LocalStore,Aes256Gcm,Conflict,Integrity,Operations,Transaction};
use function GrugletDB\openDatabase;
function out(array $x):void {echo json_encode($x,JSON_THROW_ON_ERROR),"\n";fflush(STDOUT);}
function need(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
function gate():void {need(trim((string)fgets(STDIN))==='GO','coordinator disconnected');}
[$script,$dir,$mode,$action]=$argv;
if($action==='raw-write'){
 $p=$dir.'/marker';$tmp=$p.'.'.bin2hex(random_bytes(8));$f=fopen($tmp,'xb');need($f!==false,'create');need(fwrite($f,$argv[4])===strlen($argv[4])&&fflush($f)&&fsync($f)&&fclose($f),'file sync');need(rename($tmp,$p),'rename');$f=fopen($dir,'r');need($f!==false&&fsync($f)&&fclose($f),'dir sync');out(['ok'=>true]);exit;
}
if($action==='raw-read'){
 $p=$dir.'/marker';clearstatcache(true,$p);need(file_get_contents($p)===$argv[4],'initial marker');out(['ready'=>true]);gate();clearstatcache(true,$p);need(file_get_contents($p)===$argv[5],'stale marker after close/reopen');out(['ok'=>true]);exit;
}
if($action==='raw-hold'||$action==='raw-try'){
 $f=fopen($dir.'/probe.lock','c+b');need($f!==false,'lock open');$m=$argv[4]==='exclusive'?LOCK_EX:LOCK_SH;$ok=flock($f,$m|LOCK_NB,$blocked);if($action==='raw-hold'){need($ok,'hold failed');out(['ready'=>true]);gate();}else out(['acquired'=>$ok,'blocked'=>!$ok&&$blocked===1]);if($ok)flock($f,LOCK_UN);fclose($f);if($action==='raw-hold')out(['ok'=>true]);exit;
}
$enc=$mode==='encrypted'?Aes256Gcm::fromKeyFile(getenv('GRUGLETDB_TEST_KEY_FILE')):null;
$fail=$action==='crash'?static function(string $stage)use($argv){if($stage===$argv[4]){out(['reached'=>$stage]);posix_kill(getmypid(),SIGKILL);throw new RuntimeException('kill failed');}}:null;
$s=new LocalStore($dir,encryption:$enc,failpoint:$fail);$d=openDatabase('lsm-o1',$s,0);
if($action==='seed'){$t=$d->begin();$t->put('a','0');$t->put('b','0');$t->commit();out(['seed'=>$s->createCheckpoint('seed')]);}
elseif($action==='stale'){$t=$d->begin();need($t->get('a')==='0','seed value');$t->put('b','bad');out(['ready'=>true]);gate();try{$t->commit();throw new RuntimeException('missing conflict');}catch(Conflict){out(['conflict'=>true]);}}
elseif($action==='write'){$t=$d->begin();$t->put('a',$argv[4]);$t->commit();out(['ok'=>true]);}
elseif($action==='pin'){$t=$d->begin();$old=$t->get('a');out(['ready'=>true,'old'=>$old]);gate();need(iterator_to_array($t->rows())['a']===$old,'snapshot changed');$t->rollback();out(['ok'=>true]);}
elseif($action==='gc'){out($d->collect(1));}
elseif($action==='compact'){out(['compacted'=>$d->compact()]);}
elseif($action==='crash'){$t=$d->begin();$t->put($argv[5],'visible');out(['tx'=>$t->id]);$t->commit();throw new RuntimeException('failpoint not reached');}
elseif($action==='status'){out(Operations::transactionStatus($s,$argv[4]));}
elseif($action==='ledger-snapshot'){
 // Test-only introspection: verify exactly the SQL snapshot, not a later HEAD.
 $sql=GrugletDB\openSql($s,'lsm-o1',0);$sql->beginTransaction();
 try{$tx=(new ReflectionProperty($sql,'tx'))->getValue($sql);need($tx instanceof Transaction && $tx->snapshot!==null,'SQL snapshot');
 $accounts=$sql->query('SELECT * FROM account ORDER BY id')->rows;$ledger=$sql->query('SELECT * FROM ledger ORDER BY id')->rows;
 out(['accounts'=>$accounts,'ledger'=>$ledger,'integrity'=>Integrity::check($d,true,$tx->snapshot)]);}
 finally{$sql->rollback();}
}
elseif($action==='verify'){$t=$d->begin();$rows=iterator_to_array($t->rows());$t->rollback();$old=new Transaction($d,$argv[4]);$historical=iterator_to_array($old->rows());$old->rollback();out(['rows'=>$rows,'historical'=>$historical,'integrity'=>Integrity::check($d,false)['ok']]);}
else throw new InvalidArgumentException('action');
