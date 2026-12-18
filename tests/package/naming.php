<?php
declare(strict_types=1);
require __DIR__.'/../../src/GrugletDB.php';
use GrugletDB\{Environment,LocalStore,MemoryStore,Aes256Gcm,KeyEnvelope};
$n=0;function ck($b,$msg){global $n;if(!$b)throw new RuntimeException($msg);++$n;echo "PASS $msg\n";}
function reject(callable $f,string $msg):void{try{$f();}catch(RuntimeException $e){ck(true,$msg);return;}throw new RuntimeException('Unexpected success: '.$msg);}
$dir=$argv[1];$key=$dir.'/key';file_put_contents($key,str_repeat('R',32));chmod($key,0600);
ck(get_class(new MemoryStore())==='GrugletDB\\MemoryStore','native class name');
putenv('GRUGLETDB_ENGINE');
putenv('GRUGLETDB_ENGINE=lsm-packed');ck(Environment::get('GRUGLETDB_ENGINE')==='lsm-packed','native environment');
putenv('GRUGLETDB_ENGINE');
if(PHP_OS_FAMILY==='Windows'){echo "SKIP key from the environment: POSIX file permissions only\n";}else{
putenv('GRUGLETDB_KEY_FILE='.$key);$domain=(new Aes256Gcm(str_repeat('R',32)))->domain();
ck(KeyEnvelope::fromEnvironment($dir.'/db')->domain()===$domain,'raw key');
putenv('GRUGLETDB_KEY_FILE');putenv('GRUGLETDB_SRC_KEY_FILE='.$key);ck(KeyEnvelope::fromEnvironment($dir.'/db','GRUGLETDB_SRC_')->domain()===$domain,'custom prefix');
putenv('GRUGLETDB_SRC_KEY_FILE');}
putenv('GRUGLETDB_KMS_DOMAIN=synthetic');
require __DIR__.'/../../experimental/distributed.php';
ck(GrugletDB\AwsCloudConfig::context()===['grugletdb-domain'=>'synthetic'],'KMS context key');
putenv('GRUGLETDB_KMS_DOMAIN');
$marked=new LocalStore($dir.'/marked');GrugletDB\openSql($marked,'lsm-packed')->execute('CREATE TABLE m(id INTEGER PRIMARY KEY)');
ck(str_starts_with(file_get_contents($dir.'/marked/STORAGE_MODE'),"GrugletDB-storage-v1\n"),'storage marker');
file_put_contents($dir.'/marked/STORAGE_MODE',"Unknown-storage-v1\nplain\n");
reject(fn()=>new LocalStore($dir.'/marked'),'unknown storage marker refused');
$sql=GrugletDB\openSql(new LocalStore($dir.'/db',encryption:new Aes256Gcm(str_repeat('R',32))),'lsm-packed');$sql->execute('CREATE TABLE t(id INTEGER PRIMARY KEY)');$sql->execute('INSERT INTO t VALUES (1)');
ck($sql->query('SELECT id FROM t')->rows===[[1]],'native encrypted SQL');
echo "TOTAL $n PASS\n";
