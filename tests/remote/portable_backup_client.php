<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/Remote/Remote.php';
use GrugletDB\{S3Store,S3HttpTransport,S3Signer,Aes256Gcm,LocalStore,PortableBackup,Codec,Integrity,StorageError,Conflict,RemoteGarbageCollector};
use function GrugletDB\{openDatabase,openSql};
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);echo "PASS $label\n";}
function reject(callable $f,string $label):void{try{$f();}catch(StorageError|Conflict){ck(true,$label);return;}throw new RuntimeException('Unexpected success: '.$label);}
[$script,$action,$prefix,$version,$mode,$path]=$argv;
if(getenv('GRUGLETDB_M123_CONFIRM')==='disposable-synthetic-only'){require_once __DIR__.'/s3_endpoint.php';$http=m123Transport($prefix);}else{$http=new S3HttpTransport(S3Signer::fromEnvironmentVariables('us-east-1'),getenv('M118_ENDPOINT'),'test-bucket',10,true);}
$enc=$mode==='encrypted'?new Aes256Gcm(hash('sha256','test-only-'.$prefix,true)):null;
$arcEnc=$mode==='encrypted'?new Aes256Gcm(hash('sha256','test-only-archive',true)):null;
$s=new S3Store($http,$prefix,$enc,create:in_array($action,['capture','init'],true),rangePacks:true);
$db=openDatabase('lsm-o1',$s,0);$sql=openSql($s,'lsm-o1',0);$token=str_repeat('a',32);
if($action==='init'){ck($s->head()===null,'destination initialized empty');exit;}
$archive=new LocalStore($path,encryption:$arcEnc);$repo=new PortableBackup($archive);
if($action==='capture'){
 $sql->execute('CREATE TABLE ledger (id INTEGER PRIMARY KEY AUTOINCREMENT, v TEXT UNIQUE, b BLOB)');$first=Codec::decode($s->get($s->head()));$firstTx=$first['tx']??($first['txs'][0]??null);
 $sql->execute('INSERT INTO ledger (v,b) VALUES (?,?)',['drop',str_repeat('x',9000)]);
 $sql->execute('UPDATE ledger SET v=? WHERE id=1',['old']);
 $old=$s->pin('old');$sql->execute('UPDATE ledger SET v=? WHERE id=1',['new']);
 $sql->execute('INSERT INTO ledger (v,b) VALUES (?,?)',['second',str_repeat('y',10000)]);$db->compact();
 $orphan=$s->withWriter(fn()=>$s->put('orphan-'.$prefix));$e=$s->acquireGcBarrier($token);$p=RemoteGarbageCollector::plan($db,[$orphan],$e,$token);$s->beginGcIntent($p,$e,$token,$p['digest']);$s->sweepGcTarget($e,$token,$p['digest'],$orphan);$s->finishGcIntent($e,$token,$p['digest']);if($version==='8')$s->releaseGcBarrier($e,$token);
 $sql->execute('UPDATE ledger SET v=? WHERE id=2',['last']);$head=$s->head();$e=$s->acquireGcBarrier($token);$c=$s->control();
 $ret=(int)($argv[6]??0);if($mode==='encrypted'){ $plain=new LocalStore($path.'-plain');reject(fn()=>(new PortableBackup($plain))->capture($db,$e,$token),'encrypted source cannot produce plaintext archive');ck($plain->head()===null,'no downgraded archive published'); }$r=$repo->capture($db,$e,$token,$ret?:null);$cat=$repo->verify();
 ck($s->control()===$c,'source control unchanged during capture');ck($cat['source_head']===$head&&$cat['pins']['cp:old']['manifest_id']===$r['map'][$old],'source head and checkpoint mapped');
 ck($cat['omitted']===0||$ret>0,'only explicit retention omits history');ck($cat['history_truncated']===($cat['omitted']>0),'boundary matches omission');ck($archive->get($r['map'][$head])!==$s->get($head),'manifest bytes remapped');
 reject(fn()=>$repo->capture($db,$e,$token),'published archive cannot be overwritten');$s->releaseGcBarrier($e,$token);
 echo json_encode(['catalog'=>$r['catalog'],'snapshots'=>$r['snapshots'],'omitted'=>$cat['omitted'],'source_head'=>$head,'first_tx'=>$firstTx])."\n";exit;
}
$cat=$repo->verify();$catalog=$archive->head();
if($action==='restore'||$action==='uncertain'){
 reject(fn()=>$repo->restore($s,$catalog,false),'external isolation mandatory');reject(fn()=>$repo->restore($s,str_repeat('0',64),true),'wrong archive digest rejected');
 if($action==='uncertain'){reject(fn()=>$repo->restore($s,$catalog,true),'publication response unknown');exit;}
 $r=$repo->restore($s,$catalog,true);ck($r['head']===$s->head()&&$r['pins']===$s->control()['pins'],'head and checkpoints published atomically');ck($repo->reconcile($s,$catalog)['status']==='published_verified','read-only reconcile succeeds');reject(fn()=>$repo->restore($s,$catalog,true),'restore cannot overwrite nonempty database');echo json_encode($r)."\n";exit;
}
if($action==='reconcile'){echo json_encode($repo->reconcile($s,$catalog))."\n";exit;}
if($action==='verify'){
 ck($sql->query('SELECT id,v FROM ledger ORDER BY id')->rows===[[1,'new'],[2,'last']],'restored SQL rows');$c=$s->control();$old=$c['pins']['cp:old']['manifest_id'];ck(Integrity::check($db,true,$old)['rows']===1,'old checkpoint integrity');ck($c['pins']['cp:old']['created_us']===$cat['pins']['cp:old']['created_us'],'checkpoint time preserved');
 $m=Codec::decode($s->get($s->head()));$a=Codec::decode($archive->get($cat['head']));ck($m['tx']===$a['tx']&&$m['time_us']===$a['time_us']&&($m['txs']??null)===($a['txs']??null),'transaction IDs and time preserved');
 $tx=$m['tx']??($m['txs'][0]??null);if($tx!==null)ck($db->committed($tx)===true,'retained transaction reconciles');ck($db->committed(str_repeat('b',32))===null,'unknown transaction remains unknown');
 if(isset($argv[6])&&$argv[6]!=='')ck($db->committed($argv[6])===($cat['omitted']>0?null:true),'first transaction outcome follows retention');$sql->execute('INSERT INTO ledger (v,b) VALUES (?,?)',['third','z']);ck($sql->query('SELECT id FROM ledger ORDER BY id')->rows===[[1],[2],[3]],'AUTOINCREMENT resumes');ck(Integrity::check($db,true)['rows']===3,'integrity after new writes');exit;
}
throw new RuntimeException('unknown action');
