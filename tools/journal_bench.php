<?php
declare(strict_types=1);
// Journal benchmark (docs/JOURNAL.md): php journal_bench.php <store dir> <journal dir|-> <transactions> <rows per transaction>
// Prints the seconds spent in the commit loop on a durable LocalStore.
require __DIR__ . '/../src/Sql.php';

use GrugletDB\{BinaryLsm, Database, LocalStore};
use GrugletDB\Sql\Connection;

[$script, $dir, $jdir, $n, $rows] = $argv;
$store = new LocalStore($dir);
$db = new Database($store, $store, new BinaryLsm($store, packTarget: 262144), 32, true, 0, 64);
if ($jdir !== '-') $db->attachJournal($jdir);
$conn = new Connection($db);
$conn->execute('CREATE TABLE b(id INTEGER PRIMARY KEY, name TEXT, n REAL, payload BLOB)');
$id = 0;
$t0 = hrtime(true);
for ($i = 0; $i < (int)$n; $i++) {
    $conn->execute('BEGIN');
    for ($r = 0; $r < (int)$rows; $r++) {
        $id++;
        $conn->execute("INSERT INTO b VALUES($id, 'name $id', $id.5, X'0102030405060708')");
    }
    $conn->execute('COMMIT');
}
echo json_encode(['seconds' => (hrtime(true) - $t0) / 1e9]), "\n";
