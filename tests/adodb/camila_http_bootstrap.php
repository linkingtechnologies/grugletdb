<?php
declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
// Seed only via CLI; HTTP requests merely open the existing database.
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
if ($profile === 'o1') {
    $db->configureStore(fn($p) => new GrugletDB\LocalStore($p), 'lsm-o1');
}
if ($profile === 'encrypted') {
    $db->configureStore(fn($p) => new GrugletDB\LocalStore($p,encryption:new GrugletDB\Aes256Gcm(str_repeat('k',32))));
}
if (!$db->Connect($profile === 'sqlite' ? $address : "$dir/store")) throw new RuntimeException('connect');
$GLOBALS['_CAMILA'] = ['db'=>$db,'user_visibility_type'=>'all','user_name'=>'Fixture','user_surname'=>'Tester','user'=>'fixture','user_group'=>'test','adm_user_group'=>'test'];
date_default_timezone_set('UTC');
function runSql(string $sql): void {
    global $db;
    if ($db->Execute($sql) === false) throw new RuntimeException($sql . ': ' . $db->ErrorMsg());
}
if (getenv('GDB_BENCH_ROWS') !== false && $profile === 'sqlite') {
    // Configure the busy handler before any operation that can acquire a lock.
    runSql('PRAGMA busy_timeout=10000');
    // WAL is persistent; set it once, before the HTTP workers start.
    if (PHP_SAPI === 'cli') runSql('PRAGMA journal_mode=WAL');
    runSql('PRAGMA synchronous=FULL');
}
runSql('PRAGMA foreign_keys=ON');
if (PHP_SAPI === 'cli') {
    $audit = 'created_by TEXT, created TEXT, created_src TEXT, created_by_surname TEXT, created_by_name TEXT, last_upd TEXT, last_upd_by TEXT, last_upd_src TEXT, last_upd_by_surname TEXT, last_upd_by_name TEXT, mod_num INTEGER';
    runSql("CREATE TABLE app_worktable1(id INTEGER PRIMARY KEY, label VARCHAR(100) UNIQUE, qty INTEGER, category VARCHAR(20), $audit)");
    runSql('CREATE TABLE private_fixture(id INTEGER PRIMARY KEY)');
    runSql("INSERT INTO app_worktable1(id,label,qty,category,mod_num) VALUES(1,'alpha',3,'A',0),(2,'beta',8,'B',0),(3,'gamma',5,'A',0)");
    if (($size=getenv('GDB_BENCH_ROWS')) !== false) {
        $n=(int)$size;
        if ($n<100 || $n>100000) throw new RuntimeException('invalid dataset size');
        runSql('CREATE INDEX ix_category ON app_worktable1(category)');
        runSql('CREATE INDEX ix_qty ON app_worktable1(qty)');
        for ($i=4;$i<=$n;$i++) {
            if (($i-4)%500===0 && !$db->BeginTrans()) throw new RuntimeException('begin load');
            $sql='INSERT INTO app_worktable1(id,label,qty,category,mod_num) VALUES('.$i.",'item-".$i."',".($i%997).",'".($i%3===0?'A':'B')."',0)";
            runSql($sql);
            if (($i-3)%500===0 || $i===$n)
                if (!$db->CommitTrans()) throw new RuntimeException('commit load');
        }
    }
    $db->Close();
}
