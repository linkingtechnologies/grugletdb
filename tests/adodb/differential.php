<?php
/** Adapter differential runner. BLOB results follow ADOdb convention: PHP byte strings. */
$runtime=$argv[1];require $runtime==='--double'?__DIR__.'/contract-double.php':$runtime;
require __DIR__.'/../../drivers/adodb/register.php';
use GrugletDB\Sql\{Blob,Values};
$input=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
$out=[];$keyfile=getenv('GRUGLETDB_TEST_KEY_FILE');$enc=$keyfile?GrugletDB\Aes256Gcm::fromKeyFile($keyfile):null;
foreach($input as $case){
    $db=ADONewConnection('grugletdb');$db->configureStore(fn($p)=>new GrugletDB\LocalStore($p,encryption:$enc),getenv('GRUGLETDB_TEST_ENGINE')?:'lsm-group');
    if(!$db->Connect($argv[2].'/'.$case['id']))throw new RuntimeException($db->ErrorMsg());$db->SetFetchMode(ADODB_FETCH_NUM);
    $steps=[];foreach($case['steps'] as $s){if(is_string($s))$s=['sql'=>$s];$p=$s['params']??[];
        foreach($p as $k=>$v)if(is_array($v)&&array_key_exists('blob',$v))$p[$k]=new Blob(hex2bin($v['blob']));
        $rs=$db->Execute($s['sql'],$p);
        if($rs===false)$steps[]=['status'=>'error','message'=>$db->ErrorMsg()];
        else{$rows=[];while(!$rs->EOF){$row=$rs->FetchRow();$rows[]=array_map(Values::tag(...),$row);}$rs->Close();$steps[]=['status'=>'ok','rows'=>$rows,'affected'=>$db->Affected_Rows()];}
    }$db->Close();$out[]=['id'=>$case['id'],'steps'=>$steps];
}echo json_encode($out,JSON_THROW_ON_ERROR),"\n";
