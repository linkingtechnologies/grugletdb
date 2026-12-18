<?php

declare(strict_types=1);

// Concurrent writers that never handle Conflict themselves. See concurrency.py.
require __DIR__ . '/../../src/GrugletDB.php';

use GrugletDB\{LocalStore, Aes256Gcm, Integrity};

[, $mode, $dir] = $argv;
$cipher = getenv('GRUGLET_TEST_ENCRYPT') ? new Aes256Gcm(str_repeat('k', 32)) : null;
$db = GrugletDB\openSql(new LocalStore($dir, encryption: $cipher), 'lsm-o1', 32, 20, 8);

if ($mode === 'init') {
    $db->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, w INTEGER)');
    $db->execute('CREATE TABLE c(id INTEGER PRIMARY KEY, n INTEGER)');
    $db->execute('INSERT INTO c VALUES(1,0)');
} elseif ($mode === 'worker') {
    for ($i = 0; $i < 40; $i++) {
        $db->execute('INSERT INTO t(w) VALUES(?)', [(int) $argv[3]]);
        $db->transaction(function ($db) {
            $n = $db->query('SELECT n FROM c WHERE id=1')->fetch()[0];
            $db->execute('UPDATE c SET n=? WHERE id=1', [$n + 1]);
        }, 1000);
    }
    echo 'ok';
} else {
    $raw = GrugletDB\openDatabase('lsm-o1', new LocalStore($dir, encryption: $cipher), 0);
    echo json_encode([
        'rows' => $db->query('SELECT count(*) FROM t')->fetch()[0],
        'counter' => $db->query('SELECT n FROM c')->fetch()[0],
        'integrity' => Integrity::check($raw, true)['ok']
    ]);
}
