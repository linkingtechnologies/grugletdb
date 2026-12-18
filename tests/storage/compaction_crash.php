<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/GrugletDB.php';
use GrugletDB\{LocalStore,Aes256Gcm,Integrity,Transaction};
use function GrugletDB\openDatabase;
[$script,$dir,$mode,$action]=$argv;
$fail=in_array($action,['crash','rebase'],true)?static function($stage)use($argv){
 static $counts=[];
 $counts[$stage]=($counts[$stage]??0)+1;
 [$target,$nth]=array_pad(explode(':',$argv[4],2),2,'1');
 if($stage===$target && $counts[$stage]===(int)$nth){echo "READY\n";fflush(STDOUT);if($argv[3]==='crash'){while(true)usleep(100000);}else{while(!is_file($argv[5])){clearstatcache(true,$argv[5]);usleep(1000);}}}
}:null;
$s=new LocalStore($dir,encryption:$mode==='encrypted'?new Aes256Gcm(str_repeat('M',32)):null,failpoint:$fail,compactionByteBudget:(int)(getenv('GDB_BYTE_TEST')?:0));$d=openDatabase('lsm-o1',$s,0);
function expected(bool $updated):array{$r=[];for($i=0;$i<4000;$i++)$r[sprintf('k%05d',$i)]=str_repeat('a',64);if($updated)for($i=0;$i<7;$i++)for($j=0;$j<($i%2?24:1);$j++){$k=sprintf('k%05d',$i*50+$j);if($j===0)unset($r[$k]);else $r[$k]='new'.$i;}return $r;}
if($action==='seed'){$t=$d->begin();foreach(expected(false) as $k=>$v)$t->put($k,$v);$t->commit();$seed=$s->createCheckpoint('seed');for($i=0;$i<7;$i++){$t=$d->begin();for($j=0;$j<($i%2?24:1);$j++){$k=sprintf('k%05d',$i*50+$j);if($j===0)$t->delete($k);else $t->put($k,'new'.$i);}$t->commit();}echo json_encode(['seed'=>$seed,'head'=>$s->head()]);}
elseif($action==='crash'){if(!$d->compact(8,true))throw new RuntimeException('compaction not run');throw new RuntimeException('failpoint not reached');}
elseif($action==='rebase'){
 if(!$d->compact(8,true))throw new RuntimeException('rebase not published');
 echo json_encode(['head'=>$s->head(),'runs'=>count($d->state($s->head())['runs'])]);
}
elseif($action==='writer'){
 $t=$d->begin();$t->put('k00000','recreated');$t->delete('k03999');$t->put('z-new','writer');$id=$t->id;$h=$t->commit();
 echo json_encode(['head'=>$h,'id'=>$id]);
}
elseif($action==='verify-rebase'){
 $want=expected(true);$want['k00000']='recreated';unset($want['k03999']);$want['z-new']='writer';ksort($want,SORT_STRING);
 $t=$d->begin();$ok=iterator_to_array($t->rows())===$want;$t->rollback();
 $old=new Transaction($d,$argv[4]);$ok=$ok&&iterator_to_array($old->rows())===expected(false);$old->rollback();
 $ok=$ok&&$d->committed($argv[5])===true&&Integrity::check($d,false)['ok'];
 $s->deleteCheckpoint('seed');$d->compact();$g=$d->collect(1);
 $t=$d->begin();$ok=$ok&&!$g['busy']&&iterator_to_array($t->rows())===$want;$t->rollback();
 $ok=$ok&&Integrity::check($d,false)['ok'];echo json_encode(['ok'=>$ok]);
}
elseif($action==='verify'){
 $head=$s->head();$runs=count($d->state($head)['runs']);$t=$d->begin();$ok=iterator_to_array($t->rows())===expected(true);$t->rollback();
 $old=new Transaction($d,$argv[4]);$ok=$ok&&iterator_to_array($old->rows())===expected(false);$old->rollback();$g=$d->collect(1);$ok=$ok&&!$g['busy']&&Integrity::check($d,false)['ok'];
 $old=new Transaction($d,$argv[4]);$ok=$ok&&iterator_to_array($old->rows())===expected(false);$old->rollback();$s->deleteCheckpoint('seed');$d->compact();$d->collect(1);$t=$d->begin();$ok=$ok&&iterator_to_array($t->rows())===expected(true);$t->rollback();$ok=$ok&&Integrity::check($d,false)['ok'];echo json_encode(['head'=>$head,'runs'=>$runs,'ok'=>$ok,'gc'=>$g]);
}else throw new InvalidArgumentException('action');
