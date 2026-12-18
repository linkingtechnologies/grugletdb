<?php
// SPDX-License-Identifier: LGPL-3.0-only
declare(strict_types=1);
// Executed outside the package root. The caller explicitly selects the bootstrap.
require $argv[1];
$path=$argv[2];$pkg=$argv[3];$version=trim(file_get_contents($pkg.'/VERSION'));
function check(bool $ok,string $label): void {if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
check(class_exists(GrugletDB\MemoryStore::class),'native API');
check(class_exists(GrugletDB\MemoryStore::class),'legacy alias');
check(function_exists('GrugletDB\\openSql'),'function bootstrap');
$db=GrugletDB\openSql(new GrugletDB\LocalStore($path),'lsm-o1');
$db->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, name TEXT)');
$db->execute('INSERT INTO t VALUES(?,?)',[1,'M12.1']);
check($db->query('SELECT name FROM t')->rows===[['M12.1']],'SQL persistence');
unset($db);
$db=GrugletDB\openSql(new GrugletDB\LocalStore($path),'lsm-o1');
check($db->query('SELECT id,name FROM t')->rows===[[1,'M12.1']],'reopen');
if(isset($argv[4])){
    require_once $argv[4];require_once $pkg.'/drivers/adodb/register.php';
    foreach(['grugletdb'] as $name){
        $ado=ADONewConnection($name);check($ado instanceof ADODB_grugletdb,"ADOdb $name factory");
        check($ado->Connect(':memory:'),"ADOdb $name connect");
        check($ado->ServerInfo()['version']===$version,"ADOdb $name version");
        check($ado->Execute('CREATE TABLE a(id INTEGER PRIMARY KEY)')!==false,"ADOdb $name create");
        check($ado->Execute('INSERT INTO a VALUES(?)',[7])!==false,"ADOdb $name insert");
        check((int)$ado->GetOne('SELECT id FROM a')===7,"ADOdb $name query");$ado->Close();
    }
}
