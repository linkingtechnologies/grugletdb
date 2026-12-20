<?php
declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
// Like tests/sql/case_runner.php, behind the sql92-entry dialect: reads [{id, steps}] on stdin, writes plain rows.
require __DIR__.'/../../src/Sql.php';
use GrugletDB\MemoryStore;
use GrugletDB\Sql\{Sql92Dialect,Values};
use function GrugletDB\openSql;
$input=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
$out=[];
foreach($input as $case){
    $db=openSql(new MemoryStore(),'lsm-o1',0,0,dialect:new Sql92Dialect());
    $result=[];
    foreach($case['steps'] as $sql){
        try{
            $r=$db->execute($sql);
            $result[]=['status'=>'ok','rows'=>array_map(fn($row)=>array_map(fn($v)=>Values::type($v)==='blob'?bin2hex($v->bytes):$v,$row),$r->rows)];
        }catch(Throwable $e){$result[]=['status'=>'error','message'=>$e->getMessage()];}
    }
    $out[]=['id'=>$case['id'],'steps'=>$result];
}
echo json_encode($out,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION),"\n";
