<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
// Reuse the isolated M11.7f fixture and its synthetic test-only key.
require __DIR__.'/../../src/Remote/Remote.php';require __DIR__.'/s3_endpoint.php';
use GrugletDB\{Aes256Gcm,S3Store,Integrity,Conflict};
use function GrugletDB\{openDatabase,openSql};
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);}
[$script,$prefix,$mode,$op,$w,$n]=$argv;
ck(in_array($mode,['plain','encrypted'],true)&&preg_match('/^[0-9]+$/D',$w)===1&&preg_match('/^[0-9]+$/D',$n)===1,'invalid workload arguments');$w=(int)$w;$n=(int)$n;ck($n>=1&&$n<=100,'invalid transaction count');
$h=m123Transport($prefix);$enc=$mode==='encrypted'?new Aes256Gcm(hash('sha256','M117e test only'.$prefix,true)):null;
$s=new S3Store($h,$prefix,$enc,create:false,rangePacks:true);
$sql=openSql($s,'lsm-o1',0);$db=openDatabase('lsm-o1',$s,0);
if($op==='worker'){
 ck($w<8&&$s->control()['gc_intent']!==null,'intent required');echo "READY\n";flush();ck(trim((string)fgets(STDIN))==='GO','missing barrier');$acks=[];$retries=0;
 for($i=0;$i<$n;$i++){
  $id=100+$w*$n+$i;
  for($j=0;;$j++){
   try{$sql->execute('INSERT INTO ledger VALUES (?,?)',[$id,'parallel-'.$id]);$acks[]=$id;break;}
   catch(Conflict $e){if($j>=39)throw $e;$retries++;usleep(random_int(1000,10000));}
   // UnknownCommit intentionally not retried.
  }
 }
 ck($s->control()['gc_intent']!==null,'intent cleared before ACK collection');echo json_encode(['acks'=>$acks,'retries'=>$retries],JSON_THROW_ON_ERROR)."\n";exit;
}
ck($op==='verify'&&$w>=2&&$w<=8,'invalid verification');$c=$s->control();ck($c['gc_intent']===null,'intent not cleared');
$rows=$sql->query('SELECT id,v FROM ledger ORDER BY id')->rows;ck(count($rows)===$w*$n+1&&$rows[0]===[1,'after'],'ledger row count or initial value');
for($i=0;$i<$w*$n;$i++)ck($rows[$i+1]===[100+$i,'parallel-'.(100+$i)],'ledger mismatch');
ck(Integrity::check($db,true)['rows']===$w*$n+1,'integrity');$old=$c['pins']['cp:old']['manifest_id'];ck(Integrity::check($db,true,$old)['rows']===1,'checkpoint integrity');
ck(!$c['queue']&&!$c['receipts']&&!$c['writers']&&!$c['readers']&&$c['owner']===null,'registrations not drained: '.json_encode(['queue'=>count($c['queue']),'receipts'=>count($c['receipts']),'writers'=>count($c['writers']),'readers'=>count($c['readers']),'owner'=>$c['owner']!==null]));echo json_encode(['rows'=>$w*$n+1,'checkpoint_rows'=>1,'integrity'=>'PASS'],JSON_THROW_ON_ERROR)."\n";
