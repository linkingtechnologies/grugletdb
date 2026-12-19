<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/Remote/Remote.php';require __DIR__.'/../../src/Remote/RecoveryWitness.php';
use GrugletDB\{S3Store,S3HttpTransport,S3Signer,Aes256Gcm,RecoveryWitness,Codec,RemoteGarbageCollector};
use function GrugletDB\{openDatabase,openSql};
[$_, $action,$p,$v,$mode]=$argv;
$h=new S3HttpTransport(S3Signer::fromEnvironmentVariables('us-east-1'),getenv('M125_ENDPOINT'),'test-bucket',10,true);
$enc=$mode==='encrypted'?new Aes256Gcm(hash('sha256','test-only-'.$p,true)):null;
$s=new S3Store($h,$p,$enc,create:$action==='init',rangePacks:true);
$db=openDatabase('lsm-o1',$s,0);$sql=openSql($s,'lsm-o1',0);
$out=match($action){
 'init'=>(function()use($sql){$sql->execute('CREATE TABLE ledger (id INTEGER PRIMARY KEY, v TEXT UNIQUE)');$sql->execute("INSERT INTO ledger VALUES (1,'one')");return ['head'=>true];})(),
 'advance'=>(function()use($sql){$sql->execute("INSERT INTO ledger VALUES (2,'two')");return ['head'=>true];})(),
 'pin'=>['pin'=>$s->pin('recovery-checkpoint')],
 'gc'=>(function()use($s,$db,$v){$id=$s->withWriter(fn()=>$s->put('disposable orphan'));$token=str_repeat('a',32);$e=$s->acquireGcBarrier($token);$plan=RemoteGarbageCollector::plan($db,[$id],$e,$token);$s->beginGcIntent($plan,$e,$token,$plan['digest']);$s->sweepGcTarget($e,$token,$plan['digest'],$id);$s->finishGcIntent($e,$token,$plan['digest']);if($v==='8')$s->releaseGcBarrier($e,$token);return $s->control();})(),
 'barrier'=>['epoch'=>$s->acquireGcBarrier(str_repeat('b',32))],
 'capture'=>RecoveryWitness::capture($db,true,(int)($argv[5]??10000)),
 'unconfirmed'=>RecoveryWitness::capture($db,false),
 'verify'=>RecoveryWitness::verify($db,Codec::decode(file_get_contents($argv[5])),$argv[6],true),
 'rows'=>$sql->query('SELECT id,v FROM ledger ORDER BY id')->rows,
 'control'=>$s->control(),
 default=>throw new RuntimeException('Invalid action')};
echo Codec::encode($out);
