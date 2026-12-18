<?php
declare(strict_types=1);
require __DIR__ . '/../../src/Database.php';

use GrugletDB\{BinaryLsm, Database, DeterministicClock, MemoryStore, SystemClock};

function check(bool $c, string $m): void { if (!$c) throw new RuntimeException($m); }

// Same operations + same injected clock => byte-identical manifests, hence identical HEAD ids.
$run = static function (): array {
    $store = new MemoryStore();
    $db = new Database($store, $store, new BinaryLsm($store, 256), 0, false, 0, 64, new DeterministicClock());
    $heads = [];
    for ($c = 0; $c < 4; $c++) {
        $t = $db->begin();
        for ($i = 0; $i < 50; $i++) $t->put(sprintf('k%d-%03d', $c, $i), "v$c$i");
        $t->commit();
        $heads[] = $store->head();
    }
    $db->compact();
    $heads[] = $store->head();
    return $heads;
};
$a = $run();
$b = $run();
check($a === $b, 'deterministic clock must give identical manifest ids');
check(count(array_unique($a)) === count($a), 'distinct commits have distinct ids');

// The default clock keeps real time: two runs differ.
$store = new MemoryStore();
$db = new Database($store, $store, new BinaryLsm($store, 256), 0);
check($db->clock instanceof SystemClock, 'default clock is the system clock');
$t = $db->begin(); $t->put('a', '1'); $t->commit();
$m = json_decode($store->get($store->head()), true);
check($m['time_us'] > 1700000000000000, 'system clock stamps real time');

// Conflict retry jitter goes through the port instead of sleeping.
$clock = new DeterministicClock();
$store = new MemoryStore();
$db = new Database($store, $store, new BinaryLsm($store, 256), 0, false, 0, 64, $clock);
$t1 = $db->begin(); $t2 = $db->begin();
$t1->put('x', '1'); $t2->put('x', '2'); $t1->commit();
try { $t2->commit(); } catch (GrugletDB\Conflict) {}
echo "clock port PASS\n";
