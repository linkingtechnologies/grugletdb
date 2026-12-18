<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/GrugletDB.php';
use GrugletDB\{LocalStore,LocalBatchPolicy,Aes256Gcm,Integrity,UnknownCommit,StorageError};
use function GrugletDB\openDatabase;
$n=0;function ck($ok,$msg){global $n;if(!$ok)throw new RuntimeException($msg);$n++;}
foreach([[0,0,0],[1,1,0],[2,1,1000],[7,1048575,1000],[8,0,250],[15,0,250],[16,0,0],[2,1048576,250],[2,2097152,0],[64,0,0]] as [$depth,$bytes,$want])ck(LocalBatchPolicy::windowUs($depth,$bytes)===$want,'pressure boundary');
foreach([[-1,0],[1,-1]] as $bad){try{LocalBatchPolicy::windowUs(...$bad);throw new RuntimeException('invalid pressure');}catch(InvalidArgumentException){ck(true,'invalid pressure');}}
foreach(['plain','encrypted'] as $mode)foreach([true,false] as $fast){$dir=$argv[1].'/'.$mode.'/'.(int)$fast;$enc=$mode==='encrypted'?new Aes256Gcm(str_repeat('B',32)):null;$s=new LocalStore($dir,encryption:$enc,fastLocalGroup:$fast,adaptiveLocalGroup:true);$d=openDatabase('lsm-o1',$s,0);$t=$d->begin();$t->put('one','v');$id=$t->id;$t->commit();ck($d->committed($id)===true,'durable transaction');ck($s->groupMetrics['requested_wait_us']===0,'no artificial delay lone writer');$direct=$fast||PHP_OS_FAMILY==='Windows';ck($s->groupMetrics['direct_groups']===($direct?1:0),'direct path');ck($s->groupMetrics['collected_requests']===($direct?0:1),'queued collection');ck(Integrity::check($d,false)['ok'],'integrity');
 $fail=new LocalStore($dir,encryption:$enc,failpoint:static function($stage){if($stage==='after_head_rename')throw new StorageError('injected');},adaptiveLocalGroup:true);$db=openDatabase('lsm-o1',$fail,0);$t=$db->begin();$t->put('unknown','value');$id=$t->id;try{$t->commit();throw new RuntimeException('missing unknown');}catch(UnknownCommit){ck(true,'unknown');}ck($d->committed($id)===true,'unknown recovered');}
echo "batch policy and runtime: $n checks PASS\n";
