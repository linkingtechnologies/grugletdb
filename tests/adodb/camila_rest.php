<?php
declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
// Actual Camila Api::handle PSR-7 requests, no socket or full Camila bootstrap.
// Compare status and decoded JSON with the SQLite/PDO path in a separate process.
require __DIR__ . '/strict.php';
if ($argc !== 6) throw new RuntimeException('Usage: camila_rest.php adodb.inc.php camila-dir autoload.php sqlite|local|encrypted temp-dir');
require $argv[3];
require_once $argv[1];
require __DIR__ . '/../../drivers/adodb/register.php';
define('CAMILA_TABLE_WORKP','app_worktable');
define('CAMILA_APPLICATION_PREFIX','app_');
define('CAMILA_APPLICATION_UUID_ENABLED',false);
define('CAMILA_ADM_USER_GROUP','admin');
define('CAMILA_API_DB_ADODB',$argv[4] !== 'sqlite');
define('CAMILA_LOG_DIR',$argv[5]);
require $argv[2] . '/api.include.php';

use Tqdev\PhpCrudApi\Api;
use Tqdev\PhpCrudApi\Config\Config;
use Tqdev\PhpCrudApi\RequestFactory;
use Tqdev\PhpCrudApi\Middleware\Communication\VariableStore;

$profile = $argv[4];
$dir = $argv[5];
$address = "$dir/reference.sqlite";
$db = ADONewConnection($profile === 'sqlite' ? 'sqlite3' : 'grugletdb');
if ($profile === 'encrypted') {
    $db->configureStore(fn($p) => new GrugletDB\LocalStore($p,encryption:new GrugletDB\Aes256Gcm(str_repeat('k',32))));
}
if (!$db->Connect($profile === 'sqlite' ? $address : "$dir/store")) throw new RuntimeException('connect');
$GLOBALS['_CAMILA'] = ['db'=>$db,'user_visibility_type'=>'all','user_name'=>'Fixture','user_surname'=>'Tester','user'=>'fixture','user_group'=>'test','adm_user_group'=>'test'];
date_default_timezone_set('UTC');
function runSql(string $sql): void {
    global $db;
    if ($db->Execute($sql) === false) throw new RuntimeException($db->ErrorMsg());
}
runSql('PRAGMA foreign_keys=ON');
$audit = 'created_by TEXT, created TEXT, created_src TEXT, created_by_surname TEXT, created_by_name TEXT, last_upd TEXT, last_upd_by TEXT, last_upd_src TEXT, last_upd_by_surname TEXT, last_upd_by_name TEXT, mod_num INTEGER';
runSql("CREATE TABLE app_worktable1(id INTEGER PRIMARY KEY, label VARCHAR(100) UNIQUE, qty INTEGER, category VARCHAR(20), $audit)");
runSql('CREATE TABLE private_fixture(id INTEGER PRIMARY KEY)');
runSql("INSERT INTO app_worktable1(id,label,qty,category,mod_num) VALUES(1,'alpha',3,'A',0),(2,'beta',8,'B',0),(3,'gamma',5,'A',0)");
$base='/records/app_worktable1';
$out=[];
function request(string $method,string $path,mixed $body,int $status): mixed {
    global $address,$out;
    VariableStore::$values=[];
    unset($GLOBALS['_CAMILA']['visibility_filter']);
    $_GET=[];
    $_SERVER['REQUEST_METHOD']=$method;
    $_SERVER['REQUEST_URI']=$path;
    $api=new Api(new Config(['driver'=>'sqlite','address'=>$address,'tables'=>'all','controllers'=>'records','middlewares'=>'','cacheType'=>'NoCache','basePath'=>'/api','debug'=>false]));
    $raw="$method /api$path\nContent-Type: application/json";
    if ($body!==null) $raw.="\n\n".json_encode($body,JSON_THROW_ON_ERROR);
    $res=$api->handle(RequestFactory::fromString($raw));
    $json=json_decode((string)$res->getBody(),true,512,JSON_THROW_ON_ERROR);
    if ($res->getStatusCode()!==$status) throw new RuntimeException("$method $path expected $status got ".$res->getStatusCode().' '.json_encode($json));
    if (!str_starts_with($res->getHeaderLine('Content-Type'),'application/json')) throw new RuntimeException('content type');
    $out[]=['method'=>$method,'path'=>$path,'status'=>$status,'body'=>$json];
    return $json;
}
function expect(mixed $actual,mixed $expected,string $label): void {
    if ($actual!==$expected) throw new RuntimeException($label.' '.json_encode($actual));
}
$projection='include=id,label,qty,category,mod_num';
expect(request('GET',"$base?$projection&order=id",null,200)['records'],[
    ['id'=>1,'label'=>'alpha','qty'=>3,'category'=>'A','mod_num'=>0],
    ['id'=>2,'label'=>'beta','qty'=>8,'category'=>'B','mod_num'=>0],
    ['id'=>3,'label'=>'gamma','qty'=>5,'category'=>'A','mod_num'=>0]],'initial list');
expect(request('GET',"$base/2?$projection",null,200)['label'],'beta','read');
expect(request('GET',"$base?$projection&filter=category,eq,A&order=id,desc&page=1,1",null,200)['results'],2,'filtered count');
expect(request('GET',"$base?$projection&filter=label,cs,alp&order=id",null,200)['records'][0]['id'],1,'contains');
request('GET',"$base/distinct/category?include=category",null,200);
expect(request('GET',"$base/999",null,404)['code'],1003,'missing record');
expect(request('GET','/records/private_fixture',null,404)['code'],1001,'private table');
expect(request('POST',$base,['label'=>'delta','qty'=>10,'category'=>'B'],200),100000,'create ID');
expect(request('GET',"$base/100000?$projection",null,200)['label'],'delta','created record');
expect(request('PUT',"$base/100000",['label'=>'changed'],200),1,'update');
expect(request('PATCH',"$base/100000",['qty'=>2],200),1,'increment');
expect(request('GET',"$base/100000?$projection",null,200),['id'=>100000,'label'=>'changed','qty'=>12,'category'=>'B','mod_num'=>1],'updated values');
expect(request('POST',$base,[['label'=>'batch1','qty'=>1],['label'=>'batch2','qty'=>2]],200),[100001,100002],'batch commit');
expect(request('DELETE',"$base/100002",null,200),1,'delete');
expect(request('POST',$base,[['label'=>'rollback','qty'=>1],['label'=>'alpha','qty'=>2]],424)[1]['code'],1009,'batch duplicate');
expect(request('GET',"$base?$projection&filter=label,eq,rollback",null,200)['records'],[],'batch rollback');
expect(request('POST',$base,['label'=>'alpha','qty'=>1],409)['code'],1009,'duplicate conflict');
request('GET',"$base?$projection&order=id",null,200);
// Compare persisted application rows, excluding nondeterministic wall-clock timestamps
// but checking audit actor/source and modification count.
$db->SetFetchMode(ADODB_FETCH_ASSOC);
$rs=$db->Execute('SELECT id,label,qty,category,created_by,created_src,last_upd_by,last_upd_src,mod_num FROM app_worktable1 ORDER BY id');
if ($rs===false) throw new RuntimeException($db->ErrorMsg());
$state=[];
while (!$rs->EOF) { $state[]=$rs->fields; $rs->MoveNext(); }
$rs->Close();
$db->Close();
echo json_encode(['requests'=>$out,'state'=>$state],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),PHP_EOL;
