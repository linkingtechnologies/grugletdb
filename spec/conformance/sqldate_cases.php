<?php
declare(strict_types=1);
// Emits date/time cases for the Python port (python/grugletdb/sql/sqldate.py).
// Every value is a Values::tag list; the result is tagged the same way, {"err": message} for SqlError,
// or {"fatal": class} for a PHP Error (an int overflow in a typed property is a TypeError).
// Usage: php sqldate_cases.php [count]
require __DIR__ . '/../../src/Sql.php';

use GrugletDB\Sql\{Blob, Values, SqlDate, SqlError};

mt_srand(20260102);
$n = (int) ($argv[1] ?? 3000);
SqlDate::$now = 1700000000123 + 210866760000000;

function enc(mixed $v): array {
    if (is_array($v)) return ['l', array_map('enc', $v)];
    return Values::tag($v);
}

function pick(array $a): mixed {
    return $a[mt_rand(0, count($a) - 1)];
}

$cases = [];
function run(string $op, array $a, array $p, callable $f): void {
    global $cases;
    try {
        $r = enc($f());
    } catch (SqlError $e) {
        $r = ['err' => $e->getMessage()];
    } catch (\Error $e) {
        $r = ['fatal' => get_class($e)];
    }
    $cases[] = ['op' => $op, 'a' => array_map('enc', $a), 'p' => $p, 'r' => $r];
}

function all(array $args, string $fmt = '%Y-%m-%d %H:%M:%f|%j|%W|%w|%J|%s'): void {
    run('date', $args, [], fn() => SqlDate::date($args));
    run('time', $args, [], fn() => SqlDate::time($args));
    run('datetime', $args, [], fn() => SqlDate::datetime($args));
    run('julianday', $args, [], fn() => SqlDate::julianday($args));
    run('unixepoch', $args, [], fn() => SqlDate::unixepoch($args));
    run('strftime', $args, [bin2hex($fmt)], fn() => SqlDate::strftime($fmt, $args));
}

$bases = [
    '2024-02-29', '2024-02-30', '2023-02-29', '2024-12-31', '2000-01-01', '1970-01-01', '1969-12-31', '0000-01-01', '0000-00-01',
    '0000-12-31', '9999-12-31', '9999-12-31 23:59:59.999', '10000-01-01', '14712-12-31', '-4713-11-24', '-4713-11-23', '-4714-01-01',
    '-0001-03-15', '-0000-01-01', '2024-13-01', '2024-00-10', '2024-01-32', '2024-1-1', '24-01-01', '2024/01/01', '2024-01-01T12:34:56',
    '2024-01-01 12:34:56', '2024-01-01  \t12:34', '2024-01-01T24:00:00', '2024-01-01 24:00', '2024-01-01 25:00', '2024-01-01 12:60',
    '2024-01-01 12:34:60', '2024-01-01 12:34:56.', '2024-01-01 12:34:56.7', '2024-01-01 12:34:56.789', '2024-01-01 12:34:56.9999',
    '2024-01-01 12:34:56.123456789012345', '2024-01-01 12:34:56Z', '2024-01-01 12:34:56z', '2024-01-01 12:34:56 Z', '2024-01-01 12:34:56+05:30',
    '2024-01-01 12:34:56-05:30', '2024-01-01 12:34+14:00', '2024-01-01 12:34-14:59', '2024-01-01 12:34+15:00', '2024-01-01 12:34+05',
    '2024-01-01 12:34+05:3', '2024-01-01 12:34 +05:30 ', '2024-01-01 12:34Zx', '2024-01-01 12:34 UTC', '2024-01-01x', '2024-01-01 ',
    '2024-01-01Tx', '2024-01-01 12', '2024-01-01 12:3', '2024-01-01 +00:00', '2024-01-01 +01:00', '0000-01-01 00:00:00+01:00',
    '9999-12-31 23:59:59-01:00', '9999-12-31 23:59:59+01:00', '0000-01-01 00:00:00+00:00',
    '12:34', '12:34:56', '12:34:56.789', '24:00', '24:00:00', '00:00', '23:59:59.999999', '12:34+01:00', '12:34-01:00', '12:34Z', '12:3',
    '1:34', '12:34:5', '12:34:56x', ' 12:34', '12:34 ',
    'now', 'NOW', 'Now', 'now ', ' now', 'nowx', 'noww', '',
    '0', '1', '-1', '2460000', '2460000.5', '2451544.5', '2440587.5', '0.0', '5373484.4999', '5373484.5', '5373484.49999999', '5373485', '1e3', '1E3', '+5', ' 12 ', '1e', '.5', '5.', '.', '+.5', '-.5',
    '1700000000', '1700000000.5', '-210866760000', '253402300799', '253402300800', '4.6e14', '1e300', '1e999', '-1e999', '0x10', 'abc', '2024', '2024-01',
    "2024-01-01\0", "2024-01-01\0 12:00", "now\0", "\t2460000\n", "12:34\0", '2024-01-01 12:34:56.7e', '2024-01-01 -01:00', '2024-01-01T', 'T12:34',
];
$numbers = [0, 1, -1, 2460000, 2460000.5, 2451544.5, 0.0, 5373484.0, 5373484.5, 5373484.4999999, 5373485, 1700000000, 1700000000.5, 253402300799,
    -210866760000, -210866760001, 253402300800.0, 4.6e14, -1.0, -0.0, 0.5, 1e-9, 1e15, 1e18, 1e22, 1e308, -1e308, INF, -INF, 9223372036854775807, -9223372036854775807 - 1,
    2440587.5, 2440587.4999999, 2415020.5, 1721059.5, 1721425.5, 3912075.5, 5373484.4999999999, 86400.0, 86399.9999, 0.1, 100.0, 365.25];
$mods = [
    '+1 day', '-1 day', '+1 days', '+1 DAY', '+1 Days', ' +1 day', '+ 1 day', '+1  day', '+1day', '1 day', '+0 days', '+1.5 days', '-1.5 days', '+0.5 day',
    '+1 month', '-1 month', '+1 months', '+13 months', '-13 months', '+12 months', '-12 months', '+24 months', '-25 months', '+0 months', '+1.5 months', '-1.5 months',
    '+0.99 months', '+1 year', '-1 year', '+1 years', '+4 years', '-4 years', '+0.5 years', '-0.5 years', '+1.25 years', '+8000 years', '-8000 years', '+9999 years',
    '+14712 years', '+14713 years', '-14713 years', '+176545 months', '+176546 months', '+1 hour', '-1 hour', '+1 hours', '+24 hours', '+36.5 hours', '-0.5 hour',
    '+1 minute', '-1 minute', '+90 minutes', '+1.5 minutes', '+1 second', '-1 second', '+1 seconds', '+0.5 second', '-0.5 seconds', '+0.0004 seconds', '+0.0005 second',
    '-0.0005 second', '+3600 seconds', '+86400 seconds', '+86399.9996 seconds', '+5373484 days', '-5373484 days', '+5373485 days', '+5373484.9 days',
    '+463000000000000 seconds', '+464269060800 seconds', '+7.7379e12 minutes', '+1.2896e11 hours', '+1e300 days', '+1e999 days', '-1e999 days',
    '+4.6427e+14 seconds', '+4.6426e+14 seconds', '-4.6426e+14 seconds', '+1 sec', '+1 secs', '+1 s', '+1 mins', '+1 min', '+1 hrs', '+1 yrs', '+1 week', '+1 weeks', '+1 decade',
    '+1 monthsx', '+1 minutess', '+1 seconds ', '+1 day ', '+1 day x', '+1 century', '+abc days', '+ days', '+days', '+1.days', '+.5 days', '+5. days', '+1e2 days',
    '+1 daysss', '+1 dayssssss', '+1 daysssssss', '+1 dayssssssss',
    '+01:00', '-01:00', '+01:30:15', '+01:30:15.5', '-01:30:15.5', '01:30', '+24:00', '+00:00', '+12:34:56.789', '+25:00', '+01:60', '+01:30Z', '+01:30+01:00', '+01:30 x', '-24:00',
    '+01:30:45.123456', '+23:59:59.9999', '+1:30', '+01', '+01:', '+ 01:30', '+0 : 30',
    'start of day', 'start of month', 'start of year', 'START OF MONTH', 'Start Of Year', 'start of week', 'start of', 'start of ', 'start of  month', 'start of month ', 'start of decade', 'startof month',
    'weekday 0', 'weekday 1', 'weekday 2', 'weekday 3', 'weekday 4', 'weekday 5', 'weekday 6', 'weekday 7', 'weekday -1', 'weekday 1.0', 'weekday 1.5', 'weekday  1', 'weekday 1 ', 'weekday', 'weekday ', 'weekday x',
    'WEEKDAY 3', 'weekday 6.0', 'weekday 0e0', 'weekday +3', 'weekday 6.9999999999999999',
    'unixepoch', 'UNIXEPOCH', 'unixepoch ', 'julianday', 'JulianDay', 'auto', 'AUTO', 'auto ', 'subsec', 'subsecond', 'subsecs', 'localtime', 'LOCALTIME', 'utc', 'UTC', 'localtime ', 'utc ',
    'ceiling', 'floor', 'x', 'abc', '?', '', ' ', '+', '-', '--1 day', "+1 day\0", "\0", 'u', 'a', 'j', 'l', 'w', 's', '+1 d',
];
$fmts = ['%Y-%m-%d', '%H:%M:%S', '%d', '%f', '%H', '%I', '%j', '%J', '%k', '%l', '%m', '%M', '%p', '%P', '%R', '%s', '%S', '%T', '%u', '%w', '%W', '%Y', '%%', '%', 'x%', '%%%', '%y', '%a', '%b', '%e',
    '%g', '%G', '%V', '%U', '%Z', '%z', '%c', '%D', '%F', '%h', '%n', '%t', '%x', '%X', '%Q', '%q', '%E', '%O', '%1', '% d', '', 'abc', 'no conversions', "nul\0byte %Y", "%\0", "%Y\xff%m", '%Y-%m-%d %H:%M:%f',
    '%J %s %j %W %w', '%f%f', '100%%', '%%d', '%d%d%d', 'é%Y'];

// Fixed cases: every base alone, in every function, and with every modifier.
foreach ($bases as $b) {
    all([$b]);
    foreach ($fmts as $f) if (mt_rand(0, 7) === 0) run('strftime', [$b], [bin2hex($f)], fn() => SqlDate::strftime($f, [$b]));
}
foreach ($numbers as $x) {
    all([$x]);
    all([$x, 'unixepoch']);
    all([$x, 'auto']);
    all([$x, 'julianday']);
    all([$x, 'unixepoch', 'localtime']);
    all([$x, 'auto', 'utc']);
    all([$x, 'unixepoch', 'start of year', 'weekday 2']);
}
all([]);
all([], '%s %f %J');
foreach ($mods as $m) {
    all(['2024-03-15 10:20:30.456', $m]);
    all([2460000.5, $m]);
    all([1700000000, $m]);
    all(['2024-03-15 10:20:30.456', 'unixepoch', $m]);
    all(['now', $m]);
    all([$m]);
    all(['0000-01-01', $m]);
    all(['9999-12-31 23:59:59.999', $m]);
    all(['2024-01-31', $m]);
    all(['2023-03-31 23:59:59.9996', $m]);
    all(['-4713-11-24 12:00', $m]);
    all([new Blob('2024-03-15'), $m]);
    all(['2024-03-15', new Blob($m)]);
}
foreach ($fmts as $f) {
    foreach (['2024-03-15 10:20:30.456', '2024-12-31 23:59:59.9995', '2021-01-01', '2023-01-01 00:00:00', '2022-01-02 13:05:06.5', '0000-01-01', '9999-12-31 23:59:59.999', '-4713-11-24 12:00:00', 'now', 'bad', '2024-06-30T12:00:00+02:00', '12:34'] as $d)
        run('strftime', [$d], [bin2hex($f)], fn() => SqlDate::strftime($f, [$d]));
    run('strftime', [], [bin2hex($f)], fn() => SqlDate::strftime($f, []));
    run('strftime', [2460000.5, 'subsec'], [bin2hex($f)], fn() => SqlDate::strftime($f, [2460000.5, 'subsec']));
    run('strftime', [null], [bin2hex($f)], fn() => SqlDate::strftime($f, [null]));
    run('strftime', ['2024-03-15', null], [bin2hex($f)], fn() => SqlDate::strftime($f, ['2024-03-15', null]));
}
// Every day of a few years, to check %j/%W/%w and calendar arithmetic.
for ($jd = 2451544; $jd < 2451544 + 800; $jd += 7) {
    $x = $jd + 0.5;
    run('strftime', [$x], [bin2hex('%Y-%m-%d %j %W %w')], fn() => SqlDate::strftime('%Y-%m-%d %j %W %w', [$x]));
}
foreach ([0, 1, 59, 60, 365, 366, 367, 400, 1000, 10000, 100000, 1000000, 2000000, 2400000] as $off)
    foreach ([-2, -1, 0, 1, 2] as $d)
        run('strftime', [$off + $d + 0.5], [bin2hex('%Y-%m-%d %j %W %w %J %s')], fn() => SqlDate::strftime('%Y-%m-%d %j %W %w %J %s', [$off + $d + 0.5]));
// Many large modifiers overflow an int property in PHP (TypeError).
all(array_merge(['2000-01-01'], array_fill(0, 40, '+460000000000000 seconds')));
all(array_merge(['2000-01-01'], array_fill(0, 40, '+4.6e14 seconds'), ['-4.6e14 seconds']));
all(['2000-01-01', '+4.6e14 seconds', '-4.6e14 seconds', '+4.6e14 seconds']);
all(['2000-01-01', 'localtime', 'utc', 'localtime', 'utc']);
all(['2024-07-01 12:00', 'utc', 'localtime']);
all(['2024-07-01 12:00Z', 'utc']);
all(['2024-07-01 12:00', 'localtime', 'start of month', '+1 month', 'utc']);

// Random combinations.
function randBase(): mixed {
    global $bases, $numbers;
    switch (mt_rand(0, 9)) {
        case 0: case 1: case 2: return pick($bases);
        case 3: return pick($numbers);
        case 4: return mt_rand(0, 1) ? mt_rand(1000000, 6000000) + mt_rand(0, 1000) / 1000.0 : mt_rand(-300000000000, 300000000000) / 1.0;
        case 5: return sprintf('%04d-%02d-%02d', mt_rand(0, 9999), mt_rand(0, 13), mt_rand(0, 32));
        case 6: return sprintf('%s%04d-%02d-%02d %02d:%02d:%02d.%d%s', mt_rand(0, 9) ? '' : '-', mt_rand(0, 9999), mt_rand(1, 12), mt_rand(1, 31), mt_rand(0, 24), mt_rand(0, 59), mt_rand(0, 59), mt_rand(0, 9999), pick(['', 'Z', '+01:00', '-03:30', ' +14:59', 'z']));
        case 7: return sprintf('%02d:%02d:%02d', mt_rand(0, 24), mt_rand(0, 59), mt_rand(0, 59));
        case 8: return mt_rand(-5, 5) * 10 ** mt_rand(0, 12) + mt_rand(0, 3) * 0.25;
        default:
            $s = '';
            for ($j = mt_rand(0, 12); $j > 0; $j--) $s .= pick(['0', '1', '2', '3', '9', '-', ':', ' ', 'T', 'Z', '.', '+', 'e', 'a']);
            return $s;
    }
}
function randMod(): mixed {
    global $mods;
    switch (mt_rand(0, 5)) {
        case 0: return sprintf('%s%d %s', pick(['+', '-', '']), mt_rand(0, 100000), pick(['seconds', 'minutes', 'hours', 'days', 'months', 'years', 'second', 'DAY']));
        case 1: return sprintf('%s%.3f %s', pick(['+', '-']), mt_rand(0, 100000) / 1000.0, pick(['seconds', 'minutes', 'hours', 'days', 'months', 'years']));
        case 2: return sprintf('%s%d %s', pick(['+', '-']), mt_rand(0, 9) * 10 ** mt_rand(0, 14), pick(['seconds', 'minutes', 'hours', 'days', 'months', 'years']));
        case 3: return sprintf('%s%02d:%02d:%02d.%03d', pick(['+', '-', '']), mt_rand(0, 25), mt_rand(0, 60), mt_rand(0, 60), mt_rand(0, 999));
        default: return pick($mods);
    }
}
for ($i = 0; $i < $n; $i++) {
    $args = [randBase()];
    for ($k = mt_rand(0, 4); $k > 0; $k--) $args[] = randMod();
    if (mt_rand(0, 40) === 0) $args[mt_rand(0, count($args) - 1)] = null;
    if (mt_rand(0, 60) === 0) $args = [];
    $op = pick(['date', 'time', 'datetime', 'julianday', 'unixepoch', 'strftime', 'strftime']);
    if ($op === 'strftime') {
        $f = mt_rand(0, 2) ? implode(' ', array_map(fn() => pick(['%d', '%f', '%H', '%j', '%J', '%m', '%M', '%s', '%S', '%w', '%W', '%Y', '%%']), range(0, mt_rand(0, 6)))) : pick($fmts);
        run('strftime', $args, [bin2hex($f)], fn() => SqlDate::strftime($f, $args));
    } else {
        run($op, $args, [], fn() => SqlDate::$op($args));
    }
}
echo json_encode(['tz' => date_default_timezone_get(), 'cases' => $cases], JSON_UNESCAPED_SLASHES);
