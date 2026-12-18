<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/GrugletDB.php';
use GrugletDB\{LocalStore,Operations,Aes256Gcm,Conflict,UnknownCommit,StorageError};
use function GrugletDB\{openDatabase,openSql};
$n=0;function ck($v,$msg){global $n;if(!$v)throw new RuntimeException($msg);$n++;}
function refused(callable $fn):void{try{$fn();throw new RuntimeException('Unexpected mutation');}catch(StorageError){ck(true,'refused');}}
foreach(['plain','encrypted'] as $mode){
 $p=$argv[1].'/'.$mode;$enc=$mode==='encrypted'?new Aes256Gcm(str_repeat('K',32)):null;
 $s=new LocalStore($p,encryption:$enc);$db=openDatabase('lsm-o1',$s,0);
 $sql=openSql($s,'lsm-o1',0);$sql->execute('CREATE TABLE private_table(id INTEGER PRIMARY KEY, private_col TEXT UNIQUE)');$sql->execute('INSERT INTO private_table VALUES(1,?)',['PRIVATE_PAYLOAD']);
 $t=$db->begin();$t->put('private_key','PRIVATE_PAYLOAD');$id=$t->id;$t->commit();
 $t=$db->begin();$t->get('private_key');$t->commit();
 $a=$db->begin();$b=$db->begin();$a->put('private_key','first');$b->put('private_key','second');$a->commit();try{$b->commit();throw new RuntimeException('Conflict absent');}catch(Conflict){ck(true,'conflict');}
 $t=$db->begin();$t->rollback();
 $s->createCheckpoint('private_checkpoint');$inspect=LocalStore::forInspection($p,$enc);
 $snapshot=static function()use($p){$out=[];$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($p,FilesystemIterator::SKIP_DOTS));foreach($it as $e){if($e->isFile())$out[substr($e->getPathname(),strlen($p))]=[hash_file('sha256',$e->getPathname()),$e->getMTime()];}ksort($out);return $out;};
 $before=$snapshot();$r=Operations::inspect($inspect);ck($r['status']==='ok'&&$r['encrypted']===($enc!==null),'health');ck($r['engine']==='lsm-binary','engine');
 $r=Operations::inspect($inspect,'verify');ck($r['integrity']['rows']===1&&$r['integrity']['sql_checked'],'verify');
 $r=Operations::inspect($inspect,'quick');ck(!$r['integrity']['sql_checked'],'quick');
 $r=Operations::inspect($inspect,'inspect');ck($r['checkpoint_count']===1&&$r['inventory']['complete']&&$r['inventory']['object_files']>0,'inventory');
 $r=Operations::inspect($inspect,'inspect',1);ck(!$r['inventory']['complete']&&$r['inventory']['entries_examined']===1,'bounded inventory');
 foreach(['PRIVATE_PAYLOAD','private_key','private_table','private_col','private_checkpoint',$p,$id] as $secret)ck(!str_contains(json_encode($r),$secret),'redaction');
 refused(fn()=>$inspect->put('bad'));refused(fn()=>$inspect->publish(fn()=>throw new RuntimeException('callback invoked')));refused(fn()=>$inspect->compareAndSwap(null,str_repeat('0',64)));refused(fn()=>$inspect->collect(fn()=>[]));refused(fn()=>$inspect->createCheckpoint('new'));refused(fn()=>$inspect->durableHead());refused(fn()=>$inspect->withKeyLock('key',fn()=>null));refused(fn()=>$inspect->tryCompaction(fn()=>true));refused(fn()=>$inspect->groupPublish([],fn()=>[]));
 ck($snapshot()===$before,'inspection byte and mtime invariant');
 $m=Operations::metrics($db);ck($m['scope']==='instance','scope');ck($m['counters']['transaction']['opened']===5,'opened');ck($m['counters']['transaction']['write_commits']===2,'writes');ck($m['counters']['transaction']['read_only_commits']===1,'read');ck($m['counters']['transaction']['conflicts']===1,'conflicts');ck($m['counters']['transaction']['rollbacks']===1,'rollback');
 $db->maintenanceError='PRIVATE_PAYLOAD';$db->transactionMetrics['PRIVATE_PAYLOAD']=123;$metrics=Operations::prometheus($db);ck(str_contains($metrics,'grugletdb_transaction_write_commits_total 2'),'prometheus');ck(str_contains($metrics,'grugletdb_maintenance_error 1')&&!str_contains($metrics,'PRIVATE_PAYLOAD'),'metrics redaction');ck($sql->metrics()['counters']['transaction']['write_commits']===2,'sql metrics');ck(str_contains($sql->prometheusMetrics(),'grugletdb_transaction_write_commits_total 2'),'sql prometheus');
 ck(Operations::transactionStatus($s,$id)['status']==='committed','reconcile');ck(Operations::transactionStatus($s,str_repeat('0',32))['status']==='not_found','not found');ck(!Operations::transactionStatus($s,str_repeat('0',32))['safe_to_retry'],'no retry');ck(Operations::transactionStatus($s,$id,1)['status']==='unknown','bounded scan');
 $fail=new LocalStore($p,encryption:$enc,failpoint:static function($stage){if($stage==='after_head_rename')throw new StorageError('PRIVATE_PAYLOAD');});$f=openDatabase('lsm-o1',$fail,0);$t=$f->begin();$t->put('unknown','value');$uid=$t->id;try{$t->commit();throw new RuntimeException('Unknown absent');}catch(UnknownCommit $e){ck($e->transactionId===$uid,'unknown id');}
 ck(Operations::metrics($f)['counters']['transaction']['unknown_commits']===1,'unknown counter');ck(Operations::transactionStatus($s,$uid)['status']==='committed','unknown recovery');
 $s->deleteCheckpoint('private_checkpoint');$db->collect(1);ck(Operations::transactionStatus($s,$id)['status']==='unknown','pruned history');
 // Corrupt a data object while preserving manifest/descriptor; health is metadata-only.
 $head=$s->head();$state=$db->state($head,true);$block=$state['runs'][0]['blocks'][0]['id'];$file=$p.'/objects/'.$block;$original=file_get_contents($file);file_put_contents($file,str_repeat('X',strlen($original)));ck(Operations::inspect($inspect)['status']==='ok','shallow probe');refused(fn()=>Operations::inspect($inspect,'verify'));file_put_contents($file,$original);
 ck(Operations::inspect($inspect,'verify')['status']==='ok','restored');
}
echo "Operations API: $n checks PASS\n";
