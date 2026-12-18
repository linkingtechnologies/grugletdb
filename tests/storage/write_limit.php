<?php
declare(strict_types=1);
require __DIR__.'/../../src/Database.php';
use GrugletDB\{LocalStore,StorageError,UnknownCommit,Aes256Gcm};use function GrugletDB\openDatabase;
[$script,$dir,$engine,$action]=$argv;
$enc=getenv('GRUGLETDB_TEST_KEY_FILE');$s=new LocalStore($dir,encryption:$enc?Aes256Gcm::fromKeyFile($enc):null);$d=openDatabase($engine,$s,0);
if($action==='seed'){$t=$d->begin();$t->put('old','safe');$t->commit();echo $s->head(),"\n";exit;}
if($action==='fault'){$t=$d->begin();$t->put('new',str_repeat('x',32768));try{$t->commit();throw new LogicException('Unexpected successful commit under OS file-size limit');}catch(StorageError $e){echo json_encode(['type'=>get_class($e),'error'=>$e->getMessage()]),"\n";exit;}}
if($action==='verify'){$t=$d->begin();if($t->get('old')!=='safe'||$t->get('new')!==null)throw new RuntimeException('Partial publication');$t->rollback();echo $s->head(),"\n";exit;}
throw new InvalidArgumentException('action');
