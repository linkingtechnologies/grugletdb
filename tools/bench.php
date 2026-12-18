<?php
declare(strict_types=1);
// PHP side of tools/bench.py. Usage: php bench.php <store dir> <rows>
require __DIR__ . '/../src/Sql.php';
use GrugletDB\LocalStore;
use GrugletDB\Sql\Connection;
use function GrugletDB\openDatabase;

$rows = (int)$argv[2];
$c = new Connection(openDatabase('lsm-o1', new LocalStore($argv[1])));
$out = [];
$time = function (string $name, callable $fn, int $n) use (&$out): void {
    $t = hrtime(true);
    $fn();
    $s = (hrtime(true) - $t) / 1e9;
    $out[$name] = ['seconds' => round($s, 4), 'ops_per_s' => $s > 0 ? (int)round($n / $s) : null];
};
$c->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, k TEXT, v INTEGER)');
$c->execute('CREATE INDEX tk ON t(k)');
$time('insert (500 per transaction)', function () use ($c, $rows) {
    for ($base = 0; $base < $rows; $base += 500) {
        $c->beginTransaction();
        for ($i = $base; $i < min($rows, $base + 500); $i++) $c->execute('INSERT INTO t VALUES(?,?,?)', [$i, "key$i", $i * 7]);
        $c->commit();
    }
}, $rows);
$probes = range(0, $rows - 1, max(1, intdiv($rows, 1000)));
$time('point read by primary key', function () use ($c, $probes) { foreach ($probes as $i) $c->query('SELECT v FROM t WHERE id=?', [$i]); }, count($probes));
$time('point read by index', function () use ($c, $probes) { foreach ($probes as $i) $c->query('SELECT v FROM t WHERE k=?', ["key$i"]); }, count($probes));
$time('full scan', fn() => $c->query('SELECT COUNT(*), SUM(v) FROM t'), $rows);
$time('range scan (10%)', fn() => $c->query('SELECT id,v FROM t WHERE id BETWEEN ? AND ?', [0, intdiv($rows, 10)]), intdiv($rows, 10));
echo json_encode($out), "\n";
