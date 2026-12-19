<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/Remote/Remote.php';
use GrugletDB\{S3Store,S3Transport,S3Response,S3HttpTransport,S3Signer,Aes256Gcm,Conflict,Operations};
use function GrugletDB\openDatabase;
// Inject a competing control mutation immediately before an actual fence CAS.
final class ElectionRace implements S3Transport {
 public bool $injected=false;
 public function __construct(private S3HttpTransport $real,private S3Store $admin,private string $prefix,private string $id){}
 public function request(string $method,string $key,array $headers=[],string $body=''):S3Response{
  if(!$this->injected&&$method==='PUT'&&$key===$this->prefix.'/HEAD'&&isset($headers['if-match'])){
   $c=$this->admin->control();if($c['owner']===null&&isset($c['queue']['t:'.$this->id])){$this->admin->pin('racing-election');$this->injected=true;}
  }return $this->real->request($method,$key,$headers,$body);
 }
}
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);echo "PASS $label\n";flush();}
[$script,$mode,$v,$toggle]=$argv;$adaptive=$toggle==='on';$prefix='m124f-'.$mode.'-'.$v.'-'.$toggle;
$h=new S3HttpTransport(S3Signer::fromEnvironmentVariables('us-east-1'),getenv('M124B_ENDPOINT'),'test-bucket',10,true);
$enc=$mode==='encrypted'?new Aes256Gcm(hash('sha256','test-only-'.$prefix,true)):null;
$s=new S3Store($h,$prefix,$enc,create:true,rangePacks:true,adaptiveGroupCommit:$adaptive);
$db=openDatabase('lsm-o1',$s,0);
function req($db,string $id,string $key,string $value):array{$t=$db->begin();$t->put($key,$value);$r=$t->batchRequest($db);$t->rollback();$r['id']=str_repeat($id,32);return $r;}
// Requests belong to absent producers. Their receipts must remain unacknowledged.
$a=req($db,'1','race','first');$b=req($db,'2','race','second');$c=req($db,'3','other','third');$d=req($db,'f','mine','fourth');
$s->withWriter(function()use($s,$a,$b,$c){foreach([$a,$b,$c] as $r)$s->enqueue($r);});
ck(count($s->control()['queue'])===3,'three absent producers queued');
$m0=$s->controlContentionStatus();$head=$s->withWriter(fn()=>$s->queuedPublish($d,$db->planGroup(...)));$m=$s->controlContentionStatus();
ck(is_string($head)&&$db->committed($d['id'])===true,'caller committed exactly once');
ck($m['drain_batches']-$m0['drain_batches']===1&&$m['drain_transactions']-$m0['drain_transactions']===4,'one batch of four requests');
ck($m['drain_batches_ge4']-$m0['drain_batches_ge4']===1,'batch histogram');
ck(($m['leader_fallbacks']>0)===$adaptive,'absent preferred caller bounded fallback');
ck(($m['leader_deferrals']>0)===$adaptive,'nonpreferred caller initially defers');
$r1=$s->queueResult($a['id']);$r2=$s->queueResult($b['id']);$r3=$s->queueResult($c['id']);
ck(in_array($r1['status'],['ok','conflict'],true)&&in_array($r2['status'],['ok','conflict'],true)&&$r1['status']!==$r2['status'],'OCC conflict and success preserved');
ck($r3['status']==='ok'&&$s->queueResult($d['id'])===null,'only observed own receipt cleaned');
ck(count($s->control()['receipts'])===3,'absent producers receipts remain');
$t=$db->begin();ck(in_array($t->get('race'),['first','second'],true)&&$t->get('other')==='third'&&$t->get('mine')==='fourth','exact values preserved');$t->rollback();
foreach([$a['id']=>$r1,$b['id']=>$r2,$c['id']=>$r3] as $id=>$r)$s->acknowledge($id,$r['object']);
ck($s->lifecycleStatus()['barrier_ready_at_observation'],'maintenance ready after explicit ACK');
$e=req($db,'4','single','single');$s->withWriter(fn()=>$s->queuedPublish($e,$db->planGroup(...)));$m=$s->controlContentionStatus();
ck(($m['leader_preferred_attempts']>0)===$adaptive,'preferred caller can publish');
ck($db->committed($e['id'])===true,'single request committed');
ck(str_contains(Operations::prometheus($db),'grugletdb_control_contention_leader_fallbacks_total'),'metrics exported');
ck($s->lifecycleStatus()['barrier_ready_at_observation'],'final maintenance ready');
$f=req($db,'5','racing','safe');$race=new ElectionRace($h,$s,$prefix,$f['id']);
$client=new S3Store($race,$prefix,$enc,rangePacks:true,adaptiveGroupCommit:$adaptive);
$other=openDatabase('lsm-o1',$client,0);$client->withWriter(fn()=>$client->queuedPublish($f,$other->planGroup(...)));
ck($race->injected&&$client->controlContentionStatus()['drain_election_races']>=1,'stale election ETag rejected');
ck(isset($s->control()['pins']['cp:racing-election']),'concurrent checkpoint retained');
ck($db->committed($f['id'])===true,'raced transaction confirmed in history');
ck($s->lifecycleStatus()['barrier_ready_at_observation'],'no residual pins after election retry');
echo json_encode($m+['race_election_rejections'=>$client->controlContentionStatus()['drain_election_races']]),"\n";
