<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/Integrity.php';
use GrugletDB\{LocalStore,Aes256Gcm,StorageError,UnknownCommit,Integrity};use function GrugletDB\openDatabase;
[$script,$dir,$engine,$action]=$argv;$key=getenv('GRUGLETDB_TEST_KEY_FILE');$enc=$key?Aes256Gcm::fromKeyFile($key):null;
$s=new LocalStore($dir,encryption:$enc);$d=openDatabase($engine,$s,0);
if($action==='seed'){$t=$d->begin();$t->put('old','confirmed');$t->commit();echo $s->head(),"\n";}
elseif($action==='fault'){$t=$d->begin();$t->put('new',str_repeat('x',524288));try{$t->commit();throw new LogicException('Unexpected commit with full disk');}catch(StorageError|UnknownCommit $e){echo json_encode(['type'=>get_class($e),'message'=>$e->getMessage()]),"\n";}}
elseif($action==='verify'){$t=$d->begin();if($t->get('old')!=='confirmed'||$t->get('new')!==null)throw new RuntimeException('Partial publication');$t->rollback();if(!Integrity::check($d,false)['ok'])throw new RuntimeException('Integrity');echo $s->head(),"\n";}
elseif($action==='retry'){$t=$d->begin();$t->put('new',str_repeat('x',524288));$t->commit();$t=$d->begin();if($t->get('old')!=='confirmed'||$t->get('new')!==str_repeat('x',524288))throw new RuntimeException('Bad retry');$t->rollback();echo json_encode(Integrity::check($d,false)),"\n";}
else throw new InvalidArgumentException('action');
