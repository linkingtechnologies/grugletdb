<?php
declare(strict_types=1);
require $argv[1];require_once __DIR__.'/../../src/GrugletDB.php';require_once __DIR__.'/../../drivers/adodb/register.php';
$n=0;function ck($ok,$msg){global $n;if(!$ok)throw new RuntimeException($msg);++$n;echo "PASS $msg\n";}
foreach(['grugletdb'] as $name){
 $d=ADONewConnection($name);ck($d instanceof ADODB_grugletdb,"$name factory");$d->configureStore(fn($p)=>new GrugletDB\MemoryStore(),'lsm-packed');ck($d->Connect(':memory:'),"$name connect");ck($d->ServerInfo()['version']===trim(file_get_contents(__DIR__.'/../../VERSION')),"$name alpha version");ck($d->Execute('CREATE TABLE t(id INTEGER PRIMARY KEY, label TEXT)')!==false,"$name create");ck($d->Execute('INSERT INTO t VALUES(?,?)',[1,"O'Reilly"])!==false,"$name bind");ck($d->GetOne('SELECT label FROM t WHERE id=1')==="O'Reilly","$name select");$d->Close();
}
echo "TOTAL $n PASS\n";
