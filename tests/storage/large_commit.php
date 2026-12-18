<?php

declare(strict_types=1);

// SPDX-License-Identifier: LGPL-3.0-only
// A transaction far over the 2 MiB of a group request: committing it must not build that request first.
//   php -n -d memory_limit=96M tests/storage/large_commit.php DIRECTORY
require __DIR__ . '/../../src/GrugletDB.php';

use GrugletDB\LocalStore;

use function GrugletDB\openDatabase;

$checks = 0;
function ck(bool $ok, string $label): void {
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL ' . $label);
    ++$checks;
}

$dir = $argv[1] ?? null;
if ($dir === null) {
    fwrite(STDERR, "usage: large_commit.php DIRECTORY\n");
    exit(2);
}
$store = new LocalStore($dir);
$db = openDatabase('lsm-o1', $store);
$published = static fn (): int => $store->groupMetrics['direct_groups'] + $store->groupMetrics['transactions_published'];
$key = static fn (int $i): string => sprintf('large:%032x:%016x', $i % 997, $i);

// A small transaction takes the group path.
$t = $db->begin();
$t->put('small', 'x');
$t->commit();
ck($published() > 0, 'a small commit is grouped');

$rows = 100000;
$t = $db->begin();
for ($i = 0; $i < $rows; $i++) $t->put($key($i), '');
$before = $published();
memory_reset_peak_usage();
$held = memory_get_usage();
$t->commit();
$extra = (memory_get_peak_usage() - $held) / 1048576;
ck($published() === $before, 'a large commit is published on its own');
ck($extra < 40, sprintf('commit of %d writes used %.0f MB more', $rows, $extra));

$t = (openDatabase('lsm-o1', new LocalStore($dir)))->begin();
foreach ([0, 1, 996, 997, $rows - 1] as $i) ck($t->get($key($i)) === '', "row $i");
ck($t->get('small') === 'x', 'earlier commit');
// Stream every visible record, without materializing another 100,000-row map.
$actual = hash_init('sha256');
$count = 0;
foreach ($t->rows() as $k => $v) {
    hash_update($actual, $k . "\0" . $v . "\n");
    ++$count;
}
$t->rollback();
$expected = hash_init('sha256');
// The first key component is i modulo 997, so generate in lexical order.
for ($bucket = 0; $bucket < 997; ++$bucket) {
    for ($i = $bucket; $i < $rows; $i += 997) {
        hash_update($expected, $key($i) . "\0\n");
    }
}
hash_update($expected, "small\0x\n");
ck($count === $rows + 1, 'exact visible record count');
ck(hash_final($actual) === hash_final($expected), 'full ordered dataset digest after reopen');

echo sprintf('large commit: %d checks PASS (%.0f MB above the write set)', $checks, $extra), "\n";
