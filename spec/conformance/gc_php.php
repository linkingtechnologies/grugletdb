<?php
declare(strict_types=1);
// PHP side of gc_cross.py. Usage: gc_php.php make <dir> | collect <dir> <retain> | verify <dir>
require __DIR__ . '/../../src/Sql.php';
require __DIR__ . '/../../src/Integrity.php';
use GrugletDB\{LocalStore, Integrity};
use function GrugletDB\openDatabase;

[$script, $mode, $dir] = $argv;
$db = openDatabase('lsm-o1', new LocalStore($dir));
if ($mode === 'make') {
    for ($i = 0; $i < 30; $i++) {
        $t = $db->begin();
        for ($j = 0; $j < 20; $j++) $t->put(sprintf('k%03d', ($i * 7 + $j) % 60), "v$i-$j" . str_repeat('x', 200));
        $t->delete(sprintf('k%03d', $i));
        $t->commit();
        if ($i % 9 === 8) $db->compact(2);
    }
    echo "ok\n";
} elseif ($mode === 'collect') {
    $r = $db->collect((int) $argv[3]);
    echo json_encode($r), "\n";
} else {
    Integrity::check($db, true);
    $items = [];
    foreach ($db->engine->rows($db->state($db->commits->head())) as $k => $v) $items[bin2hex((string) $k)] = md5((string) $v);
    echo json_encode($items), "\n";
}
