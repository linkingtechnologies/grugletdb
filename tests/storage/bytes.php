<?php
declare(strict_types=1);
require __DIR__ . '/../../src/Storage.php';
require __DIR__ . '/../../src/Bytes.php';

use GrugletDB\{Bytes, StorageError};

$fail = 0;
$check = static function (string $name, bool $ok) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
    if (!$ok) $fail++;
};
$throws = static function (callable $f): bool {
    try { $f(); } catch (StorageError) { return true; }
    return false;
};

$check('putU32 known bytes', bin2hex(Bytes::putU32(0x01020304)) === '01020304');
$check('putU32 maximum', Bytes::putU32(0xffffffff) === "\xff\xff\xff\xff");
$check('putU32 zero', Bytes::putU32(0) === "\0\0\0\0");
$check('u32 reads at offset', Bytes::u32("ab\x00\x00\x01\x00cd", 2) === 256);
$check('u32 maximum is positive', Bytes::u32("\xff\xff\xff\xff", 0) === 4294967295);
$check('u32s four values', Bytes::u32s(pack('N4', 1, 2, 3, 0xfffffffe), 0, 4) === [1, 2, 3, 4294967294]);
$check('i64 minimum', Bytes::i64("\x80\0\0\0\0\0\0\0", 0) === PHP_INT_MIN);
$check('i64 minus one', Bytes::i64(str_repeat("\xff", 8), 0) === -1);
$check('i64 maximum', Bytes::i64("\x7f" . str_repeat("\xff", 7), 0) === PHP_INT_MAX);
$check('putU32 rejects negative', $throws(fn () => Bytes::putU32(-1)));
$check('putU32 rejects 2^32', $throws(fn () => Bytes::putU32(4294967296)));
$check('u32 rejects truncation', $throws(fn () => Bytes::u32("abc", 0)));
$check('u32 rejects offset past end', $throws(fn () => Bytes::u32("abcd", 1)));
$check('u32 rejects negative offset', $throws(fn () => Bytes::u32("abcdefgh", -1)));
$check('u32s rejects truncation', $throws(fn () => Bytes::u32s("abcdefg", 0, 2)));
$check('i64 rejects truncation', $throws(fn () => Bytes::i64("abcdefg", 0)));
for ($i = 0; $i < 1000; $i++) {
    $v = random_int(0, 0xffffffff);
    if (Bytes::u32(Bytes::putU32($v), 0) !== $v) { $check('u32 round trip', false); break; }
}
echo $fail === 0 ? "TOTAL PASS\n" : "TOTAL FAIL $fail\n";
exit($fail === 0 ? 0 : 1);
