<?php
declare(strict_types=1);
require __DIR__.'/../../src/Sql.php';
use GrugletDB\{LocalStore,Aes256Gcm,Conflict};use function GrugletDB\openSql;
[$script,$dir,$barrier,$worker,$mode,$key]=$argv;$s=new LocalStore($dir,encryption:$key==='-'?null:Aes256Gcm::fromKeyFile($key));$db=openSql($s,'lsm-o1',0);$db->beginTransaction();
$q=match($mode){'fk'=>$worker==='a'?"INSERT INTO c VALUES(1,1,1,'x')":'DELETE FROM p WHERE id=1','upsert'=>"INSERT INTO c VALUES(1,1,1,'x') ON CONFLICT(u) DO UPDATE SET n=n+excluded.n",default=>throw new RuntimeException('mode')};$db->execute($q);file_put_contents($barrier.'/'.$worker.'.ready','1');$deadline=microtime(true)+10;while(!is_file($barrier.'/go')){if(microtime(true)>$deadline)throw new RuntimeException('barrier timeout');usleep(500);}
try{$db->commit();echo 'commit';}catch(Conflict){echo 'conflict';}
