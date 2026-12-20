<?php
declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
// Worker of group_cross.py (stress): PHP side. Usage: php group_worker.php <store dir> <worker id> <transactions> <gate file>
// Every transaction writes one fresh key, so none conflicts; "TX <id> <key>" is printed before the commit, "OK <id>" after.
require __DIR__ . '/../../src/Database.php';
use GrugletDB\LocalStore;
use function GrugletDB\openDatabase;

[$script, $path, $worker, $ops, $gate] = $argv;
$db = openDatabase('lsm-o1', new LocalStore($path));
echo "READY\n";
fflush(STDOUT);
while (!is_file($gate)) { clearstatcache(true, $gate); usleep(500); }
for ($i = 0; $i < (int)$ops; $i++) {
    $key = "k:php:$worker:$i";
    $t = $db->begin();
    $t->put($key, "v$i");
    echo "TX {$t->id} $key\n";
    fflush(STDOUT);
    $t->commit();
    echo "OK {$t->id}\n";
    fflush(STDOUT);
}
echo "DONE\n";
