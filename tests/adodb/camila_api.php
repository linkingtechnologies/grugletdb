<?php
declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
// Exercise the ADOdb calls made by CamilaApiAdodbPdo, using official ADOdb.
require __DIR__ . '/strict.php';
if (!is_file($argv[1] ?? '')) throw new RuntimeException('Supply official adodb.inc.php');
require $argv[1];
require __DIR__ . '/../../drivers/adodb/register.php';

$checks = 0;
function ck(bool $ok, string $label): void {
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL ' . $label);
    ++$checks;
}
function eq(mixed $actual, mixed $expected, string $label): void {
    ck($actual === $expected, $label . ' actual=' . var_export($actual, true));
}
function rows(object $db, string $sql, array $params = []): array {
    $old = $db->SetFetchMode(ADODB_FETCH_ASSOC);
    try {
        $rs = $db->Execute($sql, $params ?: false);
        if ($rs === false) throw new RuntimeException($db->ErrorMsg());
        $out = [];
        while (!$rs->EOF) {
            $out[] = $rs->fields;
            $rs->MoveNext();
        }
        $rs->Close();
        return $out;
    } finally {
        $db->SetFetchMode($old);
    }
}
function write(object $db, string $sql, array $params = []): int {
    rows($db, $sql, $params);
    return (int) $db->Affected_Rows();
}
function removeTree(string $path): void {
    if (!is_dir($path)) return;
    foreach (array_diff(scandir($path), ['.', '..']) as $name) {
        $p = $path . '/' . $name;
        is_dir($p) && !is_link($p) ? removeTree($p) : unlink($p);
    }
    rmdir($path);
}

$base = sys_get_temp_dir() . '/gdb-camila-api-' . bin2hex(random_bytes(8));
mkdir($base);
try {
    foreach (['memory', 'local', 'encrypted'] as $profile) {
        $key = $profile === 'encrypted' ? new GrugletDB\Aes256Gcm(str_repeat('k', 32)) : null;
        $open = static function () use ($profile, $base, $key): object {
            $db = ADONewConnection('grugletdb');
            if ($key) $db->configureStore(fn ($p) => new GrugletDB\LocalStore($p, encryption: $key));
            ck($db->Connect($profile === 'memory' ? ':memory:' : "$base/$profile"), 'connect');
            ck(!empty($db->_bindInputArray), 'native binding required');
            $db->SetFetchMode(ADODB_FETCH_NUM);
            return $db;
        };
        $db = $open();
        $start = $checks;
        rows($db, 'PRAGMA foreign_keys = on');
        eq(rows($db, 'SELECT 1 AS "TABLE_NAME", 2 AS "Column_Name", 3 AS "lower_case"'),
            [['TABLE_NAME'=>1,'Column_Name'=>2,'lower_case'=>3]], "$profile alias spelling");
        eq($db->GetRow('SELECT 1 AS "TABLE_NAME"'), [1], "$profile fetch mode restored");
        write($db, 'CREATE TABLE teams(id INTEGER PRIMARY KEY, name TEXT)');
        write($db, "INSERT INTO teams VALUES(1,'Alpha')");
        write($db, 'CREATE TABLE app_worktable_demo(id INTEGER PRIMARY KEY, uuid TEXT UNIQUE, team_id INTEGER REFERENCES teams(id), note TEXT, mod_num INTEGER)');
        $tables = rows($db, 'SELECT t.name AS "TABLE_NAME", t.type AS "TABLE_TYPE" FROM sqlite_master t WHERE t.type IN (\'table\',\'view\') AND \'\' IN (\'\',?) ORDER BY "TABLE_NAME"', ['']);
        eq($tables, [['TABLE_NAME'=>'app_worktable_demo','TABLE_TYPE'=>'table'],['TABLE_NAME'=>'teams','TABLE_TYPE'=>'table']], "$profile reflection tables");
        $columns = rows($db, 'SELECT "name" AS "COLUMN_NAME", lower("type") AS "DATA_TYPE" FROM pragma_table_info(?) ORDER BY "cid"', ['app_worktable_demo']);
        eq(array_column($columns, 'COLUMN_NAME'), ['id','uuid','team_id','note','mod_num'], "$profile reflection columns");
        eq(rows($db, 'SELECT "name" AS "COLUMN_NAME" FROM pragma_table_info(?) WHERE "pk"=1', ['app_worktable_demo']), [['COLUMN_NAME'=>'id']], "$profile reflection PK");
        eq(rows($db, 'SELECT "from" AS "COLUMN_NAME", "table" AS "REFERENCED_TABLE_NAME" FROM pragma_foreign_key_list(?)', ['app_worktable_demo']), [['COLUMN_NAME'=>'team_id','REFERENCED_TABLE_NAME'=>'teams']], "$profile reflection FK");

        $id = $db->GenID('app_worktableseq', 100000);
        eq($id, 100000, "$profile GenID first");
        $payload = "O'Reilly ? -- \n日本語";
        eq(write($db, 'INSERT INTO app_worktable_demo VALUES(?,?,?,?,?)', [$id,'uuid-a',1,$payload,0]), 1, "$profile insert affected");
        eq(rows($db, 'SELECT id,uuid,note FROM app_worktable_demo WHERE id=?', [(string)$id]), [['id'=>$id,'uuid'=>'uuid-a','note'=>$payload]], "$profile bound id and payload");
        eq(rows($db, 'SELECT id FROM app_worktable_demo WHERE uuid IN (?,?)', ['uuid-a','missing']), [['id'=>$id]], "$profile uuid IN");
        eq(write($db, 'UPDATE app_worktable_demo SET mod_num=mod_num+? WHERE uuid=?', ['1','uuid-a']), 1, "$profile increment");
        eq(write($db, 'UPDATE app_worktable_demo SET note=? WHERE uuid=?', ['no','missing']), 0, "$profile update missing");
        eq(rows($db, 'SELECT note,mod_num FROM app_worktable_demo WHERE id=?', [$id]), [['note'=>$payload,'mod_num'=>1]], "$profile updated row");
        ck($db->BeginTrans(), "$profile begin rollback batch");
        $next = $db->GenID('app_worktableseq', 100000);
        eq($next, 100001, "$profile GenID in batch");
        eq(write($db, 'INSERT INTO app_worktable_demo VALUES(?,?,?,?,?)', [$next,'uuid-b',1,null,0]), 1, "$profile batch insert");
        ck($db->Execute('INSERT INTO app_worktable_demo VALUES(?,?,?,?,?)', [100099,'uuid-a',1,null,0]) === false, "$profile duplicate rejected");
        ck(str_contains($db->ErrorMsg(), 'UNIQUE') && $db->ErrorNo() !== 0, "$profile duplicate error");
        ck($db->RollbackTrans(), "$profile rollback");
        eq(rows($db, 'SELECT id FROM app_worktable_demo ORDER BY id'), [['id'=>$id]], "$profile rollback data");
        // GenID is intentionally independent of caller rollback; gaps are allowed.
        eq($db->GenID('app_worktableseq', 100000), 100002, "$profile sequence survives rollback");
        ck($db->BeginTrans(), "$profile begin commit batch");
        foreach (['uuid-c','uuid-d'] as $i => $uuid) {
            $n = $db->GenID('app_worktableseq', 100000);
            eq($n, 100003+$i, "$profile sequence batch");
            eq(write($db, 'INSERT INTO app_worktable_demo VALUES(?,?,?,?,?)', [$n,$uuid,1,null,0]), 1, "$profile batch insert");
        }
        ck($db->CommitTrans(), "$profile batch commit");
        ck($db->Execute('INSERT INTO app_worktable_demo VALUES(?,?,?,?,?)', [100099,'uuid-invalid',999,null,0]) === false, "$profile FK rejected");
        ck(str_contains($db->ErrorMsg(), 'FOREIGN KEY') && $db->ErrorNo() !== 0, "$profile FK error");
        eq(rows($db, 'SELECT COUNT(*) AS "TOTAL" FROM app_worktable_demo'), [['TOTAL'=>3]], "$profile count");
        eq($db->ErrorNo(), 0, "$profile error reset");
        eq(write($db, 'DELETE FROM app_worktable_demo WHERE uuid=?', ['uuid-d']), 1, "$profile delete");
        eq(write($db, 'DELETE FROM app_worktable_demo WHERE uuid=?', ['uuid-d']), 0, "$profile delete missing");
        if ($profile !== 'memory') {
            $db->Close();
            $db = $open();
            eq(rows($db, 'SELECT id,uuid FROM app_worktable_demo ORDER BY id'),
                [['id'=>100000,'uuid'=>'uuid-a'],['id'=>100003,'uuid'=>'uuid-c']], "$profile reopened state");
            eq($db->GenID('app_worktableseq', 100000), 100005, "$profile reopened sequence");
        }
        $db->Close();
        echo "$profile: " . ($checks-$start) . " checks passed\n";
    }
    echo "Camila ADOdb contract: $checks checks passed\n";
} finally {
    removeTree($base);
}
