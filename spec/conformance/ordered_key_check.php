<?php
// SPDX-License-Identifier: LGPL-3.0-only
declare(strict_types=1);

require_once __DIR__ . '/../../src/GrugletDB.php';
require_once __DIR__ . '/../../src/Sql/OrderedKey.php';

use GrugletDB\Sql\{Blob, OrderedKey};

function tagged(array $tag): mixed {
    return match ($tag[0]) {
        'n' => null,
        'i' => (int) $tag[1],
        'r' => unpack('E', hex2bin($tag[1]))[1],
        't' => hex2bin($tag[1]),
        'b' => new Blob(hex2bin($tag[1])),
        default => throw new InvalidArgumentException('Unknown test tag')
    };
}

$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$keys = [];
foreach ($input['vectors'] as $v) {
    $keys[] = bin2hex(OrderedKey::tuple(array_map('tagged', $v['values']), $v['collations']));
}
$ids = array_map(fn ($v) => bin2hex(OrderedKey::rowid((int) $v)), $input['rowids']);
$invalid = 0;
foreach ([
    fn () => OrderedKey::tuple([1, 2], ['BINARY']),
    fn () => OrderedKey::tuple(['x' => 1]),
    fn () => OrderedKey::tuple([1], ['x' => 'BINARY']),
    fn () => OrderedKey::value('a', 'unknown'),
    fn () => OrderedKey::value([]),
    fn () => OrderedKey::value(new stdClass()),
    fn () => OrderedKey::value(fopen('php://memory', 'r')),
] as $case) {
    try {
        $case();
    } catch (InvalidArgumentException | \GrugletDB\Sql\SqlError $e) {
        $invalid++;
    }
}
echo json_encode(['keys'=>$keys, 'rowids'=>$ids, 'invalid'=>$invalid], JSON_THROW_ON_ERROR);
