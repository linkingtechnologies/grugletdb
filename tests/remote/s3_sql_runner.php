<?php
declare(strict_types=1);
require __DIR__.'/../../src/Sql.php';
use GrugletDB\{MemoryStore,LocalStore};
use GrugletDB\Sql\{Blob,Values};
use function GrugletDB\openSql;
$input=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
$remote=getenv('GRUGLETDB_M7_ENDPOINT');
if($remote)require_once __DIR__.'/../../src/Remote/S3Store.php';
$out=[];$keyfile=getenv('GRUGLETDB_TEST_KEY_FILE');$encryption=$keyfile?GrugletDB\Aes256Gcm::fromKeyFile($keyfile):null;
foreach($input as $case){
    if($remote){$signer=new GrugletDB\S3Signer('TESTACCESS','test-secret-not-a-real-key','test-session','us-east-1');$transport=new GrugletDB\S3HttpTransport($signer,$remote,'test-bucket',10,true);$db=openSql(new GrugletDB\S3Store($transport,($argv[1]??'sql').'/'.$case['id'],$encryption,true,rangePacks:(bool)getenv('GRUGLETDB_TEST_COORDINATION')),engine:getenv('GRUGLETDB_TEST_COORDINATION')?'lsm-packed':'lsm-group',compactThreshold:0);}
    else $db=openSql(isset($argv[1])?new LocalStore($argv[1].'/'.$case['id'],encryption:$encryption):new MemoryStore());
    $result=[];
    foreach($case['steps'] as $step){
        if(is_string($step))$step=['sql'=>$step];
        try{
            $params=$step['params']??[];foreach($params as $k=>$v)if(is_array($v)&&array_key_exists('blob',$v))$params[$k]=new Blob(hex2bin($v['blob']));
            $r=$db->execute($step['sql'],$params);
            $result[]=['status'=>'ok','rows'=>array_map(fn($row)=>array_map(Values::tag(...),$row),$r->rows),'affected'=>$r->affected,'plan'=>$r->plan];
        }catch(Throwable $e){$result[]=['status'=>'error','class'=>get_class($e),'message'=>$e->getMessage()];}
    }
    if($db->inTransaction())$db->rollback();
    $out[]=['id'=>$case['id'],'steps'=>$result];
}
echo json_encode($out,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),"\n";
