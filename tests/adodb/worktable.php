<?php

declare(strict_types=1);

// SPDX-License-Identifier: LGPL-3.0-only
// The ADOdb calls of a Camila application on a worktable, on synthetic data. Run against the official library:
//   php -n tests/adodb/worktable.php /path/to/adodb.inc.php
// ADOdb's XML schema needs ext-xml: without it the same table is created and upgraded with SQL.
// GenID, DataDictionary, SQLDate and the sequence concurrency are in driver.php and genid_concurrency.py.
require __DIR__ . '/strict.php';
if (!is_file($argv[1] ?? '')) {
    fwrite(STDERR, "Supply official adodb.inc.php\n");
    exit(2);
}
require $argv[1];
require __DIR__ . '/../../drivers/adodb/register.php';
require ADODB_DIR . '/adodb-xmlschema03.inc.php';

function ck(bool $ok, string $label): void {
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL ' . $label);
    ++$checks;
}
function eq(mixed $actual, mixed $expected, string $label): void {
    ck($actual === $expected, $label . ' actual=' . var_export($actual, true));
}
function cleanup(string $path): void {
    if (!is_dir($path)) return;
    foreach (array_diff(scandir($path), ['.', '..']) as $f) is_dir("$path/$f") ? cleanup("$path/$f") : unlink("$path/$f");
    rmdir($path);
}

// The worktable WorkTable would create: its system columns, the columns of the sheet and the uuid index.
function schema(string $extraFields = ''): string {
    $fields = '<field name="id" type="I"><KEY/></field>'
        . '<field name="uuid" type="C" size="36"/><field name="created" type="T"/><field name="created_by" type="C" size="50"/>'
        . '<field name="last_upd" type="T"/><field name="mod_num" type="I"/><field name="is_deleted" type="C" size="1"/>'
        . '<field name="cf_bool_is_selected" type="C" size="1"><DEFAULT value="n"/></field>'
        . '<field name="targa" type="C" size="250"/><field name="data1" type="D"/><field name="km" type="I"/>'
        . '<field name="note" type="X"/>';
    return '<?xml version="1.0"?><schema version="0.3"><table name="worktable1">' . $fields . $extraFields
        . '<index name="worktable1_uuid"><col>uuid</col></index></table></schema>';
}

// The table of schema() in SQL, for a PHP without ext-xml.
const CREATE = [
    'CREATE TABLE app_worktable1 (id INTEGER NOT NULL, uuid VARCHAR(36), created DATETIME, created_by VARCHAR(50), '
        . "last_upd DATETIME, mod_num INTEGER, is_deleted VARCHAR(1), cf_bool_is_selected VARCHAR(1) DEFAULT 'n', "
        . 'targa VARCHAR(250), data1 DATE, km INTEGER, note TEXT, PRIMARY KEY (id))',
    'CREATE INDEX app_worktable1_uuid ON app_worktable1 (uuid)'
];

function apply(object $db, string $xml, string $label): void {
    $schema = new adoSchema($db);
    $schema->setPrefix('app');
    ck($schema->ParseSchemaString($xml) !== false, "$label parse");
    ck($schema->ExecuteSchema() === 2, "$label execute: " . $db->ErrorMsg());
}

function run(string $backend, string $dir): void {
    global $checks;
    $checks = 0;
    $provider = $backend === 'encrypted' ? new GrugletDB\Aes256Gcm(str_repeat('k', 32)) : null;
    $open = static function () use ($backend, $dir, $provider): object {
        $db = ADONewConnection('grugletdb');
        if ($provider) $db->configureStore(fn ($p) => new GrugletDB\LocalStore($p, encryption: $provider));
        ck($db->Connect($backend === 'memory' ? ':memory:' : $dir), 'connect ' . $db->ErrorMsg());
        $db->SetFetchMode(ADODB_FETCH_ASSOC);
        return $db;
    };
    $db = $open();
    $table = 'app_worktable1';
    $xml = function_exists('xml_parser_create');
    if ($xml) apply($db, schema(), 'create worktable');
    else foreach (CREATE as $sql) ck($db->Execute($sql) !== false, 'create worktable: ' . $db->ErrorMsg());
    eq($db->MetaTables('TABLES'), [$table], 'MetaTables');
    $cols = $db->MetaColumns($table);
    eq(array_keys($cols), ['ID', 'UUID', 'CREATED', 'CREATED_BY', 'LAST_UPD', 'MOD_NUM', 'IS_DELETED', 'CF_BOOL_IS_SELECTED', 'TARGA', 'DATA1', 'KM', 'NOTE'], 'MetaColumns');
    eq([$cols['TARGA']->type, $cols['TARGA']->max_length, $cols['DATA1']->type, $cols['CF_BOOL_IS_SELECTED']->default_value], ['VARCHAR', 250, 'DATE', 'n'], 'MetaColumns details');
    eq($db->MetaPrimaryKeys($table), ['id'], 'MetaPrimaryKeys');
    eq($db->MetaIndexes($table)['app_worktable1_uuid'] ?? $db->MetaIndexes($table)['worktable1_uuid'], ['unique' => false, 'columns' => ['uuid']], 'MetaIndexes');

    // A batch of 200 prepared inserts, ids from the shared worktable sequence.
    $insert = $db->Prepare("INSERT INTO $table (id, uuid, created, targa, data1, km, note) VALUES (?, ?, ?, ?, ?, ?, ?)");
    ck($db->BeginTrans(), 'begin batch');
    $texts = ["l'autobotte", "due\nrighe, \"virgolette\" e \\ barra", 'Città di Èlite – 日本語', '', null];
    for ($i = 0; $i < 200; $i++) {
        $id = $db->GenID('app_worktableseq', 100000);
        $ok = $db->Execute($insert, [$id, sprintf('u%03d', $i), $db->BindTimeStamp(1709200000 + $i), sprintf('AB%03dCD', $i % 90),
            sprintf('2024-03-%02d', 1 + $i % 9), $i % 7, $texts[$i % 5]]);
        if ($ok === false) throw new RuntimeException($db->ErrorMsg());
    }
    ck($db->CommitTrans(), 'commit batch');
    eq($db->Insert_ID(), 100199, 'Insert_ID of an explicit key');
    eq($db->GetOne("SELECT COUNT(*) FROM $table"), 200, 'batch count');

    // qstr() text comes back unchanged.
    foreach ([...array_slice($texts, 0, 4), "'); DROP TABLE $table; --", "a''b%_"] as $n => $text) {
        ck($db->Execute("UPDATE $table SET note = " . $db->qstr($text) . " WHERE id = " . (100000 + $n)) !== false, "qstr write $n");
        eq($db->Affected_Rows(), 1, "qstr affected $n");
        eq($db->GetOne("SELECT note FROM $table WHERE id = " . (100000 + $n)), $text, "qstr read $n");
    }
    foreach ([["id = -1", 0], ["targa = 'AB000CD'", 3], ['km = 3', 29]] as [$where, $expected]) {
        ck($db->Execute("UPDATE $table SET mod_num = IFNULL(mod_num, 0) + 1, last_upd = " . $db->DBTimeStamp('2024-03-05 10:07:09') . " WHERE $where") !== false, "update $where");
        eq($db->Affected_Rows(), $expected, "Affected_Rows $where");
    }
    eq($db->GetOne("SELECT DISTINCT last_upd FROM $table WHERE last_upd IS NOT NULL"), '2024-03-05 10:07:09', 'DBTimeStamp');
    ck($db->Execute("UPDATE $table SET data1 = " . $db->DBDate('2024-02-29') . " WHERE id = 100001") !== false, 'DBDate write');
    eq($db->GetOne("SELECT " . $db->SQLDate('d/m/Y', 'data1') . " FROM $table WHERE id = 100001"), '29/02/2024', 'SQLDate of a column');

    eq($db->GetRow("SELECT id, targa, km FROM $table WHERE id = ?", [100005]), ['id' => 100005, 'targa' => 'AB005CD', 'km' => 5], 'GetRow');
    eq($db->GetAll("SELECT id FROM $table WHERE km = ? ORDER BY id LIMIT 2", [6]), [['id' => 100006], ['id' => 100013]], 'GetAll');
    eq($db->GetAssoc("SELECT id, targa FROM $table WHERE id < ? ORDER BY id", [100002]), [100000 => 'AB000CD', 100001 => 'AB001CD'], 'GetAssoc pairs');
    eq($db->GetAssoc("SELECT id, targa, km FROM $table WHERE id = 100001"), [100001 => ['targa' => 'AB001CD', 'km' => 1]], 'GetAssoc rows');
    $page = $db->SelectLimit("SELECT id, targa FROM $table WHERE km = ? AND targa LIKE ? ORDER BY targa DESC, id", 3, 2, [1, 'AB0%']);
    ck($page !== false, 'SelectLimit ' . $db->ErrorMsg());
    $expected = $db->GetAll("SELECT id, targa FROM $table WHERE km = 1 AND targa LIKE 'AB0%' ORDER BY targa DESC, id");
    eq($page->GetArray(), array_slice($expected, 2, 3), 'SelectLimit page');

    // Modifying the worktable: the schema with one more column is applied to the table with its rows.
    if ($xml) {
        $schema = new adoSchema($db);
        $schema->setPrefix('app');
        $schema->SetUpgradeMethod('ALTER');
        $sql = $schema->ParseSchemaString(schema('<field name="stato" type="C" size="30"/>'));
        ck($sql !== false, 'upgrade parse');
        $schema->ExecuteSchema();
    } else {
        $sql = "ALTER TABLE $table ADD COLUMN stato VARCHAR(30)";
        ck($db->Execute($sql) !== false, 'upgrade: ' . $db->ErrorMsg());
    }
    ck(isset($db->MetaColumns($table)['STATO']), 'column added: ' . json_encode($sql));
    eq($db->GetOne("SELECT COUNT(*) FROM $table WHERE stato IS NULL"), 200, 'rows kept by the upgrade');

    ck($db->Execute('CREATE TABLE parent(id INTEGER PRIMARY KEY)') !== false, 'parent');
    ck($db->Execute('CREATE TABLE child(id INTEGER PRIMARY KEY, owner INTEGER REFERENCES parent(id))') !== false, 'child');
    // The shapes of ADOdb's sqlite3 driver: associative when rows are fetched by name.
    eq($db->MetaForeignKeys('child'), ['parent' => ['owner' => 'id']], 'MetaForeignKeys');
    eq($db->MetaForeignKeys($table), [], 'MetaForeignKeys without keys');

    if ($backend !== 'memory') {
        $db->Close();
        $db = $open();
        eq($db->GetOne("SELECT COUNT(*) FROM $table"), 200, 'reopened rows');
        eq($db->GenID('app_worktableseq', 100000), 100200, 'sequence continues after reopening');
        eq($db->GetOne("SELECT note FROM $table WHERE id = 100002"), $texts[2], 'reopened text');
    }
    $db->Close();
    echo "$backend: $checks worktable checks PASS\n";
}

$root = sys_get_temp_dir() . '/grugletdb-worktable-' . bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    if (!function_exists('xml_parser_create')) echo "XML schema: SKIP ext-xml not loaded, table created with SQL\n";
    run('memory', $root . '/unused');
    run('local', $root . '/local');
    if (function_exists('openssl_encrypt')) run('encrypted', $root . '/encrypted');
    else echo "encrypted: SKIP OpenSSL unavailable\n";
} finally {
    cleanup($root);
}
