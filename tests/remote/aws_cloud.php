<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/Remote/AwsCloud.php';require __DIR__.'/../../src/Remote/S3Store.php';require __DIR__.'/../../src/Integrity.php';
use GrugletDB\{AwsApi,AwsSts,AwsKmsMasterKeyProvider,AwsCloudConfig,S3Signer,RefreshingS3Signer,S3Store,S3HttpTransport,KeyEnvelope,StorageError,Integrity};
use function GrugletDB\{openSql,openDatabase};
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);echo "PASS $label\n";}
function reject(callable $f,string $label):void{try{$f();}catch(StorageError|InvalidArgumentException|RuntimeException $e){ck(true,$label);return;}throw new RuntimeException('Expected rejection: '.$label);}
$mode=$argv[1];$endpoint=getenv('GRUGLETDB_M72_AWS_ENDPOINT');$region='us-east-1';$role='arn:aws:iam::123456789012:role/test/GrugletDB';$arn='arn:aws:kms:us-east-1:123456789012:key/12345678-1234-1234-1234-123456789abc';
$base=new S3Signer('TESTBASEACCESS1234567','base-secret-test-only','base-test-token',$region);
$sts=new AwsSts(new AwsApi($base,$region,'sts',$endpoint));
if($mode==='sts-fail'){reject(fn()=>$sts->assumeRole($role,'grugletdb-test',900,'test:external'),'STS '.$argv[2]);exit;}
if($mode==='kms-fail'){$p=$sts->assumeRole($role,'grugletdb-test',900,'test:external');$kms=new AwsKmsMasterKeyProvider(new AwsApi($p['signer'],$region,'kms',$endpoint),$arn);reject(fn()=>$argv[2]==='decrypt-short'?$kms->unwrapMaster('test-ciphertext',['grugletdb-domain'=>'unit']):$kms->generateWrappedMaster(['grugletdb-domain'=>'unit']),'KMS '.$argv[2]);exit;}
$loads=0;$signer=new RefreshingS3Signer(function()use($sts,$role,&$loads){$loads++;return $sts->assumeRole($role,'grugletdb-test',900,'test:external');},1);
ck($signer->current()===$signer->current()&&$loads===1,'STS issued and cached credentials');
if($mode==='refresh'){sleep(4);ck($signer->current() instanceof S3Signer&&$loads===2,'STS refreshed expired credentials');exit;}
$kms=new AwsKmsMasterKeyProvider(new AwsApi($signer,$region,'kms',$endpoint),$arn);$ctx=['grugletdb-domain'=>'unit','purpose'=>'test'];
$blob=$kms->generateWrappedMaster($ctx);ck(strlen($blob)===48,'KMS wrapped key generated without plaintext');$master=$kms->unwrapMaster($blob,$ctx);ck(strlen($master)===32&&$kms->unwrapMaster($blob,array_reverse($ctx,true))===$master,'KMS exact context, order independent');
reject(fn()=>$kms->unwrapMaster($blob,['grugletdb-domain'=>'wrong','purpose'=>'test']),'KMS mismatched context');
reject(fn()=>$kms->unwrapMaster(str_repeat('x',48),$ctx),'KMS invalid ciphertext');
reject(fn()=>$kms->generateWrappedMaster([]),'KMS empty context refused');
reject(fn()=>new AwsKmsMasterKeyProvider(new AwsApi($signer,$region,'kms',$endpoint),'alias/test'),'KMS alias refused');
reject(fn()=>new AwsApi($base,$region,'kms','http://example.com:1234'),'external HTTP endpoint refused');
reject(fn()=>$sts->assumeRole('invalid','grugletdb-test',900),'invalid role rejected');
$dir=$argv[2];$path=$dir.'/wrapped';KeyEnvelope::createExternalFile($path,$blob);ck((fileperms($path)&0777)===0600&&KeyEnvelope::readExternalFile($path,$dir.'/db')===$blob,'private KMS envelope persisted');
reject(fn()=>KeyEnvelope::createExternalFile($path,$blob),'KMS envelope no overwrite');chmod($path,0644);reject(fn()=>KeyEnvelope::readExternalFile($path,$dir.'/db'),'KMS public envelope refused');chmod($path,0600);symlink($path,$dir.'/link');reject(fn()=>KeyEnvelope::readExternalFile($dir.'/link',$dir.'/db'),'KMS symlink refused');reject(fn()=>KeyEnvelope::readExternalFile($path,$dir),'KMS envelope inside database refused');
$enc=KeyEnvelope::fromExternal($kms,KeyEnvelope::readExternalFile($path,$dir.'/db'),$ctx);$enc2=KeyEnvelope::fromExternal($kms,$blob,$ctx);ck($enc->domain()===$enc2->domain(),'stable encryption domain across KMS unwrap');
$http=new S3HttpTransport($signer,getenv('GRUGLETDB_M72_S3_ENDPOINT'),'test-bucket',10,true);
$s=new S3Store($http,'sts-kms-test',$enc,create:true,rangePacks:true);$db=openSql($s,'lsm-o1',0);
$db->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, v TEXT UNIQUE)');$db->execute('BEGIN');for($i=1;$i<=80;$i++)$db->execute('INSERT INTO t VALUES(?,?)',[$i,'item'.$i.str_repeat('x',500)]);$db->execute('COMMIT');
$other=new S3Store($http,'sts-kms-test',$enc2,rangePacks:true);$o=openSql($other,'lsm-o1',0);ck($o->query('SELECT id FROM t WHERE id=42')->rows===[[42]],'STS signed S3/KMS encrypted SQL reopen');
$raw=openDatabase('lsm-o1',$other,0);ck(Integrity::check($raw,true)['rows']===80,'KMS encrypted remote integrity');

putenv('GRUGLETDB_KMS_WRAPPED_FILE='.$path);putenv('GRUGLETDB_KMS_KEY_ARN='.$arn);putenv('GRUGLETDB_KMS_DOMAIN=unit');putenv('GRUGLETDB_KEY_FILE='.$path);reject(fn()=>AwsCloudConfig::encryption($signer,$region,$dir.'/db'),'ambiguous KMS/local key configuration refused');putenv('GRUGLETDB_KEY_FILE');
ck($loads===1,'STS credentials shared across services');
