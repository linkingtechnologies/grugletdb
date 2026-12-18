<?php
declare(strict_types=1);
// Emits canonical-JSON cases for the Python encoder: floats as IEEE bits, strings as UTF-8 hex.
// Usage: php canonical_cases.php [count]
require __DIR__ . '/../../src/Storage.php';
require __DIR__ . '/../../src/CanonicalJson.php';

use GrugletDB\CanonicalJson;

mt_srand(20240607);
$n = (int) ($argv[1] ?? 20000);
$floats = [];
$special = [0.0, -0.0, 1.0, -1.0, 0.1, 1e15, 1e16, 1e17, 1e-4, 1e-5, 1e21, 5e-324, 1.7976931348623157e308,
    123456789012345.6, 1234567890123456.7, 0.30000000000000004, 100.0, 2.5e-7, 9007199254740993.0, 4.35, 0.5];
foreach ($special as $v) $floats[] = $v;
for ($i = 0; $i < $n; $i++) {
    switch ($i % 4) {
        case 0: $v = unpack('E', random_bytes(8))[1]; break;
        case 1: $v = (mt_rand() / mt_getrandmax()) * 10 ** mt_rand(-30, 30); break;
        case 2: $v = (float) mt_rand(-1000000, 1000000) * 10 ** mt_rand(0, 20); break;
        default: $v = round(mt_rand() / 7, mt_rand(0, 8)); break;
    }
    if (is_finite($v)) $floats[] = $v;
}
$out = ['floats' => [], 'strings' => []];
foreach ($floats as $v) $out['floats'][] = [bin2hex(pack('E', $v)), CanonicalJson::encode($v)];
$ranges = [[0, 0x7f], [0x80, 0x7ff], [0x800, 0xd7ff], [0xe000, 0xffff], [0x10000, 0x10ffff]];
for ($i = 0; $i < $n / 4; $i++) {
    $s = '';
    for ($j = mt_rand(0, 12); $j > 0; $j--) {
        [$lo, $hi] = $ranges[mt_rand(0, count($ranges) - 1)];
        $s .= mb_chr(mt_rand($lo, $hi), 'UTF-8');
    }
    $out['strings'][] = [bin2hex($s), CanonicalJson::encode($s)];
}
echo json_encode($out);
