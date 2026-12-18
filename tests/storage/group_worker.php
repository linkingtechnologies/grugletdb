<?php
declare(strict_types=1);
require __DIR__.'/../../src/Database.php';
use GrugletDB\{LocalStore,Conflict,UnknownCommit};
use function GrugletDB\openDatabase;
[$script,$dir,$key,$stage,$go]=$argv;
$hook=$stage==='none'?null:static function($at)use($stage,$go){
    if($at==='before_group_collect'){echo "COLLECT\n";fflush(STDOUT);while(!is_file($go)){clearstatcache(true,$go);usleep(500);}}
    if($at===$stage){echo "PAUSED\n";fflush(STDOUT);while(true)usleep(100000);}
};
$keyfile=getenv('GRUGLETDB_TEST_KEY_FILE');$encryption=$keyfile?GrugletDB\Aes256Gcm::fromKeyFile($keyfile):null;
$db=openDatabase(getenv('GRUGLETDB_TEST_ENGINE')?:'lsm-group',new LocalStore($dir,true,$hook,$encryption,adaptiveLocalGroup:getenv('GDB_ADAPTIVE_TEST')!=='0'),0);$t=$db->begin();$t->put($key,(string)((int)$t->get($key)+1));echo $t->id."\n";fflush(STDOUT);
try{$h=$t->commit();echo json_encode(['status'=>'ok','head'=>$h,'id'=>$t->id,'committed'=>$db->committed($t->id)])."\n";}catch(Conflict){echo json_encode(['status'=>'conflict','id'=>$t->id])."\n";}
