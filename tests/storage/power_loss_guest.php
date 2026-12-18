<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
// Disposable test guest only. Single writer, two atomic KV keys per intent.
require __DIR__.'/../../src/Integrity.php';
use GrugletDB\{LocalStore,Aes256Gcm,Integrity};use function GrugletDB\openDatabase;
$action=$argv[1]??'';$dir=$argv[2]??'';if($dir==='')throw new InvalidArgumentException('database path required');
if($action==='write'&&file_exists($dir))throw new RuntimeException('Use a new disposable database path');
if($action==='scan'&&!is_dir($dir))throw new RuntimeException('Guest database missing');
$key=getenv('GRUGLETDB_TEST_KEY_FILE');$s=new LocalStore($dir,encryption:$key?Aes256Gcm::fromKeyFile($key):null);$db=openDatabase('lsm-o1',$s,32);
function emit(array $v):void{echo json_encode($v,JSON_THROW_ON_ERROR),"\n";fflush(STDOUT);}
if($action==='write'){
 emit(['ready'=>true]);$last=0;
 while(($line=fgets(STDIN))!==false){$v=json_decode($line,true,flags:JSON_THROW_ON_ERROR);$id=$v['id']??null;$payload=$v['payload']??null;
  if(!is_int($id)||$id!==$last+1||!is_string($payload)||!preg_match('/\A[0-9a-f]{64}\z/D',$payload))throw new RuntimeException('Invalid intent');
  $t=$db->begin();$k=sprintf('%012d',$id);$t->put('a:'.$k,$payload);$t->put('b:'.$k,hash('sha256','pair:'.$payload));$t->commit();$last=$id;
  emit(['ack'=>$id]);
 }
}elseif($action==='scan'){
 $t=$db->begin();$rows=iterator_to_array($t->rows());$t->rollback();emit(['rows'=>$rows,'integrity'=>Integrity::check($db,false)]);
}else throw new InvalidArgumentException('write or scan');
