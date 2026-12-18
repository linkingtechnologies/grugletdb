<?php
declare(strict_types=1);
// Emits SQL value, printf and conversion cases for the Python port (python/grugletdb/sql).
// Every value is a Values::tag list; the result is tagged the same way, or {"err": message}.
// Usage: php sqlcore_cases.php [count]
require __DIR__ . '/../../src/Sql.php';

use GrugletDB\Sql\{Blob, Values, SqlPrintf, SqlError};

mt_srand(20260101);
$n = (int) ($argv[1] ?? 3000);

function enc(mixed $v): array {
    if (is_array($v)) return ['l', array_map('enc', $v)];
    if (is_bool($v)) return ['i', (string) (int) $v];
    return Values::tag($v);
}

function floatValue(): float {
    switch (mt_rand(0, 7)) {
        case 0: return unpack('E', random_bytes(8))[1];
        case 1: return (mt_rand() / mt_getrandmax()) * 10 ** mt_rand(-30, 30);
        case 2: return (float) mt_rand(-1000000, 1000000) * 10 ** mt_rand(0, 20);
        case 3: return round(mt_rand() / 7, mt_rand(0, 8));
        case 4: return mt_rand(-100000, 100000) / 1000.0 + 0.0005;
        case 5: return [0.5, 1.5, 2.5, 2.675, 1e15, 1e16, 1e22, 1e27, 1e-8, 5e-324, 1.7976931348623157e308, 0.1, 100.0, 4503599627370496.0, 9.5e14, 1e100][mt_rand(0, 15)];
        case 6: return (float) mt_rand(-50, 50);
        default: return mt_rand() / 1000000.0;
    }
}

function intValue(): int {
    switch (mt_rand(0, 3)) {
        case 0: return mt_rand(-20, 20);
        case 1: return [PHP_INT_MIN, PHP_INT_MAX, PHP_INT_MIN + 1, 0, 1, -1, 255, 1000000007][mt_rand(0, 7)];
        case 2: return mt_rand(-1000000, 1000000);
        default: return unpack('q', random_bytes(8))[1];
    }
}

function stringValue(): string {
    $fixed = ['', ' ', '0', '12', ' 12 ', '-7', '+7', '1e5', '1E-3', '0x10', 'abc', '12abc', '.5', '1.', '.', '-', '1e', '9223372036854775807',
        '9223372036854775808', '-9223372036854775808', '-9223372036854775809', '1e999', "1\0a", "\t\n3.5\f", 'é', 'ÀB', 'Hello World', '3.14abc', '007', '0.1', 'NaN', 'Inf', "a'b", '1,000'];
    if (mt_rand(0, 2) > 0) return $fixed[mt_rand(0, count($fixed) - 1)];
    $s = '';
    for ($j = mt_rand(0, 8); $j > 0; $j--) $s .= chr(mt_rand(0, 3) === 0 ? mt_rand(0, 255) : mt_rand(32, 126));
    return $s;
}

function anyValue(): mixed {
    switch (mt_rand(0, 6)) {
        case 0: return null;
        case 1:
        case 2: return intValue();
        case 3:
        case 4: return floatValue();
        case 5: return stringValue();
        default: return new Blob(stringValue());
    }
}

$cases = [];
function run(string $op, array $a, array $p, callable $f): void {
    global $cases;
    try {
        $r = enc($f());
    } catch (SqlError $e) {
        $r = ['err' => $e->getMessage()];
    }
    $cases[] = ['op' => $op, 'a' => array_map('enc', $a), 'p' => $p, 'r' => $r];
}

$types = ['INT', 'INTEGER', 'TEXT', 'BLOB', 'REAL', 'NUMERIC', 'VARCHAR(10)', 'DOUBLE', '', 'DECIMAL'];
$affs = ['INTEGER', 'TEXT', 'BLOB', 'REAL', 'NUMERIC'];
$colls = [null, 'NOCASE', 'RTRIM'];

for ($i = 0; $i < $n; $i++) {
    $v = anyValue();
    $w = anyValue();
    run('text', [$v], [], fn() => Values::text($v));
    run('number', [$v], [false], fn() => Values::number($v, false));
    run('number', [$v], [true], fn() => Values::number($v, true));
    $aff = $affs[mt_rand(0, 4)];
    run('apply', [$v], [$aff], fn() => Values::apply($v, $aff));
    $type = $types[mt_rand(0, count($types) - 1)];
    run('cast', [$v], [$type], fn() => Values::cast($v, $type));
    run('truth', [$v], [], fn() => Values::truth($v));
    run('compare', [$v, $w], [], fn() => Values::compare($v, $w));
    $c = $colls[mt_rand(0, 2)];
    run('compareWith', [$v, $w], [$c], fn() => Values::compareWith($v, $w, $c));
    $aa = [null, 'INTEGER', 'TEXT', 'REAL', 'NUMERIC', 'BLOB'][mt_rand(0, 5)];
    $ba = [null, 'INTEGER', 'TEXT', 'REAL', 'NUMERIC', 'BLOB'][mt_rand(0, 5)];
    run('compareAffinity', [$v, $w], [$aa, $ba], fn() => Values::compareAffinity($v, $w, $aa, $ba));
    run('integerKey', [$v], [], fn() => Values::integerKey($v));
    $row = [$v, $w, anyValue()];
    run('row', $row, [], fn() => bin2hex(Values::encodeRow($row)));
    run('quote', [$v], [], fn() => SqlPrintf::quote($v));
    if (is_float($v)) {
        $d = mt_rand(-2, 12);
        run('round', [$v], [$d], fn() => SqlPrintf::round($v, $d));
    }
    foreach ([-1, 0, 1, 5] as $d) run('round', [NAN], [$d], fn() => SqlPrintf::round(NAN, $d));
}
// Integer and literal forms that are not values.
foreach (['0', '1', '-1', '9223372036854775807', '9223372036854775808', '12345678901234567890', '007'] as $s)
    run('literal', [$s], ['int'], fn() => Values::literal('int', $s));
foreach (['0x0', '0xff', '0XFFFFFFFFFFFFFFFF', '0x7fffffffffffffff', '0x8000000000000000', '0x1234567890abcdef0'] as $s)
    run('literal', [$s], ['int'], fn() => Values::literal('int', $s));
foreach (['1.5', '1e10', '.5', '5.', '1e400'] as $s) run('literal', [$s], ['real'], fn() => Values::literal('real', $s));

// printf
$flags = ['-', '+', ' ', '#', '!', '0', ','];
$convs = ['d', 'i', 'r', 'u', 'x', 'X', 'o', 'p', 'f', 'e', 'E', 'g', 'G', 'c', 's', 'q', 'Q', 'w', 'z', '%', 'n', 'y'];
for ($i = 0; $i < $n * 4; $i++) {
    $f = '';
    for ($k = mt_rand(0, 2); $k > 0; $k--) $f .= chr(mt_rand(97, 122));
    $f .= '%';
    foreach ($flags as $fl) if (mt_rand(0, 5) === 0) $f .= $fl;
    $args = [];
    $stars = 0;
    $r = mt_rand(0, 5);
    if ($r === 0) { $f .= '*'; $stars++; } elseif ($r < 3) $f .= (string) mt_rand(1, 40);
    if (mt_rand(0, 2) === 0) {
        $f .= '.';
        if (mt_rand(0, 6) === 0) { $f .= '*'; $stars++; } else $f .= (string) mt_rand(0, 25);
    }
    if (mt_rand(0, 12) === 0) $f .= 'l';
    $f .= $convs[mt_rand(0, count($convs) - 1)];
    if (mt_rand(0, 3) === 0) $f .= mt_rand(0, 1) ? 'x' : '%d';
    for ($k = $stars + mt_rand(0, 2); $k > 0; $k--) $args[] = $k <= $stars ? mt_rand(-5, 30) : anyValue();
    $rest = $args;
    run('printf', $args, [bin2hex($f)], fn() => SqlPrintf::format($f, $rest));
}
$specials = ['%!.15g', '%!.20e', '%.3f', '%.0f', '%5.1f', '%e', '%g', '%G', '%#g', '%+.2e', '%,d', '%05d', '%-8s|', '%.2s', '%!.2s', '%10.3s', '%c', '%5c', '%.3c', '%lld', '%q', '%Q', '%w', '%z', '%r', '%x', '%#x', '%o', '%#o', '%p', '%5%', '%.60f', '%.30e', '%.99g', '%s%s%s', '%', 'abc%'];
foreach ($specials as $f) {
    for ($k = 0; $k < 12; $k++) {
        $args = [anyValue(), anyValue(), anyValue()];
        $a = $args;
        run('printf', $args, [bin2hex($f)], fn() => SqlPrintf::format($f, $a));
    }
    foreach ([0.0, 1.0, 0.1, 1e15, 123456.789, 5e-324, 1e300, 2.5, 0.5, -1.5, 1e22] as $x) {
        run('printf', [$x], [bin2hex($f)], fn() => SqlPrintf::format($f, [$x]));
    }
}
echo json_encode(['cases' => $cases], JSON_UNESCAPED_SLASHES);
