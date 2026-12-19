<?php declare(strict_types=1);
require __DIR__.'/../../src/Remote/S3Store.php';require __DIR__.'/../../src/Integrity.php';require __DIR__.'/../../src/Backup.php';
use GrugletDB\{Aes256Gcm,S3Signer,S3Store,S3HttpTransport,S3Transport,S3Response,Conflict,StorageError,UnknownCommit,UnknownBatchCommit,Transaction,LocalStore,BackupRepository,Integrity,DistributedQueue};
use function GrugletDB\openDatabase;
[$script,$action,$prefix,$mode]=$argv;
$enc=$mode==='encrypted'?new Aes256Gcm(str_repeat('Q',32)):null;
$http=new S3HttpTransport(new S3Signer('TESTACCESS','test-secret-not-a-real-key','test-session','us-east-1'),getenv('GRUGLETDB_M7_ENDPOINT'),'test-bucket',10,true);
$queue=getenv('GRUGLETDB_TEST_INDIVIDUAL')!=='1';
$s=new S3Store($http,$prefix,$enc,create:$action==='init',rangePacks:true);$db=openDatabase('lsm-o1',$s,0);
function ck(bool $b,string $label):void {if(!$b)throw new RuntimeException($label);echo "PASS $label\n";}
function reject(callable $fn,string $class,string $label):void {try{$fn();}catch(Throwable $e){if($e instanceof $class){ck(true,$label);return;}throw $e;}throw new RuntimeException('Expected '.$class.': '.$label);}
function req($db,string $k,string $v):array {$t=$db->begin();$t->put($k,$v);$r=$t->batchRequest($db);$t->rollback();return $r;}
function enq($s,array $r){return $s->withWriter(fn()=>$s->enqueue($r));}
function submit($s,$db,string $k,string $v):array{$r=req($db,$k,$v);enq($s,$r);return $r;}
function get($db,string $k):?string{$t=$db->begin();$v=$t->get($k);$t->rollback();return $v;}
if($action==='init'){
 ck($s->control()['format']==='grugletdb-control-v6'&&$s->head()===null,'empty control');$t=$db->begin();$t->put('seed','original');$t->commit();ck(get($db,'seed')==='original','automatic queued commit');
}elseif($action==='functional'){
  $old=$s->head();$pin=bin2hex(random_bytes(16));ck($s->pinReader($pin)===$old,'atomic reader pin');
 $a=submit($s,$db,'left','1');$b=submit($s,$db,'right','2');$c=submit($s,$db,'left','3');
 enq($s,$a);ck(count($s->control()['queue'])===3,'idempotent pending registration');
 $wrong=$a;$wrong['writes'][0][1]=base64_encode('different');reject(fn()=>enq($s,$wrong),StorageError::class,'different payload same ID rejected');
 $invalid=$a;$invalid['id']=bin2hex(random_bytes(16));$invalid['reads']=[];reject(fn()=>enq($s,$invalid),StorageError::class,'write missing read rejected');
 $p=$s->queueResult($a['id']);ck($p['status']==='pending','pending receipt');ck($db->committed($a['id'])===null,'pending commit reports unknown');reject(fn()=>$s->acknowledge($a['id'],$s->objectId(GrugletDB\Codec::encode($a))),Conflict::class,'pending ack rejected');
 $inventory=$db->remoteReachability();ck($inventory['reader_pins']===1&&$inventory['pending']===3&&!$inventory['deletion_authorized'],'inventory includes pending and reader');
 ck($s->drainQueue($db->planGroup(...))===3,'drains frozen batch');$ar=$s->queueResult($a['id']);$br=$s->queueResult($b['id']);$cr=$s->queueResult($c['id']);
 ck($ar['status']==='ok'&&$br['status']==='ok'&&$ar['head']===$br['head'],'accepted share manifest');ck($cr['status']==='conflict','conflicting receipt');
 ck($db->committed($a['id'])===true&&$db->committed($c['id'])!==true,'committed reconciliation');
 ck($s->control()['owner']===null&&!$s->control()['queue'],'fence released atomically');
 ck(get($db,'left')==='1'&&get($db,'right')==='2','batch values');
 $t=new Transaction($db,$old);ck($t->get('left')===null&&$t->get('seed')==='original','reader old snapshot');$t->rollback();
 ck($s->pinReader($pin)===$old,'reader pin idempotent');reject(fn()=>$s->unpinReader($pin,$s->head()),Conflict::class,'wrong reader root rejected');$s->unpinReader($pin,$old);
 reject(fn()=>$s->acknowledge($a['id'],str_repeat('f',64)),Conflict::class,'wrong receipt identity rejected');
 enq($s,$a);ck($s->queueResult($a['id'])===$ar&&!$s->control()['queue'],'idempotent terminal registration');
 foreach([$a,$b,$c] as $r){$receipt=$s->queueResult($r['id']);$s->acknowledge($r['id'],$receipt['object']);}
 ck($s->queueResult($a['id'])===null,'receipt ack removes receipt');ck($db->committed($a['id'])===true,'committed ID remains in history');
 ck($db->remoteReachability()['manifests']===2,'inventory all history');reject(fn()=>$db->collect(),LogicException::class,'destructive GC disabled');
 ck(DistributedQueue::fits(2097151,1,2097152)&&!DistributedQueue::fits(2097152,1,2097152)&&!DistributedQueue::fits(PHP_INT_MAX,1,PHP_INT_MAX),'overflow-safe resource budget');
 $bad=$s->control();for($i=0;$i<=DistributedQueue::MAX_READERS;$i++)$bad['readers']['t:'.sprintf('%032x',$i)]=['snapshot'=>$s->head()];reject(fn()=>DistributedQueue::validate($bad),StorageError::class,'reader capacity validation');

 $a=$db->begin();$b=$db->begin();$a->put('left','4');$b->put('left','5');$a->commit();reject(fn()=>$b->commit(),Conflict::class,'automatic queue conflict definitive');
 ck(Integrity::check($db,false)['visible_keys']===3,'integrity');
}elseif($action==='worker'){
 $i=(int)$argv[4];$t=$db->begin();$t->put('worker-'.$i,'value-'.$i);echo "READY\n";flush();fgets(STDIN);$t->commit();echo "COMMITTED ".$t->id."\n";
}elseif($action==='verify'){
 for($i=0;$i<(int)$argv[4];$i++)if(get($db,'worker-'.$i)!=='value-'.$i)throw new RuntimeException('missing worker');ck(!($s->control()['queue']??[])&&$s->control()['owner']===null,'queue empty and all workers verified');
}elseif($action==='benchworker'){
 $i=(int)$argv[4];$n=(int)$argv[5];echo "READY\n";flush();fgets(STDIN);
 for($j=0;$j<$n;$j++){$t=$db->begin();$t->put('worker-'.($i*$n+$j),'value-'.($i*$n+$j));$t->commit();}echo "COMMITTED\n";
}elseif($action==='benchverify'){
 for($i=0;$i<(int)$argv[4];$i++)if(get($db,'worker-'.$i)!=='value-'.$i)throw new RuntimeException('missing worker');
 $h=$s->head();$groups=[];while($h!==null){$m=GrugletDB\Codec::decode($s->get($h));$groups[]=count($m['txs']??(isset($m['tx'])?[$m['tx']]:[]));$h=$m['parent'];}array_pop($groups);echo json_encode(['groups'=>count($groups),'max_batch'=>max($groups),'commits'=>array_sum($groups)])."\n";
}elseif($action==='enqueuecrash'){
 $r=submit($s,$db,'crashed','persisted');echo $r['id']."\n";flush();sleep(60);
}elseif($action==='recover'){
 $id=$argv[4];ck($s->queueResult($id)['status']==='pending','crashed submitter remains queued');$s->drainQueue($db->planGroup(...));ck($s->queueResult($id)['status']==='ok'&&get($db,'crashed')==='persisted','orphan request committed after crash');
}elseif($action==='enqueuefault'){
 $r=req($db,'enqueue-fault','value');echo "READY\n";flush();fgets(STDIN);
 reject(fn()=>enq($s,$r),UnknownCommit::class,'ambiguous enqueue');$after=$argv[4]==='after';ck(in_array($s->queueResult($r['id'])['status']??null,[null,'pending'],true),'registration reconciled');
 // Resubmit the identical payload only before acknowledgment (not a new transaction).
 enq($s,$r);$s->drainQueue($db->planGroup(...));ck($s->queueResult($r['id'])['status']==='ok'&&get($db,'enqueue-fault')==='value','identical request resolves once');
}elseif($action==='fault'){
 $a=submit($s,$db,'fault','value');$proxy=new class($http) implements S3Transport {public int $n=0;public function __construct(private S3Transport $inner){} public function request(string $method,string $key,array $headers=[],string $body=''):S3Response {if($method==='PUT'&&str_ends_with($key,'/HEAD')&&++$this->n===3){echo "READY\n";flush();fgets(STDIN);}return $this->inner->request($method,$key,$headers,$body);}};
 $other=new S3Store($proxy,$prefix,$enc,rangePacks:true);$d2=openDatabase('lsm-o1',$other,0);
 reject(fn()=>$other->drainQueue($d2->planGroup(...)),UnknownBatchCommit::class,'ambiguous queue publication');$after=$argv[4]==='after';$r=$s->queueResult($a['id']);ck($r['status']===($after?'ok':'pending'),'receipt follows publication');ck($db->committed($a['id'])===($after?true:null),'head follows receipt or remains unresolved');
 if($after)ck(get($db,'fault')==='value','value recovered');
}elseif($action==='inventory-corrupt'){
 $r=submit($s,$db,'corrupt','value');echo $s->control()['queue']['t:'.$r['id']]['object']."\n";flush();fgets(STDIN);reject(fn()=>$db->remoteReachability(),StorageError::class,'corrupt pending object detected');
}else throw new RuntimeException('action');
