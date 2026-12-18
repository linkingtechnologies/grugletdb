<?php
declare(strict_types=1);
// PHP side of encryption_cross.py.
// Usage: encryption_php.php vectors <keyfile> | open <keyfile> <purpose> <hexenvelope> | seal <keyfile> <purpose> <hexdata>
//        | make <dir> <keyfile> | add <dir> <keyfile> | verify <dir> <keyfile> | budget-init <keyfile> <path>
//        | budget-status <keyfile> <path> | budget-seal <keyfile> <path> <hexdata>
require __DIR__ . '/../../src/Sql.php';
require __DIR__ . '/../../src/Integrity.php';
require __DIR__ . '/../../src/GcmBudget.php';
use GrugletDB\{LocalStore, Integrity, Aes256Gcm, GcmBudget};
use function GrugletDB\openDatabase;

$mode = $argv[1];
if ($mode === 'vectors' || $mode === 'open' || $mode === 'seal') {
    $p = Aes256Gcm::fromKeyFile($argv[2]);
    if ($mode === 'vectors') {
        $ids = [];
        foreach (['', "\0", 'hello', str_repeat("\xff", 1000)] as $v) $ids[bin2hex($v)] = $p->objectId($v);
        echo json_encode(['domain' => $p->domain(), 'ids' => $ids]), "\n";
    } elseif ($mode === 'open') {
        echo bin2hex($p->open($argv[3], hex2bin($argv[4]))), "\n";
    } else {
        echo bin2hex($p->seal($argv[3], hex2bin($argv[4]))), "\n";
    }
    exit(0);
}
if (str_starts_with($mode, 'budget-')) {
    $p = Aes256Gcm::fromKeyFile($argv[2]);
    if ($mode === 'budget-init') {
        GcmBudget::initialize($p, $argv[3], 1000, 1000000);
        echo "ok\n";
    } elseif ($mode === 'budget-status') {
        echo json_encode(GcmBudget::openLedger($p, $argv[3])->status()), "\n";
    } else {
        echo bin2hex(GcmBudget::openLedger($p, $argv[3], 4)->seal('object:test', hex2bin($argv[4]))), "\n";
    }
    exit(0);
}
[$script, , $dir, $keyfile] = $argv;
$db = openDatabase('lsm-o1', new LocalStore($dir, encryption: Aes256Gcm::fromKeyFile($keyfile)));
if ($mode === 'make' || $mode === 'add') {
    $from = $mode === 'make' ? 0 : 100;
    for ($i = $from; $i < $from + 12; $i++) {
        $t = $db->begin();
        for ($j = 0; $j < 15; $j++) $t->put(sprintf('k%03d', ($i * 7 + $j) % 60), "php$i-$j" . str_repeat('x', 150));
        $t->delete(sprintf('k%03d', $i % 60));
        $t->commit();
        if ($i % 5 === 4) $db->compact(2);
    }
    echo "ok\n";
} else {
    Integrity::check($db, true);
    $items = [];
    foreach ($db->engine->rows($db->state($db->commits->head())) as $k => $v) $items[bin2hex((string) $k)] = md5((string) $v);
    echo json_encode($items), "\n";
}
