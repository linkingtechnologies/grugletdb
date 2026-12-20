<?php
declare(strict_types=1);
// Same workload as tools/bench_vs_sqlite.py (SQLite). Run both and compare: php -n tools/bench_vs_sqlite.php [n]
require __DIR__.'/../src/GrugletDB.php';
use GrugletDB\MemoryStore;
use function GrugletDB\openSql;
$n = (int)($argv[1] ?? 20000);
$db = openSql(new MemoryStore());
$db->execute('CREATE TABLE a(id INTEGER PRIMARY KEY, k INTEGER, v TEXT, x REAL)');
$db->execute('CREATE TABLE b(id INTEGER PRIMARY KEY, a_id INTEGER, w INTEGER)');
$t = function (string $name, callable $f) {
    $best = INF;
    for ($r = 0; $r < 3; $r++) {
        $s = hrtime(true);
        $f();
        $best = min($best, (hrtime(true) - $s) / 1e9);
    }
    printf("%-22s %8.4fs\n", $name, $best);
};
$s = hrtime(true);
$db->execute('BEGIN');
for ($i = 1; $i <= $n; $i++) {
    $db->execute('INSERT INTO a VALUES (?,?,?,?)', [$i, $i % 100, 'name' . $i, $i / 3]);
    $db->execute('INSERT INTO b VALUES (?,?,?)', [$i, ($i * 7) % $n + 1, $i % 10]);
}
$db->execute('COMMIT');
printf("%-22s %8.4fs\n", 'insert 2 tables', (hrtime(true) - $s) / 1e9);
$s = hrtime(true);
$db->execute('CREATE INDEX ia ON a(k)');
$db->execute('CREATE INDEX ib ON b(a_id)');
printf("%-22s %8.4fs\n", 'create indexes', (hrtime(true) - $s) / 1e9);
$t('point select pk', function () use ($db, $n) {
    for ($i = 1; $i <= 2000; $i++) $db->execute('SELECT v FROM a WHERE id = ?', [($i * 37) % $n + 1]);
});
$t('indexed lookup', function () use ($db) {
    for ($i = 0; $i < 200; $i++) $db->execute('SELECT id FROM a WHERE k = ?', [$i % 100]);
});
$t('full scan filter', fn() => $db->execute('SELECT COUNT(*) FROM a WHERE x > 100.5 AND v LIKE ?', ['%9']));
$t('group by', fn() => $db->execute('SELECT k, COUNT(*), AVG(x) FROM a GROUP BY k'));
$t('order by limit', fn() => $db->execute('SELECT id FROM a ORDER BY x DESC LIMIT 100'));
$t('join indexed', fn() => $db->execute('SELECT COUNT(*) FROM a JOIN b ON b.a_id = a.id WHERE b.w = 3'));
$t('join + group', fn() => $db->execute('SELECT a.k, SUM(b.w) FROM a JOIN b ON b.a_id = a.id GROUP BY a.k'));
$t('update by pk', function () use ($db, $n) {
    $db->execute('BEGIN');
    for ($i = 1; $i <= 2000; $i++) $db->execute('UPDATE a SET x = ? WHERE id = ?', [$i, ($i * 13) % $n + 1]);
    $db->execute('COMMIT');
});
