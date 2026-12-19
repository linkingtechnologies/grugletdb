<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/Remote/S3Store.php';require __DIR__.'/../../src/Remote/AwsCloud.php';require __DIR__.'/../../src/Integrity.php';
use GrugletDB\{S3HttpTransport,S3Store,AwsCloudConfig,Aes256Gcm,Conflict,Integrity,StorageError,UnknownCommit};
use function GrugletDB\{openDatabase,openSql};
function need(string $k):string{$v=getenv($k);if($v===false||$v==='')throw new RuntimeException('Missing '.$k);return $v;}
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);}
function emit(array $r):void{echo json_encode($r,JSON_THROW_ON_ERROR)."\n";flush();}
function ready():void{echo "READY\n";flush();ck(trim((string)fgets(STDIN))==='GO','Missing barrier');}
try{
 ck(PHP_SAPI==='cli'&&getenv('GRUGLETDB_S3_SMOKE_CONFIRM')==='yes','Explicit disposable bucket authorization required');
 [$script,$action,$prefix]=$argv;ck(preg_match('/\A[A-Za-z0-9_-]+(?:\/[A-Za-z0-9_-]+)*\z/D',$prefix)===1&&str_starts_with($prefix,need('GRUGLETDB_S3_TEST_ROOT').'/m116-'),'Invalid test prefix');
 $http=new S3HttpTransport(AwsCloudConfig::signer(need('AWS_REGION')),need('GRUGLETDB_S3_ENDPOINT'),need('GRUGLETDB_S3_BUCKET'),10,getenv('GRUGLETDB_S3_LOOPBACK_HTTP')==='yes');
 $key=$prefix.'/conditional';
 if($action==='preflight'){
  ck($http->request('GET',$key)->status===404,'Missing key must return 404 (check ListBucket permission)');emit(['status'=>'ready']);exit;
 }
 if($action==='create-race'||$action==='replace-race'){
  $id=$argv[3];$headers=['if-none-match'=>'*'];
  if($action==='replace-race'){$r=$http->request('GET',$key);ck($r->status===200,'Read race base');$headers=['if-match'=>$r->etag()];}
  ready();$r=$http->request('PUT',$key,$headers,$id);ck(in_array($r->status,[200,409,412],true),'Unexpected conditional PUT');emit(['id'=>$id,'status'=>$r->status]);exit;
 }
 if($action==='read-probe'){$r=$http->request('GET',$key);ck($r->status===200,'Read probe');emit(['body'=>$r->body,'etag'=>$r->etag()]);exit;}
 if($action==='fault'){
  // Existing signed HTTP test runner arms a single HEAD failure after this barrier.
  $s=new S3Store($http,$prefix,create:false);$d=openDatabase('lsm-o1',$s,0);$t=$d->begin();$t->put('fault','yes');$id=$t->id;ready();
  try{$t->commit();throw new RuntimeException('Expected unknown outcome');}catch(UnknownCommit $e){ck($e->transactionId===$id,'Missing unknown transaction ID');}
  emit(['transaction'=>$id,'committed'=>$d->committed($id)]);exit;
 }
 $mode=$argv[3];$queue=$argv[4]==='queue';ck(in_array($mode,['plain','encrypted'],true),'Invalid mode');
 // Synthetic disposable test only. Key is deliberately deterministic, never use for application data.
 $enc=$mode==='encrypted'?new Aes256Gcm(hash('sha256','M116 synthetic qualification only:'.$prefix,true)):null;
 $s=new S3Store($http,$prefix,$enc,create:$action==='init',rangePacks:true);
 $db=openSql($s,'lsm-o1',0);
 if($action==='init'){$db->execute('CREATE TABLE ledger (id INTEGER PRIMARY KEY, value TEXT UNIQUE)');emit(['status'=>'initialized']);exit;}
 if($action==='worker'){
  $w=(int)$argv[5];$n=(int)$argv[6];$retries=0;$acks=[];ready();
  for($i=0;$i<$n;$i++){
   $id=$w*$n+$i+1;$value='ack-'.$id;
   for($j=0;;$j++){
    try{$db->execute('INSERT INTO ledger VALUES (?,?)',[$id,$value]);$acks[]=$id;break;}
    catch(Conflict $e){if($j>=39)throw $e;$retries++;usleep(random_int(1000,10000));}
    // UnknownCommit intentionally not retried. Fail qualification, retain prefix.
   }
  }emit(['acks'=>$acks,'retries'=>$retries,'http'=>$http->metrics]);exit;
 }
 if($action==='verify'){
  $n=(int)$argv[5];$rows=$db->query('SELECT id, value FROM ledger ORDER BY id')->rows;
  ck(count($rows)===$n,'Row count mismatch');foreach($rows as $i=>$row)ck($row===[$i+1,'ack-'.($i+1)],'Ledger mismatch');
  $raw=openDatabase('lsm-o1',$s,0);$r=Integrity::check($raw,true);ck($r['rows']===$n,'Integrity row count');
  if($queue){$c=$s->control();ck(!$c['queue']&&!$c['receipts']&&$c['owner']===null,'Queue not drained');}
  emit(['rows'=>$n,'integrity'=>'PASS','http'=>$http->metrics]);exit;
 }
 throw new RuntimeException('Unknown action');
}catch(Throwable $e){fwrite(STDERR,'Qualification client failed: '.get_class($e).($e instanceof RuntimeException&&!($e instanceof StorageError)?' (check assertion/configuration)':'')."\n");exit(1);}
