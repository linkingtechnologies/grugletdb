<?php
declare(strict_types=1);
require __DIR__.'/../../src/Backup.php';
use GrugletDB\{Aes256Gcm,BackupRepository,LocalStore};
use function GrugletDB\openDatabase;
[$script,$mode,$root]=$argv;$key=getenv('GRUGLETDB_TEST_KEY_FILE');$enc=$key?Aes256Gcm::fromKeyFile($key):null;
$src=new LocalStore($root.'/db',encryption:$enc);$db=openDatabase('lsm-o1',$src,0);
$pause=$mode==='pause-before'?'before_head_rename':($mode==='pause-after'?'after_head_rename':null);
$repo=null;if(!in_array($mode,['write','source-gc','compact'],true)){$archive=new LocalStore($root.'/archive',failpoint:$pause===null?null:static function($phase)use($pause){if($phase===$pause){echo "READY\n";fflush(STDOUT);while(true)usleep(100000);}},encryption:$enc);$repo=new BackupRepository($archive);}
$result=match($mode){
    'init'=>(function()use($src,$db,$repo){$t=$db->begin();$t->put('key1','one');$t->commit();$src->createCheckpoint('anchor');return $repo->capture($db);})(),
    'write'=>(function()use($db,$argv){$t=$db->begin();$t->put($argv[3],$argv[4]);return ['snapshot'=>$t->commit()];})(),
    'pause-before','pause-after','incremental'=>$repo->capture($db,true),
    'source-gc'=>$db->collect(1),
    'compact'=>['compacted'=>$db->compact(),'snapshot'=>$src->head()],
    'archive-gc'=>$repo->collect(),
    'entries'=>$repo->entries(),
    'verify'=>$repo->verify(),
    'restore'=>(function()use($root,$repo,$enc,$argv){$dest=new LocalStore($root.'/restored-'.($argv[3]??'latest'),encryption:$enc);$repo->restore($dest,$argv[3]??null);$tx=openDatabase('lsm-o1',$dest,0)->begin();try{return iterator_to_array($tx->rows());}finally{$tx->rollback();}})(),
    default=>throw new RuntimeException('mode')
};
echo json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
