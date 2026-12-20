<?php
declare(strict_types=1);
// PHP side of backup_cross.py and ops_cross.py. Usage: backup_php.php make <dir> [commits] | more <dir> <commits>
require __DIR__ . '/../../src/Sql.php';
use GrugletDB\LocalStore;
use function GrugletDB\openDatabase;

[$script, $mode, $dir] = $argv;
$db = openDatabase('lsm-o1', new LocalStore($dir));
$first = $mode === 'make' ? 0 : (int) $argv[4];
$count = (int) ($argv[3] ?? 12);
for ($i = $first; $i < $first + $count; $i++) {
    $t = $db->begin();
    for ($j = 0; $j < 15; $j++) $t->put(sprintf('k%03d', ($i * 7 + $j) % 50), "v$i-$j" . str_repeat('x', 150));
    $t->delete(sprintf('k%03d', $i % 50));
    $t->commit();
    if ($i % 5 === 4) $db->compact(2);
}
echo "ok\n";
