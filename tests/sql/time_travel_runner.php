<?php
declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
// Runs the time travel scenario of tests/sql/time_travel.py: reads {steps} on stdin and the database directory in argv[1].
// A deterministic clock gives every commit its own microsecond, so the Python engine sees the same history.
require __DIR__.'/../../src/Sql.php';
use GrugletDB\{BinaryLsm,Database,DeterministicClock,Instant,LocalStore};
use GrugletDB\Sql\{Connection,MySQLDialect,Sql92Dialect,Values};

$input=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
$store=new LocalStore($argv[1]);
$db=new Database($store,$store,new BinaryLsm($store,packTarget:262144),0,true,0,64,new DeterministicClock());
$connections=['native'=>new Connection($db),'sql92'=>new Connection($db,new Sql92Dialect()),'mysql'=>new Connection($db,new MySQLDialect())];
$marks=[];
$fill=function(string $sql) use (&$marks):string{
    return preg_replace_callback('/\{(snap|ts):(\w+)(?::(-?\d+))?\}/',function($m) use ($marks){
        $mark=$marks[$m[2]];
        return $m[1]==='snap'?$mark['snapshot']:Instant::format($mark['time_us']+(int)($m[3]??0));
    },$sql);
};
$result=[];
foreach($input['steps'] as $step){
    try{
        if(isset($step['mark'])){
            $h=$db->history(1)[0];
            $marks[$step['mark']]=$h;
            $result[]=['status'=>'ok'];
        }elseif(isset($step['cp'])){
            $store->createCheckpoint($step['cp']);
            $result[]=['status'=>'ok'];
        }elseif(isset($step['gc'])){
            $db->collect($step['gc']);
            $result[]=['status'=>'ok'];
        }elseif(isset($step['history'])){
            $h=$db->history($step['history']);
            $chain=true;
            foreach($h as $i=>$e) if(isset($h[$i+1]) && $e['parent']!==$h[$i+1]['snapshot']) $chain=false;
            $result[]=['status'=>'ok','rows'=>[[count($h),array_column($h,'time_us'),array_column($h,'time'),$chain]]];
        }else{
            $r=$connections[$step['dialect']??'native']->execute($fill($step['sql']));
            $result[]=['status'=>'ok','rows'=>array_map(fn($row)=>array_map(fn($v)=>Values::type($v)==='blob'?bin2hex($v->bytes):$v,$row),$r->rows)];
        }
    }catch(Throwable $e){$result[]=['status'=>'error','message'=>$e->getMessage()];}
}
echo json_encode(['steps'=>$result,'marks'=>$marks],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION),"\n";
