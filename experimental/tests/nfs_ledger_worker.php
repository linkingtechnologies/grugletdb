<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
// Derived from GrugletDB tests/storage/ledger_worker.php; transfer workload of the NFS qualification.
require $argv[1];array_splice($argv,1,1);
use GrugletDB\{LocalStore,Aes256Gcm,Conflict,Integrity,BackupRepository};
use function GrugletDB\{openDatabase,openSql};
[$script,$action,$dir,$engine]=$argv;$key=getenv('GRUGLETDB_TEST_KEY_FILE');$enc=$key?Aes256Gcm::fromKeyFile($key):null;
$s=method_exists(LocalStore::class,'compactionByteBudget')?new LocalStore($dir,encryption:$enc,adaptiveLocalGroup:getenv('GDB_ADAPTIVE')==='1',compactionByteBudget:(int)(getenv('GDB_BYTE_BUDGET')?:0)):new LocalStore($dir,encryption:$enc);$kv=openDatabase($engine,$s,32);$db=openSql($s,$engine,32);
function out($v){echo json_encode($v,JSON_THROW_ON_ERROR),"\n";fflush(STDOUT);}
if($action==='seed'){
 $db->execute('CREATE TABLE account(id INTEGER PRIMARY KEY, balance INTEGER NOT NULL CHECK(balance>=0), ver INTEGER NOT NULL)');
 $db->execute('CREATE TABLE ledger(id INTEGER PRIMARY KEY, src INTEGER NOT NULL REFERENCES account(id), dst INTEGER NOT NULL REFERENCES account(id), amount INTEGER NOT NULL, sb INTEGER NOT NULL, db INTEGER NOT NULL, sv INTEGER NOT NULL, dv INTEGER NOT NULL)');
 $db->execute('CREATE INDEX ix_src ON ledger(src)');$db->execute('CREATE INDEX ix_dst ON ledger(dst)');
 $db->beginTransaction();for($i=0;$i<32;$i++)$db->execute('INSERT INTO account VALUES(?,100000,0)',[$i]);$db->commit();$s->createCheckpoint('m9f-seed');out(['head'=>$s->head()]);
}elseif($action==='worker'){
 $w=(int)$argv[4];$ops=(int)$argv[5];$gate=$argv[6];$conflicts=0;mt_srand(9031+$w);echo "READY\n";fflush(STDOUT);while(!file_exists($gate)){clearstatcache(true,$gate);usleep(1000);}
 for($i=0;$i<$ops;$i++){
  $id=$w*1000000+$i+1;$max=(int)(getenv('GDB_ACCOUNTS')?:32)-1;$a=mt_rand(0,$max);do{$b=mt_rand(0,$max);}while($a===$b);$v=mt_rand(1,20);
  $start=hrtime(true);$transfer=function()use($db,$a,$b,$v,$id,&$conflicts){for($retry=0;;$retry++){
   $db->beginTransaction();try{
    [$sb,$sv]=$db->query('SELECT balance,ver FROM account WHERE id=?',[$a])->rows[0];[$bb,$bv]=$db->query('SELECT balance,ver FROM account WHERE id=?',[$b])->rows[0];
    $db->execute('UPDATE account SET balance=balance-?,ver=ver+1 WHERE id=?',[$v,$a]);$db->execute('UPDATE account SET balance=balance+?,ver=ver+1 WHERE id=?',[$v,$b]);
    $db->execute('INSERT INTO ledger VALUES(?,?,?,?,?,?,?,?)',[$id,$a,$b,$v,$sb,$bb,$sv,$bv]);
    $db->commit();return [$id,$a,$b,$v,$sb,$bb,$sv,$bv];
   }catch(Conflict $e){if($db->inTransaction())$db->rollback();$conflicts++;if($retry>=500)throw $e;usleep(min(2000,50*($retry+1)));}
  }};
  $row=getenv('GDB_LOCKED')==='1'?$s->withKeyLocks(['account:'.$a,'account:'.$b],$transfer):$transfer();out(['ack'=>$row,'latency_ms'=>(hrtime(true)-$start)/1e6]);
 }out(['conflicts'=>$conflicts,'group'=>$s->groupMetrics,'sync'=>$s->syncMetrics,'locks'=>$s->keyLockMetrics??[]]);
}elseif($action==='snapshot'){
 $db->beginTransaction();$accounts=$db->query('SELECT * FROM account ORDER BY id')->rows;$ledger=$db->query('SELECT * FROM ledger ORDER BY id')->rows;$db->rollback();out(['accounts'=>$accounts,'ledger'=>$ledger,'integrity'=>Integrity::check($kv)]);
}elseif($action==='backup'){
 $repo=new BackupRepository(new LocalStore($argv[4],encryption:$enc));$r=$repo->capture($kv,is_file($argv[4].'/HEAD'));$repo->restore(new LocalStore($argv[5],encryption:$enc));out($r);
}elseif($action==='maintain'){
 $kv->compact();out($kv->collect(8));
}elseif($action==='final'){
 $s->deleteCheckpoint('m9f-seed');$kv->compact();out($kv->collect(8));
}else throw new InvalidArgumentException('action');
