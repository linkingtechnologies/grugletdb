<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/GrugletDB.php';
use GrugletDB\{LocalStore,Aes256Gcm,Integrity};use function GrugletDB\openDatabase;
[$script,$dir,$mode,$action]=$argv;$s=new LocalStore($dir,encryption:$mode==='encrypted'?new Aes256Gcm(str_repeat('q',32)):null);$d=openDatabase('lsm-o1',$s,0);
if($action==='seed'){$t=$d->begin();$t->put('a','old');$t->put('b','old');$t->commit();echo "READY\n";exit;}
if($action==='write'){$t=$d->begin();$t->put('a','new');$t->put('b','new');echo $t->id,"\n";fflush(STDOUT);putenv('GRUGLET_IO_TRACE='.$argv[4]);putenv('GRUGLET_IO_OP='.$argv[5]);putenv('GRUGLET_IO_PATH='.$argv[6]);putenv('GRUGLET_IO_NTH='.$argv[7]);$t->commit();putenv('GRUGLET_IO_TRACE');echo json_encode(['direct'=>$s->groupMetrics['direct_groups'],'queued'=>$s->groupMetrics['queued_requests']]),"\n";exit;}
$t=$d->begin();$v=[$t->get('a'),$t->get('b')];$t->rollback();$c=$d->committed($argv[4]);$ok=Integrity::check($d,false)['ok'];$t=$d->begin();$t->put('c','retry');$t->commit();echo json_encode(compact('v','c','ok')),"\n";
