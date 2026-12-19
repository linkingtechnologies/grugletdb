<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/Remote/Remote.php';
use GrugletDB\{S3Store,S3HttpTransport,S3Signer,Aes256Gcm,Conflict,Operations};
use function GrugletDB\{openDatabase,openSql};
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);echo "PASS $label\n";}
[$script,$mode,$v]=$argv;$prefix='m124d-'.$mode.'-'.$v;
$h=new S3HttpTransport(S3Signer::fromEnvironmentVariables('us-east-1'),getenv('M124B_ENDPOINT'),'test-bucket',10,true);
$enc=$mode==='encrypted'?new Aes256Gcm(hash('sha256','test-only-'.$prefix,true)):null;
function make($h,$prefix,$enc,$v,$create=false,$adaptive=true){return new S3Store($h,$prefix,$enc,create:$create,rangePacks:true,transactionReaderLimit:1,adaptivePolling:$adaptive);}
$s=make($h,$prefix,$enc,$v,true);$sql=openSql($s,'lsm-o1',0);$sql->execute('CREATE TABLE ledger (id INTEGER PRIMARY KEY, v TEXT)');
$hold=openDatabase('lsm-o1',$s,0)->begin();$stats=[];
foreach([false,true] as $adaptive){$p=make($h,$prefix,$enc,$v,false,$adaptive);$db=openDatabase('lsm-o1',$p,0);$before=$p->controlContentionStatus();$t=hrtime(true);
 try{$db->begin();throw new RuntimeException('pin limit ignored');}catch(Conflict){ck(true,'bounded admission conflict '.(int)$adaptive);}
 $m=$p->controlContentionStatus();$stats[(int)$adaptive]=['reads'=>$m['head_reads']-$before['head_reads'],'waits'=>$m['reader_sleeps'],'wait_us'=>$m['reader_wait_us'],'elapsed_ms'=>(hrtime(true)-$t)/1e6];
 ck(count($s->control()['readers'])===1,'live pin preserved');ck(!$p->unresolvedReaderPins,'no uncertain registration');
 ck(str_contains(Operations::prometheus($db),'grugletdb_control_contention_head_reads_total'),'metrics exported');}
ck($stats[1]['reads']<$stats[0]['reads'],'adaptive saturated admission reads fewer HEADs');ck($stats[1]['waits']>0&&$stats[0]['waits']===0,'toggle controls adaptive wait');
$hold->rollback();$sql->execute('INSERT INTO ledger VALUES (?,?)',[1,'once']);ck($sql->query('SELECT id,v FROM ledger')->rows===[[1,'once']],'exact SQL result');
ck($s->lifecycleStatus()['barrier_ready_at_observation'],'maintenance ready');ck($s->controlContentionStatus()['collection_windows']>0,'collection window recorded');
echo json_encode($stats),"\n";
