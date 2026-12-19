<?php
declare(strict_types=1);
// Relative INSERT cost: plain table vs STRICT table vs sql92 dialect, interleaved to cancel machine noise.
require __DIR__.'/../src/GrugletDB.php';
use GrugletDB\MemoryStore;
use GrugletDB\Sql\Sql92Dialect;
use function GrugletDB\openSql;
$n = (int)($argv[1] ?? 20000);
$rounds = 5;
$run = function (string $ddl, bool $dialect) use ($n): float {
    $db = $dialect ? openSql(new MemoryStore(), 'lsm-o1', 0, 0, dialect: new Sql92Dialect()) : openSql(new MemoryStore());
    $db->execute($ddl);
    $t = hrtime(true);
    $db->execute('BEGIN');
    for ($i = 1; $i <= $n; $i++) $db->execute('INSERT INTO t VALUES (?,?,?,?)', [$i, $i * 2, 'name' . $i, $i / 3]);
    $db->execute('COMMIT');
    $ins = (hrtime(true) - $t) / 1e9;
    $t = hrtime(true);
    $db->execute('BEGIN');
    for ($i = 1; $i <= $n; $i++) $db->execute('UPDATE t SET b = ? WHERE id = ?', [$i + 1, $i]);
    $db->execute('COMMIT');
    return $ins + (hrtime(true) - $t) / 1e9;
};
$cfg = [
    'plain' => ['CREATE TABLE t(id INTEGER PRIMARY KEY, b INTEGER, c TEXT, d REAL)', false],
    'strict' => ['CREATE TABLE t(id INTEGER PRIMARY KEY, b INTEGER, c TEXT, d REAL) STRICT', false],
    'sql92' => ['CREATE TABLE t(id INTEGER PRIMARY KEY, b INTEGER, c VARCHAR(20), d REAL)', true],
];
$best = array_fill_keys(array_keys($cfg), INF);
for ($r = 0; $r < $rounds; $r++)
    foreach ($cfg as $k => [$ddl, $d]) $best[$k] = min($best[$k], $run($ddl, $d));
foreach ($best as $k => $s) printf("%-7s %.3fs  (%d insert+update, best of %d)  x%.3f\n", $k, $s, $n, $rounds, $s / $best['plain']);
