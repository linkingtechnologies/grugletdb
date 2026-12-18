<?php
declare(strict_types=1);
require __DIR__.'/../../src/Sql.php';
use GrugletDB\{LocalStore,Conflict};
use function GrugletDB\openSql;
[$script,$path,$mode]=$argv;$keyfile=getenv('GRUGLETDB_TEST_KEY_FILE');$enc=$keyfile?GrugletDB\Aes256Gcm::fromKeyFile($keyfile):null;$db=openSql(new LocalStore($path,encryption:$enc),'lsm-o1',0);
if($mode==='init'){$db->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, code TEXT UNIQUE, n INTEGER)');$db->execute('CREATE INDEX ix ON t(n)');$db->execute("INSERT INTO t VALUES(1,'one',1),(10,'ten',10)");exit;}
if($mode==='read'){echo json_encode($db->query('SELECT * FROM t ORDER BY id')->rows),"\n";exit;}
[$script,$path,$mode,$role,$gate]=$argv;
$db->beginTransaction();
if($mode==='unique')$db->execute('INSERT INTO t VALUES(?,\'same\',?)',[$role==='a'?2:3,$role==='a'?2:3]);
elseif($mode==='phantom'){if($role==='a'){$db->query('SELECT id FROM t WHERE n=2');$db->execute('UPDATE t SET n=100 WHERE id=10');}else $db->execute("INSERT INTO t VALUES(2,'two',2)");}
elseif($mode==='disjoint'){if($role==='a'){$db->query('SELECT id FROM t WHERE id BETWEEN 1 AND 3');$db->execute('UPDATE t SET n=100 WHERE id=1');}else $db->execute('UPDATE t SET n=101 WHERE id=10');}
else throw new RuntimeException('Invalid mode');
echo "READY\n";fflush(STDOUT);while(!is_file($gate)){clearstatcache(true,$gate);usleep(500);}
try{$db->commit();echo "ok\n";}catch(Conflict){echo "conflict\n";}
