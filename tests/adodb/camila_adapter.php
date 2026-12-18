<?php
declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
// Test the unmodified Camila adapter and GenericDB reflection, not an imitation.
require __DIR__ . '/strict.php';
if ($argc !== 4) throw new RuntimeException('Usage: camila_adapter.php ADOdb.inc.php Camila/camila vendor/autoload.php');
require $argv[3];
require_once $argv[1];
require __DIR__ . '/../../drivers/adodb/register.php';
define('CAMILA_TABLE_WORKP', 'app_worktable');
require $argv[2] . '/api.include.php';

use Tqdev\PhpCrudApi\Database\GenericDB;

$checks = 0;
function ck(bool $ok, string $label): void {
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL ' . $label);
    ++$checks;
}
function eq(mixed $actual, mixed $expected, string $label): void {
    ck($actual === $expected, $label . ' actual=' . var_export($actual, true));
}
function statement(PDO $pdo, string $sql, array $params = []): PDOStatement {
    $s = $pdo->prepare($sql);
    ck($s instanceof CamilaApiAdodbStatement, 'actual Camila statement');
    ck($s->execute($params), 'execute');
    return $s;
}
function rejects(PDO $pdo, string $sql, array $params, string $message): void {
    try {
        statement($pdo, $sql, $params);
    } catch (PDOException $e) {
        ck(str_contains($e->getMessage(), $message), 'constraint error ' . $e->getMessage());
        return;
    }
    throw new RuntimeException('Expected PDOException: ' . $message);
}
function removeTree(string $path): void {
    if (!is_dir($path)) return;
    foreach (array_diff(scandir($path), ['.', '..']) as $name) {
        $p = $path . '/' . $name;
        is_dir($p) && !is_link($p) ? removeTree($p) : unlink($p);
    }
    rmdir($path);
}

$base = sys_get_temp_dir() . '/gdb-real-camila-' . bin2hex(random_bytes(8));
mkdir($base);
try {
    foreach (['memory','local','encrypted'] as $profile) {
        $start = $checks;
        $key = $profile === 'encrypted' ? new GrugletDB\Aes256Gcm(str_repeat('k',32)) : null;
        $open = static function () use ($profile,$base,$key): object {
            $db = ADONewConnection('grugletdb');
            if ($key) $db->configureStore(fn($p) => new GrugletDB\LocalStore($p,encryption:$key));
            ck($db->Connect($profile === 'memory' ? ':memory:' : "$base/$profile"), 'open');
            $db->SetFetchMode(ADODB_FETCH_NUM);
            $GLOBALS['_CAMILA'] = ['db'=>$db];
            return $db;
        };
        $api = static fn(array $tables = ['all']) => new GenericDB('sqlite', ':memory:', 0, '', '', $tables, [], '', '', 0, true);
        $db = $open();
        $generic = $api();
        $pdo = $generic->pdo();
        ck($pdo instanceof CamilaApiAdodbPdo, 'real GenericDB selected Camila bridge');
        eq(statement($pdo,'SELECT 1 AS "TABLE_NAME",2 AS "Column_Name"')->fetchAll(),
            [['TABLE_NAME'=>1,'Column_Name'=>2]], 'alias spelling');
        eq($db->GetRow('SELECT 1'), [1], 'original fetch mode restored');
        $pdo->exec('CREATE TABLE app_worktable_teams(id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec("INSERT INTO app_worktable_teams VALUES(1,'Alpha')");
        $pdo->exec('CREATE TABLE app_worktable_items(id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT UNIQUE, team_id INTEGER REFERENCES app_worktable_teams(id), note TEXT, qty INTEGER)');
        $pdo->exec('CREATE TABLE private_fixture(id INTEGER PRIMARY KEY)');
        $reflection = $generic->reflection();
        $tables = $reflection->getTables();
        eq(array_values(array_column($tables, 'TABLE_NAME')), ['app_worktable_items','app_worktable_teams'], 'real table reflection');
        eq(array_values(array_column($tables, 'TABLE_REAL_NAME')), ['app_worktable_items','app_worktable_teams'], 'physical names');
        eq(array_values(array_column($tables, 'TABLE_TYPE')), ['table','table'], 'table types');
        eq(array_values(array_column($api(['app_worktable_items'])->reflection()->getTables(), 'TABLE_NAME')),
            ['app_worktable_items'], 'explicit table allowlist');
        eq($api([])->reflection()->getTables(), [], 'empty allowlist excludes all');
        eq(array_column($reflection->getTableColumns('app_worktable_items','table'), 'COLUMN_NAME'),
            ['id','uuid','team_id','note','qty'], 'real column reflection');
        eq($reflection->getTablePrimaryKeys('app_worktable_items'), ['id'], 'real PK reflection');
        eq($reflection->getTableForeignKeys('app_worktable_items'), ['team_id'=>'app_worktable_teams'], 'real FK reflection');
        // Validate exact associative metadata through the actual PDO-compatible adapter.
        eq(statement($pdo,'SELECT "name" AS "COLUMN_NAME" FROM pragma_table_info(?) WHERE "pk"=1',['app_worktable_items'])->fetchAll(),
            [['COLUMN_NAME'=>'id']], 'primary key metadata');
        eq(statement($pdo,'SELECT "from" AS "COLUMN_NAME","table" AS "REFERENCED_TABLE_NAME" FROM pragma_foreign_key_list(?)',['app_worktable_items'])->fetchAll(),
            [['COLUMN_NAME'=>'team_id','REFERENCED_TABLE_NAME'=>'app_worktable_teams']], 'foreign key metadata');
        $text = "O'Reilly ? -- \n日本語";
        $insert = $pdo->prepare('INSERT INTO app_worktable_items(uuid,team_id,note,qty) VALUES(?,?,?,?)');
        ck($insert->execute(['u1',1,$text,0]), 'insert');
        eq($insert->rowCount(),1,'affected insert');
        eq($pdo->lastInsertId(),'1','lastInsertId');
        eq(statement($pdo,'SELECT LAST_INSERT_ROWID()')->fetchColumn(),1,'SQL last id');
        ck($insert->execute(['u2',1,null,2]),'reuse statement');
        eq($insert->rowCount(),1,'affected reuse');
        $s = statement($pdo,'SELECT id,note FROM app_worktable_items WHERE id IN (?,?) ORDER BY id',['1','2']);
        eq($s->fetch(),['id'=>1,'note'=>$text],'fetch one');
        eq($s->fetchAll(),[['id'=>2,'note'=>null]],'fetch remaining');
        eq($s->fetch(),false,'EOF');
        eq(statement($pdo,'UPDATE app_worktable_items SET qty=qty+? WHERE uuid=?',['3','u1'])->rowCount(),1,'increment');
        eq(statement($pdo,'UPDATE app_worktable_items SET note=? WHERE uuid=?',['missing','absent'])->rowCount(),0,'missing update');
        ck(!$pdo->inTransaction(),'initial transaction state');
        ck($pdo->beginTransaction() && $pdo->inTransaction(),'begin rollback batch');
        $id = $db->GenID('app_worktableseq',100000);
        eq($id,100000,'worktable sequence');
        statement($pdo,'INSERT INTO app_worktable_items(id,uuid,team_id,qty) VALUES(?,?,?,?)',[$id,'batch',1,0]);
        rejects($pdo,'INSERT INTO app_worktable_items(uuid,team_id) VALUES(?,?)',['u1',1],'UNIQUE');
        ck($pdo->rollBack() && !$pdo->inTransaction(),'rollback batch');
        eq(statement($pdo,'SELECT COUNT(*) FROM app_worktable_items')->fetchColumn(),2,'rollback state');
        eq($db->GenID('app_worktableseq',100000),100001,'sequence survives rollback');
        ck($pdo->beginTransaction(),'begin commit batch');
        statement($pdo,'INSERT INTO app_worktable_items(id,uuid,team_id,qty) VALUES(?,?,?,?)',[100001,'committed',1,0]);
        ck($pdo->commit() && !$pdo->inTransaction(),'commit batch');
        rejects($pdo,'INSERT INTO app_worktable_items(uuid,team_id) VALUES(?,?)',['bad',999],'FOREIGN KEY');
        eq(statement($pdo,'DELETE FROM app_worktable_items WHERE uuid=?',['u2'])->rowCount(),1,'delete');
        eq(statement($pdo,'DELETE FROM app_worktable_items WHERE uuid=?',['u2'])->rowCount(),0,'missing delete');
        if ($profile !== 'memory') {
            unset($insert,$s,$reflection,$pdo,$generic);
            $db->Close();
            $db = $open();
            $generic = $api();
            $pdo = $generic->pdo();
            eq(statement($pdo,'SELECT id,uuid,qty FROM app_worktable_items ORDER BY id')->fetchAll(),
                [['id'=>1,'uuid'=>'u1','qty'=>3],['id'=>100001,'uuid'=>'committed','qty'=>0]],'reopen data');
            eq($db->GenID('app_worktableseq',100000),100002,'reopen sequence');
        }
        $db->Close();
        echo "$profile: " . ($checks-$start) . " checks passed\n";
    }
    echo "Actual Camila adapter: $checks checks passed\n";
} finally {
    unset($GLOBALS['_CAMILA']);
    removeTree($base);
}
