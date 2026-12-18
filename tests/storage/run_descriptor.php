<?php
declare(strict_types=1);
require __DIR__ . '/../../src/Database.php';

use GrugletDB\{BinaryLsm, BlockRef, Codec, Database, LocalStore, RunDescriptor, StorageError};

function check(bool $c, string $m): void { if (!$c) throw new RuntimeException($m); }
function rejects(array $r, bool $packed = true): bool {
    try { RunDescriptor::fromArray($r, $packed); } catch (StorageError) { return true; }
    return false;
}

// Real runs, plain and packed, must survive typed round trip with identical JSON bytes.
$runs = 0;
$packedSeen = false;
foreach ([0, 4096] as $packTarget) {
    $store = new LocalStore($argv[1] . "/p$packTarget");
    $db = new Database($store, $store, new BinaryLsm($store, 256, 1024, $packTarget), 0);
    for ($c = 0; $c < 3; $c++) {
        $t = $db->begin();
        for ($i = 0; $i < 200; $i++) $t->put(sprintf('k%d-%05d', $c, $i), str_repeat('v', 30 + $i % 7));
        $t->commit();
    }
    foreach ($db->state($store->head())['runs'] as $run) {
        unset($run['_ref']);
        $typed = RunDescriptor::fromArray($run, true);
        check(Codec::encode($typed->toArray()) === Codec::encode($run), "round trip bytes (pack $packTarget)");
        check($typed->isPacked() === ($packTarget > 0 && isset($run['blocks'][0]['offset'])), 'isPacked');
        $packedSeen = $packedSeen || $typed->isPacked();
        $runs++;
    }
}
check($runs >= 6 && $packedSeen, 'covered plain and packed runs');

// Rejections keep the previous validator's behaviour.
$id = str_repeat('a', 64);
$run = ['min' => '61', 'max' => '62', 'bloom' => base64_encode(str_repeat("\0", 8)), 'count' => 2,
    'blocks' => [['min' => '61', 'max' => '62', 'id' => $id]]];
check(!rejects($run), 'valid minimal run');
check(rejects($run + ['_ref' => $id]), '_ref in stored form');
check(rejects(['count' => 0] + $run), 'count < 1');
check(rejects(['blocks' => []] + $run), 'empty blocks');
check(rejects(['min' => '62', 'max' => '61'] + $run), 'min > max');
check(rejects(['min' => 'zz'] + $run), 'non hex bound');
check(rejects(['bloom' => '!!'] + $run), 'bad bloom');
check(rejects(['count' => 0, 'blocks' => $run['blocks']] + $run), 'count below blocks');
$b = $run['blocks'][0];
check(rejects(['blocks' => [['id' => 'x'] + $b]] + $run), 'bad block id');
check(rejects(['blocks' => [$b, $b]] + ['count' => 5] + $run), 'overlapping blocks');
check(rejects(['blocks' => [$b + ['offset' => 4, 'length' => 10]]] + $run, false), 'packed refused when not allowed');
check(rejects(['blocks' => [$b + ['offset' => 3, 'length' => 10, 'sha256' => $id]]] + $run), 'offset < 4');
check(rejects(['blocks' => [$b + ['pack_size' => 10]]] + $run), 'pack_size without sha256');
check(!rejects(['blocks' => [$b + ['offset' => 4, 'length' => 10, 'sha256' => $id, 'pack_size' => 20]]] + $run), 'valid packed block');
echo "run descriptor PASS ($runs runs)\n";
