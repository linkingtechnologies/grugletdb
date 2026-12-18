<?php
declare(strict_types=1);
// Writes a plaintext local store and the expected visible key/value set (hex) for cross-language reading.
// Usage: php cross_generate.php <store dir> <expected.json> <plain|packed|o1> [clock]
require __DIR__ . '/../../src/Database.php';

use GrugletDB\{BinaryLsm, Database, DeterministicClock, LocalStore};

[$script, $dir, $out, $mode] = $argv;
$store = new LocalStore($dir);
$pack = $mode === 'packed' ? 4096 : 0;
$db = new Database($store, $store, new BinaryLsm($store, 256, 1024, $pack), 0, false, 0, 64, new DeterministicClock());

$keys = [];
for ($i = 0; $i < 300; $i++) $keys[] = sprintf('k%05d', $i);
foreach (['', '0', '10', '2', '007', "\xff\0", "bin\x00\x01\xfe", 'zz', 'k00001a', "é€\u{1f600}"] as $k) $keys[] = $k;

$put = static function (array $ks, string $tag) use ($db): void {
    $t = $db->begin();
    foreach ($ks as $k) $t->put((string) $k, $tag . '-' . bin2hex((string) $k) . str_repeat('x', strlen((string) $k) * 3));
    $t->commit();
};
$put(array_slice($keys, 0, 200), 'a');          // first run
$put(array_slice($keys, 100, 150), 'b');        // overwrites part of it
$put(array_slice($keys, 250), 'c');             // new keys, small run
$t = $db->begin();
foreach ([5, 120, 130, 305] as $i) $t->delete((string) $keys[$i]);   // tombstones, including a key in an older run
$t->put((string) $keys[130], 'revived');
$t->put('big', str_repeat('z', 3000));
$t->commit();
if ($mode !== 'o1') $db->compact(2, true);       // merge some runs, leave others
$t = $db->begin();
$t->put('late', 'after-compaction');
$t->delete((string) $keys[6]);
$t->commit();

$expected = [];
$t = $db->begin();
foreach ($t->rows() as $k => $v) $expected[bin2hex((string) $k)] = bin2hex($v);
$t->rollback();
$state = $db->state($store->head());
file_put_contents($out, json_encode([
    'mode' => $mode,
    'head' => $store->head(),
    'runs' => count($state['runs']),
    'missing' => array_map('bin2hex', ['nope', "k99999", "\x01", 'k00001b']),
    'expected' => $expected,
], JSON_UNESCAPED_SLASHES));
echo count($expected) . " keys, " . count($state['runs']) . " runs\n";
