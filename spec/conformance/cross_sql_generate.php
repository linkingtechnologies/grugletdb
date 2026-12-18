<?php
declare(strict_types=1);
// Writes a plaintext SQL database and the expected tables (tagged values) for cross-language reading.
// Usage: php cross_sql_generate.php <store dir> <expected.json>
require __DIR__ . '/../../src/Database.php';
require __DIR__ . '/../../src/Sql.php';

use GrugletDB\LocalStore;
use GrugletDB\Sql\Blob;
use function GrugletDB\openSql;

[$script, $dir, $out] = $argv;
$store = new LocalStore($dir);
$db = openSql($store, 'lsm-o1', 0);

$db->execute('CREATE TABLE items(id INTEGER PRIMARY KEY, name TEXT COLLATE NOCASE, note TEXT, qty INTEGER, price REAL, raw BLOB, tag TEXT DEFAULT \'x/y\')');
$db->execute('CREATE INDEX items_name ON items(name)');
$db->execute('CREATE INDEX items_qty_price ON items(qty, price)');
$db->execute('CREATE UNIQUE INDEX items_tag_qty ON items(tag, qty)');
$db->execute('CREATE INDEX items_note ON items(note COLLATE RTRIM)');
$db->execute('CREATE TABLE people(email TEXT UNIQUE, born INTEGER, score REAL NOT NULL DEFAULT 0.5, CHECK (born > 1800))');
$db->execute('CREATE TABLE logs(id INTEGER PRIMARY KEY AUTOINCREMENT, msg TEXT)');
$db->execute('CREATE VIEW cheap AS SELECT id, name FROM items WHERE qty < 10');

$ints = [0, 1, -1, 255, 256, -256, 9007199254740993, -9007199254740993, PHP_INT_MAX, PHP_INT_MIN, 2 ** 40];
$reals = [0.0, -0.0, 1.5, -1.5, 0.1, 1e308, -1e308, 5e-324, -5e-324, 1e-300, 123456.789, INF, -INF, 2.0 ** 53, 1.0];
$texts = ['', 'abc', 'ABC', 'Abc ', 'abc  ', "nul\0byte", "é€\u{1f600}", "\xff\xfe", 'x/y', 'ZZ'];
$i = 0;
foreach ($ints as $n) {
    foreach ([0, 1] as $k) {
        $i++;
        $db->execute('INSERT INTO items(name, note, qty, price, raw, tag) VALUES(?,?,?,?,?,?)', [
            $texts[$i % count($texts)], $texts[($i * 3) % count($texts)], $n, $reals[$i % count($reals)],
            new Blob("b\0" . chr($i) . "\xff"), $k ? 't' . $i : null,
        ]);
    }
}
$db->execute('INSERT INTO items(id, name, qty) VALUES(-5, NULL, NULL)');
$db->execute('INSERT INTO items(id, name, qty) VALUES(9223372036854775807, \'max\', 1)');
$db->execute('INSERT INTO items(id, name, qty) VALUES(-9223372036854775807, \'min\', 2)');
$db->execute('UPDATE items SET qty = qty + 1 WHERE id % 3 = 0 AND qty < 1000');
$db->execute('DELETE FROM items WHERE id % 7 = 0');
$db->execute('INSERT INTO people VALUES(\'a@x\', 1990, 1.25), (\'b@x\', 1985, 2.5), (NULL, 1970, 3.5), (NULL, 1971, 4.5)');
$db->execute('INSERT INTO logs(msg) VALUES(\'one\'), (\'two\'), (\'three\')');
$db->execute('DELETE FROM logs WHERE id = 3');

$tag = static function (mixed $v): array {
    return match (true) {
        $v === null => ['n'],
        is_int($v) => ['i', (string) $v],
        is_float($v) => ['r', bin2hex(pack('E', $v))],
        $v instanceof Blob => ['b', bin2hex($v->bytes)],
        default => ['t', bin2hex($v)],
    };
};
$tables = [];
foreach (['items', 'people', 'logs'] as $name) {
    $rows = [];
    foreach ($db->query("SELECT rowid, * FROM $name ORDER BY rowid")->rows as $r) $rows[] = array_map($tag, $r);
    $tables[$name] = $rows;
}
file_put_contents($out, json_encode([
    'head' => $store->head(),
    'tables' => $tables,
    'indexes' => ['items_name', 'items_qty_price', 'items_tag_qty', 'items_note'],
    'views' => ['cheap'],
], JSON_UNESCAPED_SLASHES));
echo 'items ' . count($tables['items']) . ", people " . count($tables['people']) . "\n";
