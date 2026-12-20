<?php
declare(strict_types=1);
// Applies a JSON operation script to a plaintext local store with a DeterministicClock.
// Usage: php cross_write_apply.php <store dir> <script.json> <plain|packed> [slice]
// script: list of {"op":"commit","puts":[[hexkey,hexvalue]...],"deletes":[hexkey...]} | {"op":"compact"} | {"op":"slice","offset":N,"length":N}
require __DIR__ . '/../../src/Integrity.php';

use GrugletDB\{BinaryLsm, Database, DeterministicClock, Integrity, LocalStore};

[$script, $dir, $file, $mode] = $argv;
$store = new LocalStore($dir);
$pack = $mode === 'packed' ? 4096 : 0;
$engine = new BinaryLsm($store, 256, 1024, $pack);
$db = new Database($store, $store, $engine, 0, ($argv[4] ?? '') === 'group', 0, 64, new DeterministicClock());
foreach (json_decode(file_get_contents($file), true) as $op) {
    if ($op['op'] === 'commit') {
        $t = $db->begin();
        foreach ($op['puts'] as [$k, $v]) $t->put(hex2bin($k), hex2bin($v));
        foreach ($op['deletes'] as $k) $t->delete(hex2bin($k));
        $t->commit();
    } elseif ($op['op'] === 'compact') {
        $db->compact(2, false);
    } else {
        // Slice compaction through the engine, published like Database::compactInner does.
        $base = $db->state($store->head());
        $merged = $engine->compactSlice($base, $op['offset'], $op['length']);
        $head = $store->head();
        $store->compareAndSwap($head, $db->manifest($head, $merged, null));
    }
}
Integrity::check($db, false); // throws on any physical or logical inconsistency
echo $store->head() . "\n";
