<?php
declare(strict_types=1);
require __DIR__ . '/../../src/Storage.php';
require __DIR__ . '/../../src/CanonicalJson.php';

use GrugletDB\{CanonicalJson, StorageError};

mt_srand(12345);
$pool = ['"', '\\', '/', "\x00", "\x08", "\x0c", "\n", "\r", "\t", "\x1f", "\x7f", ' ', 'a', 'Z', '0', 'é', 'ß', '€', "\u{2028}", "\u{fffd}", "\u{ffff}", "\u{10000}", "\u{1f600}", "\u{10ffff}"];
$str = static function () use ($pool): string {
    $s = '';
    for ($n = mt_rand(0, 12); $n > 0; $n--) $s .= $pool[mt_rand(0, count($pool) - 1)];
    return $s;
};
$gen = static function (int $depth) use (&$gen, $str): mixed {
    switch (mt_rand(0, $depth > 3 ? 5 : 8)) {
        case 0: return null;
        case 1: return mt_rand(0, 1) === 1;
        case 2: return mt_rand(PHP_INT_MIN, PHP_INT_MAX);
        case 3: return mt_rand(-5, 5);
        case 4: case 5: return $str();
        case 6: return mt_rand(0, 1) ? mt_rand(-1000, 1000) / 8 : mt_rand() / mt_getrandmax() * 1e20;
        case 7: $a = []; for ($n = mt_rand(0, 4); $n > 0; $n--) $a[] = $gen($depth + 1); return $a;
        default: $a = []; for ($n = mt_rand(0, 4); $n > 0; $n--) $a[mt_rand(0, 3) ? $str() : (string) mt_rand(0, 9)] = $gen($depth + 1); return $a;
    }
};

$fail = 0;
for ($i = 0; $i < 20000; $i++) {
    $v = [$gen(0)];
    $expected = json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    if (CanonicalJson::encode($v) !== $expected) {
        if ($fail++ < 3) echo "MISMATCH\n  expected $expected\n  actual   " . CanonicalJson::encode($v) . "\n";
    }
}
$fixed = [[], [[]], ['k' => []], [3 => 'x'], [1 => 'a', 0 => 'b'], ['a' => ['b' => ['c' => 1]]], ['x' => "a/b\u{2028}"]];
foreach ($fixed as $v)
    if (CanonicalJson::encode($v) !== json_encode($v, JSON_UNESCAPED_SLASHES)) { $fail++; echo "FIXED MISMATCH " . json_encode($v) . "\n"; }

foreach (["\xff", "\xc3"] as $bad) {
    try { CanonicalJson::encode([$bad]); $fail++; echo "invalid UTF-8 accepted\n"; } catch (StorageError) {}
}
foreach ([NAN, INF] as $bad) {
    try { CanonicalJson::encode([$bad]); $fail++; echo "non-finite accepted\n"; } catch (StorageError) {}
}
echo $fail === 0 ? "canonical json PASS (20000 random documents)\n" : "canonical json FAIL $fail\n";
exit($fail === 0 ? 0 : 1);
