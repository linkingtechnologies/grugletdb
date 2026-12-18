<?php
// SPDX-License-Identifier: LGPL-3.0-only
declare(strict_types=1);

require_once __DIR__ . '/../../src/GrugletDB.php';
require_once __DIR__ . '/../../src/Sql/OrderedKey.php';

use GrugletDB\Sql\{Blob, OrderedKey as O, Values};

$count = 0;
function check(bool $ok, string $label): void {
    global $count;
    if (!$ok) throw new RuntimeException('O1: ' . $label);
    $count++;
}
function real(string $hex): float {
    return unpack('E', hex2bin($hex))[1];
}

$values = [null, NAN, -INF, INF, PHP_INT_MIN, PHP_INT_MIN + 1, PHP_INT_MAX - 1, PHP_INT_MAX,
    (float) PHP_INT_MIN, (float) PHP_INT_MAX, 0, -0.0, 0.0, -1, 1, -1.0, 1.0, 0.5, -0.5,
    9007199254740991, 9007199254740992, 9007199254740993, 9007199254740994,
    9007199254740992.0, 9007199254740994.0, -9007199254740993,
    real('0000000000000001'), real('8000000000000001'), real('000fffffffffffff'),
    real('0010000000000000'), real('7fefffffffffffff'), real('ffefffffffffffff'),
    '', 'a', 'A', 'aa', 'z', 'a ', 'A ', 'a  ', "\0", "a\0b", "A\0B", "\xff",
    "\0\xff", "a\t", new Blob(''), new Blob('a'), new Blob("\0"), new Blob("\xff")];

mt_srand(123);
for ($i = 0; $i < 400; $i++) {
    $b = pack('NN', mt_rand(0, 0x7fffffff) | ($i % 2 ? 0x80000000 : 0),
        mt_rand(0, 0x7fffffff) | ($i % 3 ? 0x80000000 : 0));
    $values[] = unpack('J', $b)[1];
    $values[] = unpack('E', $b)[1];
}
foreach ([null, 'NOCASE', 'RTRIM'] as $coll) {
    $keys = array_map(fn ($v) => O::value($v, $coll), $values);
    $normalized = array_map([Values::class, 'normalize'], $values);
    foreach ($normalized as $i => $a) {
        foreach ($normalized as $j => $b) {
            $cmp = Values::compareWith($a, $b, $coll);
            check(($cmp <=> 0) === (strcmp($keys[$i], $keys[$j]) <=> 0), "pair $i/$j");
            if ($cmp !== 0) check(!str_starts_with($keys[$i], $keys[$j]), "component prefix $i/$j");
        }
    }
}
foreach ([
    [null, '10'], [NAN, '10'], [-INF, '2010'], [INF, '2050'], [-0.0, '2030'],
    [1, '204004328000000000000000'], [1.0, '204004328000000000000000'],
    [-1, '2020fbcd7fffffffffffffff'], [real('0000000000000001'), '204000008000000000000000'],
    ['', '300000'], ["\0\xff", '3000ffff0000'], [new Blob(''), '400000'],
] as [$value, $hex]) check(bin2hex(O::value($value)) === $hex, "golden $hex");

check(O::value('A', 'BINARY') === O::value('A'), 'BINARY alias');
check(O::value('A', 'NOCASE') === O::value('a'), 'NOCASE');
check(O::value('a  ', 'RTRIM') === O::value('a'), 'RTRIM');
$tuples = [[1, 'a'], [1, 'aa'], [1, 'z'], [1.0, 'A'], [2, ''], [null, 'z'], [-1, "\0"]];
foreach ($tuples as $a) foreach ($tuples as $b) {
    $cmp = Values::compare($a[0], $b[0]) ?: Values::compareWith($a[1], $b[1], 'NOCASE');
    check(($cmp <=> 0) === (strcmp(O::tuple($a, [null, 'NOCASE']), O::tuple($b, [null, 'NOCASE'])) <=> 0), 'tuple order');
}
check(str_starts_with(O::tuple([1, 'a']), O::tuple([1])), 'tuple prefix');
check(O::tuple([1, 'a']) === O::value(1) . O::value('a'), 'tuple composition');
$ids = [PHP_INT_MIN, PHP_INT_MIN + 1, -2, -1, 0, 1, PHP_INT_MAX];
foreach ($ids as $a) foreach ($ids as $b)
    check(($a <=> $b) === (strcmp(O::rowid($a), O::rowid($b)) <=> 0), 'rowid order');
check(bin2hex(O::rowid(PHP_INT_MIN)) === '0000000000000000', 'min rowid');
check(bin2hex(O::rowid(PHP_INT_MAX)) === 'ffffffffffffffff', 'max rowid');
try {
    O::tuple([1, 2], ['NOCASE']);
    throw new RuntimeException('O1 accepted mismatched arity');
} catch (InvalidArgumentException) {
    $count++;
}
echo "PASS O1 isolated codec: $count checks\n";
