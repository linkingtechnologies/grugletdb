<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require $argv[1];require __DIR__.'/../../src/GrugletDB.php';require __DIR__.'/../../drivers/adodb/register.php';
$n=0;function ck($v,$msg){global $n;if(!$v)throw new RuntimeException($msg);++$n;echo "PASS $msg\n";}
foreach(['grugletdb'] as $name){$db=ADONewConnection($name);$db->configureStore(fn($p)=>new GrugletDB\MemoryStore(),'lsm-packed');ck($db->Connect(':memory:'),"$name connect");$db->SetFetchMode(ADODB_FETCH_NUM);$db->Execute('CREATE TABLE t(id INTEGER PRIMARY KEY, code TEXT UNIQUE)');$db->Execute("INSERT INTO t VALUES(1,'a'),(2,'b')");$r=$db->GetAll('EXPLAIN QUERY PLAN SELECT id FROM t WHERE code=?',['b']);ck($r===[[0,0,0,'SEARCH UNIQUE INDEX sqlite_autoindex_t_1 + COVERING O1']],"$name EXPLAIN bind");$r=$db->GetAll('SELECT id FROM t ORDER BY id DESC LIMIT 1');ck($r===[[2]],"$name ordered LIMIT");$db->Close();}echo "$n/$n PASS\n";
