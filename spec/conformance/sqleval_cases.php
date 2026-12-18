<?php
declare(strict_types=1);
// Emits SQL expression evaluator cases for the Python port (python/grugletdb/sql/evaluator.py).
// Each case holds the expression AST as the PHP parser produces it, the bound parameters, the schema (affinities,
// collations, table, row; every value a Values::tag list) and the outcome of the PHP Evaluator: a tagged value,
// {"err": message}, or the answer of a query method (mode "q").
// Usage: php sqleval_cases.php [count] [dates]
// "dates" adds the date and time functions; 'now' is fixed to NOW_MS on both sides.
require __DIR__ . '/../../src/Sql.php';

use GrugletDB\Sql\{Blob, Evaluator, FunctionRegistry, Parser, SqlDate, SqlError, Values};

mt_srand(20260214);
$count = (int) ($argv[1] ?? 6000);
$dates = in_array('dates', $argv, true);
const NOW_MS = 210866760000000 + 1796000000000;
SqlDate::$now = NOW_MS;

set_error_handler(static function (int $no, string $str): bool {
    if ($no === E_DEPRECATED) return true;
    throw new ErrorException($str, 0, $no);
});

const INT_MIN = PHP_INT_MIN;
const INT_MAX = PHP_INT_MAX;

function pick(array $a): mixed {
    return $a[mt_rand(0, count($a) - 1)];
}

function floatValue(): float {
    switch (mt_rand(0, 8)) {
        case 0: return unpack('E', random_bytes(8))[1];
        case 1: return (mt_rand() / mt_getrandmax()) * 10 ** mt_rand(-30, 30);
        case 2: return (float) mt_rand(-1000000, 1000000) * 10 ** mt_rand(0, 20);
        case 3: return round(mt_rand() / 7, mt_rand(0, 8));
        case 4: return mt_rand(-100000, 100000) / 1000.0 + 0.0005;
        case 5: return pick([0.5, 1.5, 2.5, -0.5, 2.675, 1e15, 1e16, 1e22, 1e27, 1e-8, 5e-324, 1.7976931348623157e308, 0.1, 100.0,
            4503599627370496.0, 9.5e14, 1e100, -0.0, 0.0, 9.2233720368547758e18, -9.2233720368547758e18, 1e19, -1e19, 3.0, -3.0, INF, -INF]);
        case 6: return (float) mt_rand(-50, 50);
        case 7: return mt_rand(-20, 20) / 4.0;
        default: return mt_rand() / 1000000.0;
    }
}

function intValue(): int {
    switch (mt_rand(0, 4)) {
        case 0: return mt_rand(-20, 20);
        case 1: return pick([INT_MIN, INT_MAX, INT_MIN + 1, INT_MAX - 1, 0, 1, -1, 255, 1000000007, 63, 64, 65, -63, -64, -65, 4294967296,
            2147483647, 2147483648, -2147483648, -2147483649, 0x7fffffff00000000, 3037000500, -3037000500, 4611686018427387904]);
        case 2: return mt_rand(-1000000, 1000000);
        default: return unpack('q', random_bytes(8))[1];
    }
}

function smallInt(): int {
    return mt_rand(0, 3) === 0
        ? pick([INT_MIN, INT_MAX, 2147483647, 2147483648, -2147483648, -2147483649, 4294967296, 4294967297, 1000000000, -1000000000, 100, -100])
        : mt_rand(-6, 10);
}

function fixedString(): string {
    return pick(['', ' ', '0', '12', ' 12 ', '-7', '+7', '1e5', '1E-3', '0x10', 'abc', '12abc', '.5', '1.', '.', '-', '1e', '9223372036854775807',
        '9223372036854775808', '-9223372036854775808', '-9223372036854775809', '1e999', "\t\n3.5\f", 'é', 'ÀB', 'Hello World', '3.14abc', '007',
        '0.1', 'NaN', 'Inf', "a'b", '1,000', 'ABC', 'abc  ', '  abc', 'Straße', '日本語', 'a,b,c', "line\nbreak", '😀x', 'İ', '1e2', '-0', '+.5e1']);
}

function invalidString(): string {
    return pick(["\xff", "a\xc3", "\xed\xa0\x80", "\xc0\x80", "\xf4\x90\x80\x80", "\xe6\x97", "ab\xffcd", "\x80abc", "é\xff", "a\0b", "\0", "x\0",
        "\xf0\x9f\x98", "abc\xe3\x81", "\xc3\xa9\xa9", "%\xff%"]);
}

function composed(): string {
    $pool = ['a', 'b', 'A', 'B', 'é', 'É', 'ß', '日本', '😀', "\u{301}", ' ', '%', '_', 'x', '0', '1', '-', '.', "'", "\t", 'z', 'İ', 'ǅ', ',', 'Z'];
    $s = '';
    for ($j = mt_rand(0, 6); $j > 0; $j--) $s .= pick($pool);
    return $s;
}

function textVal(): string {
    switch (mt_rand(0, 9)) {
        case 0: return invalidString();
        case 1:
        case 2:
        case 3: return fixedString();
        default: return composed();
    }
}

function patternValue(): string {
    $tok = ['a', 'b', 'A', '%', '_', '*', '?', '[a-c]', '[^a]', '[]a]', '[a-]', '[^]a]', '\\%', '\\_', '!%', 'é', '\\', '[', ']', 'x', '日', '[a-é]',
        '[é-日]', '[!-~]', '[]', '[^', '%%', '**', '[b-a]', ' ', '-', '1', '[0-9]', '[^0-9]'];
    $s = '';
    for ($j = mt_rand(0, 6); $j > 0; $j--) $s .= pick($tok);
    return mt_rand(0, 9) === 0 ? invalidString() : $s;
}

function stringValue(): string {
    return mt_rand(0, 1) ? textVal() : composed();
}

function anyValue(): mixed {
    switch (mt_rand(0, 7)) {
        case 0: return null;
        case 1:
        case 2: return intValue();
        case 3:
        case 4: return floatValue();
        case 5: return textVal();
        case 6: return new Blob(mt_rand(0, 2) ? textVal() : random_bytes(mt_rand(1, 6)));
        default: return pick([0, 1, -1, 1.0, 0.0, 'a', 'A', '', 'abc', 2, 3, 'x']);
    }
}

function numValue(): mixed {
    switch (mt_rand(0, 5)) {
        case 0: return intValue();
        case 1:
        case 2: return floatValue();
        case 3: return pick(['3.5', '-2', ' 7 ', '1e2', '0x10', 'abc', '12abc', '', '1e999', '.5']);
        case 4: return pick([0, 1, -1, 2, -2, 0.5, -0.5, 1.5, 10, 100, 1e308, -1e308, 0.0, -0.0, 1e999 > 0 ? INF : 0.0]);
        default: return mt_rand(-10, 10) / 4.0;
    }
}

// SQL text of a value: usually a literal, sometimes a bound parameter.
$P = [];
$S = [];

function param(mixed $v): string {
    global $P;
    $P[] = $v;
    $n = count($P);
    switch (mt_rand(0, 3)) {
        case 0: return '?' . $n;
        case 1: return ':n' . $n;
        default: return '?';
    }
}

function plainText(string $s): bool {
    return preg_match('//u', $s) === 1 && !str_contains($s, "\0");
}

function lit(mixed $v): string {
    if ($v === null) return 'NULL';
    $viaParam = mt_rand(0, 4) === 0;
    if (is_int($v)) {
        if ($viaParam) return param($v);
        if ($v === INT_MIN) return mt_rand(0, 1) ? '-9223372036854775808' : '0x8000000000000000';
        if (mt_rand(0, 7) === 0) return sprintf('0x%x', $v);
        return $v < 0 ? '(-' . (-$v) . ')' : (string) $v;
    }
    if (is_float($v)) {
        if ($viaParam) return param($v);
        if (is_nan($v)) return 'NULL';
        if (is_infinite($v)) return $v > 0 ? '1e999' : '(-1e999)';
        $neg = $v < 0 || ($v == 0.0 && str_starts_with(sprintf('%g', $v), '-'));
        $s = pick([sprintf('%.17e', abs($v)), sprintf('%.17e', abs($v)), sprintf('%.15g', abs($v))]);
        if (!str_contains($s, '.') && !str_contains($s, 'e') && !str_contains($s, 'E')) $s .= '.0';
        if (preg_match('/\A\d+\z/', $s)) $s .= '.0';
        return $neg ? '(-' . $s . ')' : $s;
    }
    if ($v instanceof Blob) {
        if ($viaParam) return param($v);
        return "x'" . bin2hex($v->bytes) . "'";
    }
    if (!plainText($v) || $viaParam) return param($v);
    return "'" . str_replace("'", "''", $v) . "'";
}

function column(): string {
    global $S;
    if (mt_rand(0, 40) === 0) return pick(['nope', 'u.c0', 'excluded.c1', 'c9']);
    $c = 'c' . mt_rand(0, 5);
    if ($S['excluded'] && mt_rand(0, 2) === 0) return 'excluded.' . $c;
    return match (mt_rand(0, 4)) {
        0 => $S['table'] . '.' . $c,
        1 => strtoupper($S['table']) . '.' . strtoupper($c),
        default => $c
    };
}

function leaf(): string {
    switch (mt_rand(0, 9)) {
        case 0:
        case 1:
        case 2:
        case 3: return lit(anyValue());
        case 4: return param(anyValue());
        case 5:
        case 6:
        case 7: return column();
        case 8: return pick(['TRUE', 'FALSE', 'NULL', '1', '0', '-1', "''", "'a'", "'A'", 'x\'\'']);
        default: return lit(numValue());
    }
}

function typed(string $k): string {
    switch ($k) {
        case 's': return mt_rand(0, 5) === 0 ? gen(1) : lit(textVal());
        case 'i': return lit(intValue());
        case 'sm': return lit(smallInt());
        case 'f': return lit(floatValue());
        case 'n': return lit(numValue());
        case 'p': return lit(patternValue());
        case 'e': return lit(pick(['\\', '!', 'x', '', 'ab', 'é', '%', '_', '[', null, 1, '日', "\xff", '😀']));
        case 'cp': return lit(pick([65, 0, 233, 0x10ffff, 0x110000, 0xd800, 0xdfff, -1, 128512, 0x7f, 0x80, 0x7ff, 0x800, 0xffff, 0x10000, '66', 65.7, 1e30, null, INT_MAX, INT_MIN]));
        case 'fmt': return lit(formatString());
        case 'r': return lit(pick([-2, -1, 0, 1, 2, 3, 5, 10, 30, 31, 100, INT_MAX, INT_MIN, 4294967297, null, '2', 1.7]));
        case 'big': return lit(pick([0, 1, 5, 100, 1000, 100000, 16777217, -1, -5, null, '7', INT_MAX, 40000]));
        case 'bigl': return lit(pick([0, 1, 5, 100, 16777215, 16777216, 16777217, 8388608, 8388609, -1, -5, null, 1048576, 1048577, '7']));
        default: return mt_rand(0, 3) === 0 ? gen(1) : lit(anyValue());
    }
}

function formatString(): string {
    $f = '';
    for ($k = mt_rand(0, 2); $k > 0; $k--) $f .= chr(mt_rand(97, 122));
    $f .= '%';
    foreach (['-', '+', ' ', '#', '!', '0', ','] as $fl) if (mt_rand(0, 5) === 0) $f .= $fl;
    $r = mt_rand(0, 5);
    if ($r === 0) $f .= '*'; elseif ($r < 3) $f .= (string) mt_rand(1, 40);
    if (mt_rand(0, 2) === 0) {
        $f .= '.';
        $f .= mt_rand(0, 6) === 0 ? '*' : (string) mt_rand(0, 25);
    }
    if (mt_rand(0, 12) === 0) $f .= 'l';
    $f .= pick(['d', 'i', 'r', 'u', 'x', 'X', 'o', 'p', 'f', 'e', 'E', 'g', 'G', 'c', 's', 'q', 'Q', 'w', 'z', '%', 'n', 'y', 's', 'd']);
    if (mt_rand(0, 3) === 0) $f .= pick(['x', '%d', ' %s', 'é']);
    if (mt_rand(0, 8) === 0) $f = pick(['%!.15g', '%.3f', '%e', '%g', '%,d', '%05d', '%-8s|', '%.2s', '%c', '%lld', '%q', '%Q', '%w', '%s%s%s', '%', 'abc%', '%5%']);
    return $f;
}

// Per-function argument kinds; unlisted arguments are any value.
const KINDS = [
    'length' => ['s'], 'lower' => ['s'], 'upper' => ['s'], 'abs' => ['n'], 'round' => ['f', 'r'], 'replace' => ['s', 's', 's'],
    'hex' => ['s'], 'trim' => ['s', 's'], 'ltrim' => ['s', 's'], 'rtrim' => ['s', 's'], 'substr' => ['s', 'sm', 'sm'],
    'substring' => ['s', 'sm', 'sm'], 'instr' => ['s', 's'], 'printf' => ['fmt'], 'format' => ['fmt'], 'char' => ['cp', 'cp', 'cp', 'cp'],
    'unicode' => ['s'], 'zeroblob' => ['big'], 'glob' => ['p', 's'], 'like' => ['p', 's', 'e'], 'sign' => ['n'], 'ceil' => ['n'],
    'ceiling' => ['n'], 'floor' => ['n'], 'trunc' => ['n'], 'sqrt' => ['n'], 'exp' => ['n'], 'ln' => ['n'], 'log' => ['n', 'n'],
    'log10' => ['n'], 'log2' => ['n'], 'pow' => ['n', 'n'], 'power' => ['n', 'n'], 'mod' => ['n', 'n'], 'sin' => ['n'], 'cos' => ['n'],
    'tan' => ['n'], 'asin' => ['n'], 'acos' => ['n'], 'atan' => ['n'], 'atan2' => ['n', 'n'], 'sinh' => ['n'], 'cosh' => ['n'],
    'tanh' => ['n'], 'degrees' => ['n'], 'radians' => ['n'], 'typeof' => ['a'], 'quote' => ['a'],
];

const DATE_FUNCTIONS = ['date', 'time', 'datetime', 'julianday', 'unixepoch', 'strftime', 'current_timestamp', 'current_date', 'current_time'];

function dateArg(int $i): string {
    if ($i > 0 && mt_rand(0, 1)) {
        return lit(pick(['+1 day', '-1 month', '+10 years', 'start of month', 'start of year', 'start of day', 'weekday 3', 'weekday 0', '+36 hours',
            '-1 minute', '+30 seconds', '+0.5 seconds', 'unixepoch', 'julianday', 'auto', 'ceiling', 'floor', 'subsec', '+1 month', '+2 months',
            'bogus', '', '-5 days', '+100000 years', 'start of week', '+12:30', '-01:15:30', '+0001-02-03 04:05:06']));
    }
    return lit(pick(['2024-02-29', '2024-02-29 12:34:56', '2024-02-29 12:34:56.789', '2024-02-29T01:02:03Z', '2024-02-29 01:02:03+05:30',
        '12:30', '12:30:45.5', 'now', 'NOW', '0000-01-01', '9999-12-31 23:59:59', '2023-13-01', '2023-02-30', '1970-01-01', '-4713-11-24 12:00:00',
        2460000.5, 0, 1700000000, 2440587.5, 1e12, -1, 'abc', '2024', '2024-1-1', null, '20240229', 253402300800, 5373484.5, 5373485.5, '+2024-01-01']));
}

function fmtDate(): string {
    $f = '';
    for ($k = mt_rand(1, 5); $k > 0; $k--)
        $f .= pick(['%Y', '%m', '%d', '%H', '%M', '%S', '%f', '%j', '%w', '%W', '%s', '%J', '%%', '%e', '%F', '%T', '%R', '%u', '%a', '%b', '%p', '%y', '%G', '%U', '%V', '%Z', '%q', '%', ' ', '-', ':', 'x', '%k', '%l', '%I', '%c', '%x', '%h', '%A', '%B', '%P', '%D']);
    return $f;
}

function callText(string $fn, int $d = 1): string {
    [$min, $max] = FunctionRegistry::SCALARS[$fn] ?? [0, 3];
    $n = mt_rand($min, min($max, $min + 5));
    if (in_array($fn, ['coalesce', 'concat', 'min', 'max', 'printf', 'format', 'char'], true) && mt_rand(0, 10) === 0) $n = mt_rand(0, 40);
    if (mt_rand(0, 25) === 0) $n = max(0, $n + pick([-1, 1, 2]));
    if (in_array($fn, ['date', 'time', 'datetime', 'julianday', 'unixepoch', 'strftime'], true)) {
        $a = [];
        if ($fn === 'strftime') {
            $a[] = mt_rand(0, 20) === 0 ? 'NULL' : lit(fmtDate());
            $n = max(0, $n - 1);
        }
        for ($i = 0; $i < $n; $i++) $a[] = dateArg($i);
        return $fn . '(' . implode(', ', $a) . ')';
    }
    if (in_array($fn, ['random', 'randomblob'], true)) return randomText($fn);
    $kinds = KINDS[$fn] ?? [];
    $a = [];
    for ($i = 0; $i < $n; $i++) {
        $k = $kinds[$i] ?? ($fn === 'printf' || $fn === 'format' ? 'a' : 'a');
        $a[] = mt_rand(0, 4) === 0 ? gen($d) : typed($k);
    }
    if ($fn === 'min' || $fn === 'max') {
        if (mt_rand(0, 3) === 0) $a = array_map(static fn () => column(), $a);
    }
    return $fn . '(' . implode(', ', $a) . ')';
}

function randomText(string $fn): string {
    if ($fn === 'random') return pick(['typeof(random())', 'random() = random()', 'abs(random() % 10) < 10 OR random() = -9223372036854775808', 'random() IS NULL']);
    return 'length(randomblob(' . typed('bigl') . '))';
}

const FUNCTIONS = [
    'coalesce', 'ifnull', 'nullif', 'typeof', 'length', 'lower', 'upper', 'abs', 'round', 'replace', 'hex', 'trim', 'ltrim', 'rtrim', 'substr',
    'substring', 'min', 'max', 'instr', 'concat', 'printf', 'format', 'iif', 'quote', 'char', 'unicode', 'zeroblob', 'random', 'randomblob',
    'last_insert_rowid', 'changes', 'total_changes', 'sqlite_version', 'likely', 'unlikely', 'likelihood', 'glob', 'like', 'sign', 'ceil',
    'ceiling', 'floor', 'trunc', 'sqrt', 'exp', 'ln', 'log', 'log10', 'log2', 'pow', 'power', 'mod', 'pi', 'sin', 'cos', 'tan', 'asin', 'acos',
    'atan', 'atan2', 'sinh', 'cosh', 'tanh', 'degrees', 'radians'
];

const BINARY_OPS = ['+', '-', '*', '/', '%', '&', '|', '<<', '>>', '||', '=', '==', '!=', '<>', '<', '>', '<=', '>=', 'IS', 'IS NOT', 'AND', 'OR',
    'LIKE', 'NOT LIKE', 'GLOB', 'NOT GLOB'];

const CAST_TYPES = ['INT', 'INTEGER', 'TEXT', 'BLOB', 'REAL', 'NUMERIC', 'VARCHAR(10)', 'DOUBLE', 'DECIMAL(10,2)', 'UNSIGNED BIG INT', 'CHARACTER(20)',
    'FLOAT', 'BOOLEAN', 'DATETIME', 'CLOB', 'NATIVE CHARACTER', 'ıNT', 'tinyint', 'Double Precision', 'bigint', 'int8', 'real', 'text'];

function operand(int $d): string {
    $x = mt_rand(0, 2) === 0 ? leaf() : gen($d);
    if (mt_rand(0, 9) === 0) return '(' . $x . ' COLLATE ' . pick(['NOCASE', 'rtrim', 'BINARY', 'nocase', 'FOO']) . ')';
    return $x;
}

function gen(int $d): string {
    if ($d <= 0 || mt_rand(0, 3) === 0) return leaf();
    switch (mt_rand(0, 17)) {
        case 0: return '(' . pick(['-', '+', '~', 'NOT ']) . gen($d - 1) . ')';
        case 1:
        case 2:
        case 3:
        case 4:
            $op = pick(BINARY_OPS);
            if (in_array($op, ['LIKE', 'NOT LIKE', 'GLOB', 'NOT GLOB'], true) && mt_rand(0, 1)) return '(' . typed('s') . ' ' . $op . ' ' . typed('p') . ')';
            return '(' . operand($d - 1) . ' ' . $op . ' ' . operand($d - 1) . ')';
        case 5: return caseText($d);
        case 6: return 'CAST(' . gen($d - 1) . ' AS ' . pick(CAST_TYPES) . ')';
        case 7:
            return '(' . operand($d - 1) . pick([' BETWEEN ', ' NOT BETWEEN ']) . operand($d - 1) . ' AND ' . operand($d - 1) . ')';
        case 8:
            $items = [];
            for ($k = mt_rand(0, 4); $k > 0; $k--) $items[] = operand($d - 1);
            if (mt_rand(0, 4) === 0) $items = [mt_rand(0, 1) ? lit(anyValue()) : column()];
            return '(' . operand($d - 1) . pick([' IN ', ' NOT IN ']) . '(' . implode(', ', $items) . '))';
        case 9:
            return '(' . typed('s') . pick([' LIKE ', ' NOT LIKE ', ' GLOB ', ' NOT GLOB ']) . typed('p') . ' ESCAPE ' . typed('e') . ')';
        case 10: return '(' . gen($d - 1) . ' COLLATE ' . pick(['NOCASE', 'RTRIM', 'binary', 'Nocase']) . ')';
        case 11:
        case 12:
        case 13:
        case 14:
            return callText(pick(FUNCTIONS), $d - 1);
        case 15:
            return '(' . gen($d - 1) . pick([' IS TRUE', ' IS NOT TRUE', ' IS FALSE', ' IS NOT FALSE', ' IS NULL', ' IS NOT NULL', ' ISNULL', ' NOTNULL']) . ')';
        case 16: return '(' . operand($d - 1) . ' IS ' . pick(['', 'NOT ']) . operand($d - 1) . ')';
        default: return pick(['(' . gen($d - 1) . ')', 'coalesce(' . gen($d - 1) . ', ' . gen($d - 1) . ')']);
    }
}

function caseText(int $d): string {
    $s = 'CASE';
    $base = mt_rand(0, 1) === 0;
    if ($base) $s .= ' ' . operand($d - 1);
    for ($k = mt_rand(1, 3); $k > 0; $k--) $s .= ' WHEN ' . operand($d - 1) . ' THEN ' . gen($d - 1);
    if (mt_rand(0, 1)) $s .= ' ELSE ' . gen($d - 1);
    return $s . ' END';
}

function schema(): array {
    $affs = ['INTEGER', 'TEXT', 'REAL', 'NUMERIC', 'BLOB', null];
    $colls = [null, null, 'NOCASE', 'RTRIM', false];
    $table = pick(['t', 'src', 'main']);
    $ex = mt_rand(0, 3) === 0;
    $aff = [];
    $coll = [];
    $row = [];
    for ($i = 0; $i < 6; $i++) {
        foreach (($ex ? ['c' . $i, 'excluded.c' . $i] : ['c' . $i]) as $name) {
            $a = pick($affs);
            $aff[$name] = $a;
            if (mt_rand(0, 3) > 0) $coll[$name] = pick($colls);
            $v = anyValue();
            if ($a !== null && mt_rand(0, 1)) $v = Values::apply($v, $a);
            if (mt_rand(0, 12) > 0) $row[$name] = $v;
        }
    }
    if (mt_rand(0, 30) === 0) unset($aff['c' . mt_rand(0, 5)]);
    return ['table' => $table, 'excluded' => $ex, 'aff' => $aff, 'coll' => $coll, 'row' => $row];
}

function encodeAst(mixed $a): mixed {
    if (!is_array($a)) return $a;
    if (($a[0] ?? null) === 'resolved') {
        $a[1] = Values::tag($a[1]);
        return $a;
    }
    return array_map('encodeAst', $a);
}

function walkParams(mixed $a, int &$max): void {
    if (!is_array($a)) return;
    if (($a[0] ?? null) === 'param') $max = max($max, $a[1]);
    foreach ($a as $x) walkParams($x, $max);
}

function tagMap(array $m): object {
    return (object) array_map(static fn ($v) => Values::tag($v), $m);
}

$cases = [];
$skipped = ['parse' => 0, 'php' => []];
$ctx = static fn (string $n): int => ['last_insert_rowid' => 42, 'changes' => 3, 'total_changes' => 7][$n];

function record(string $text, array $extra = []): void {
    global $P, $S, $cases, $skipped, $ctx;
    try {
        $ast = (new Parser('SELECT ' . $text))->parse();
    } catch (SqlError) {
        $skipped['parse']++;
        return;
    }
    $e = $ast['cols'][0][0] ?? null;
    if ($e === null || !isset($ast['cols']) || count($ast['cols']) !== 1) {
        $skipped['parse']++;
        return;
    }
    finish($e, $extra);
}

function finish(array $e, array $extra = []): void {
    global $P, $S, $cases, $skipped, $ctx;
    $max = 0;
    walkParams($e, $max);
    $params = [];
    for ($i = 1; $i <= $max; $i++) $params[$i] = $P[$i - 1] ?? null;
    $useCtx = mt_rand(0, 1) === 1;
    Evaluator::$context = $useCtx ? $ctx : null;
    $ev = new Evaluator($params, $S['aff'], $S['table'], $S['excluded'], $S['coll']);
    $mode = $extra['mode'] ?? 'value';
    try {
        switch ($mode) {
            case 'validate':
                $ev->validate($e, $extra['agg'] ?? false);
                $r = ['ok' => true];
                break;
            case 'const':
                $r = ['b' => $ev->constant($e)];
                break;
            default:
                $ev->validate($e);
                $v = $ev->value($e, $S['row']);
                if (is_string($v) ? strlen($v) > 200000 : ($v instanceof Blob && strlen($v->bytes) > 200000)) return;
                $r = Values::tag($v);
        }
    } catch (SqlError $x) {
        $r = ['err' => $x->getMessage()];
    } catch (Throwable $x) {
        $skipped['php'][get_class($x) . ': ' . $x->getMessage()] = ($skipped['php'][get_class($x) . ': ' . $x->getMessage()] ?? 0) + 1;
        return;
    }
    $cases[] = $extra + [
        'mode' => $mode, 'ast' => encodeAst($e), 'p' => tagMap($params), 'aff' => (object) $S['aff'],
        'coll' => (object) $S['coll'], 'table' => $S['table'], 'ex' => $S['excluded'], 'row' => tagMap($S['row']), 'ctx' => $useCtx, 'r' => $r
    ];
}

function fresh(): void {
    global $P, $S;
    $P = [];
    $S = schema();
}

// Query methods on a pair of expressions: column, exprAffinity, collationOf, decidesCollation, isAggregate.
function queryCase(string $x, string $y): void {
    global $P, $S, $cases, $skipped;
    try {
        $ast = (new Parser('SELECT ' . $x . ', ' . $y))->parse();
    } catch (SqlError) {
        $skipped['parse']++;
        return;
    }
    if (count($ast['cols']) !== 2) return;
    [$a, $b] = [$ast['cols'][0][0], $ast['cols'][1][0]];
    $ev = new Evaluator([], $S['aff'], $S['table'], $S['excluded'], $S['coll']);
    $out = [];
    foreach (['column', 'exprAffinity', 'decidesCollation', 'collationOf', 'collationOf2'] as $fn) {
        try {
            $out[$fn] = match ($fn) {
                'collationOf2' => $ev->collationOf($a, $b),
                default => $ev->$fn($a)
            };
        } catch (SqlError $err) {
            $out[$fn] = ['err' => $err->getMessage()];
        }
    }
    $out['isAggregate'] = Evaluator::isAggregate($a);
    $cases[] = ['mode' => 'q', 'ast' => [$a, $b], 'p' => (object) [], 'aff' => (object) $S['aff'], 'coll' => (object) $S['coll'],
        'table' => $S['table'], 'ex' => $S['excluded'], 'row' => (object) [], 'ctx' => false, 'r' => $out];
}

$fixedEdges = [null, 0, 1, -1, 2, -2, 63, 64, 65, INT_MAX, INT_MIN, INT_MIN + 1, INT_MAX - 1, 0.0, -0.0, 0.5, -0.5, 1.5, 1e308, -1e308, INF, -INF, 1e19,
    -1e19, 9.2233720368547758e18, 4611686018427387904, 3037000500, -3037000500, 4294967296, '', 'abc', '12', '-7', ' 3 ', '1e2', '0x10', '9223372036854775808',
    '1e999', new Blob(''), new Blob('12'), new Blob("a\0b"), 'é', 'Hello', 'HELLO', 'hello  ', 'a%', 'a_c', '1.5', '2.5e0', '-0'];

// 1. Every binary operator against edge operands.
for ($i = 0; $i < 40 * count(BINARY_OPS); $i++) {
    fresh();
    $op = BINARY_OPS[$i % count(BINARY_OPS)];
    $a = mt_rand(0, 5) === 0 ? column() : lit(pick($fixedEdges));
    $b = mt_rand(0, 5) === 0 ? column() : lit(pick($fixedEdges));
    record('(' . $a . ' ' . $op . ' ' . $b . ')');
}
// 2. Unary operators, IS TRUE forms, bitwise and shifts with edge counts.
for ($i = 0; $i < 400; $i++) {
    fresh();
    $a = lit(pick($fixedEdges));
    switch ($i % 4) {
        case 0: record('(' . pick(['-', '+', '~', 'NOT ']) . $a . ')'); break;
        case 1: record('(' . $a . pick([' IS TRUE', ' IS NOT TRUE', ' IS FALSE', ' IS NOT FALSE', ' IS NULL', ' NOTNULL']) . ')'); break;
        case 2: record('(' . $a . pick([' << ', ' >> ', ' & ', ' | ', ' % ', ' / ']) . lit(pick([0, 1, 63, 64, 65, -1, -63, -64, -65, INT_MIN, INT_MAX, 1000, -1000, 0.5, '3', '-1'])) . ')'); break;
        default: record('(' . $a . pick([' + ', ' - ', ' * ']) . lit(pick($fixedEdges)) . ')');
    }
}
// 3. Each scalar function.
foreach (FunctionRegistry::SCALARS as $fn => [$min, $max]) {
    $isDate = in_array($fn, DATE_FUNCTIONS, true);
    if ($isDate && !$dates) continue;
    $per = in_array($fn, ['round', 'substr', 'substring', 'printf', 'format', 'trim', 'like', 'glob', 'instr', 'replace', 'char', 'quote', 'hex', 'length'], true) ? 120 : 45;
    for ($i = 0; $i < $per; $i++) {
        fresh();
        record(callText($fn, mt_rand(0, 2) === 0 ? 1 : 0));
    }
}
foreach (['count', 'sum', 'total', 'avg', 'group_concat', 'foo', 'bar'] as $fn) {
    for ($i = 0; $i < 6; $i++) {
        fresh();
        record($fn . '(' . implode(', ', array_map(static fn () => leaf(), range(1, mt_rand(0, 3)))) . ')');
    }
}
// 4. Limits and work budgets.
foreach (['length(zeroblob(16777216))', 'length(zeroblob(16777217))', 'hex(zeroblob(8388609))', 'length(hex(zeroblob(8388608)))',
    "length(replace(zeroblob(5000000), x'00', zeroblob(4)))", "length(replace(zeroblob(5000000), x'00', zeroblob(1)))", "length(replace('abc', 'b', zeroblob(16777216)))",
    "length(zeroblob(8388608) || zeroblob(8388608))", "length(zeroblob(8388608) || zeroblob(8388609))", "length(printf('%.*c', 16777216, 'x'))",
    "length(char(1,2,3))", "length(concat(zeroblob(9000000), zeroblob(9000000)))", "length(randomblob(16777216))", "length(randomblob(16777217))",
    "typeof(randomblob(0))", "length(randomblob(-5))", "length(zeroblob(-5))", "length(zeroblob(9223372036854775807))",
    "length(CAST(zeroblob(1048576) AS TEXT))", "length(CAST(zeroblob(1048577) AS TEXT))", "(zeroblob(1048577) LIKE 'a')", "(CAST(zeroblob(1048576) AS TEXT) LIKE '%')",
    "(replace(zeroblob(1048577), x'00', 'a') GLOB 'a')", "(printf('%.*c', 1048577, 'a') LIKE 'a%')", "(printf('%.*c', 1048577, 'a') GLOB 'a*')",
    "(printf('%.*c', 1048576, 'a') GLOB '*a')", "length(printf('%.*c', 1048577, 'é'))", "substr(printf('%.*c', 1048577, 'é'), 1, 2)",
    "(printf('%.*c', 60000, 'a') LIKE 'a')", "('a' LIKE printf('%.*c', 50001, 'a'))", "('a' GLOB printf('%.*c', 50001, 'a'))", "('a' LIKE printf('%.*c', 50000, '%'))",
    "(printf('%.*c', 3000, 'a') LIKE printf('%s%s', printf('%.*c', 400, '%a'), 'b'))", "(printf('%.*c', 3000, 'a') GLOB printf('%s%s', printf('%.*c', 400, '*a'), 'b'))",
    "length(trim(printf('%.*c', 1048577, ' ')))", "length(trim(' a ', printf('%.*c', 1048577, ' ')))"] as $text) {
    fresh();
    record($text);
}
// 5. Constructs on random trees.
for ($i = 0; $i < $count; $i++) {
    fresh();
    record(gen(mt_rand(1, 4)));
}
// 6. validate(), constant(), aggregates.
$aggTexts = ['count(*)', 'count()', 'count(a)', 'count(DISTINCT a)', 'count(DISTINCT a, b)', 'sum(a)', 'sum(DISTINCT a)', 'sum(a, b)', 'total(c0)', 'avg(c0 + c1)',
    'group_concat(c0)', 'group_concat(c0, \',\')', 'group_concat(c0, \',\', c1)', 'group_concat(DISTINCT c0)', 'group_concat(DISTINCT c0, c1)', 'min(c0)',
    'max(c0)', 'min(c0, c1)', 'max(c0, c1, c2)', 'min(*)', 'sum(*)', 'count(c0) + 1', 'sum(count(c0))', 'sum(c0 + sum(c1))', 'abs(sum(c0))',
    'abs(c0)', 'abs(DISTINCT c0)', 'abs()', 'length(c0, c1)', 'foo(c0)', 'coalesce(c0)', 'coalesce(1, c0)', 'nullif(c0, c1)', 'iif(c0, c1)', 'count(DISTINCT *)',
    'max(DISTINCT c0, c1)', 'count(1)', 'sum(CASE WHEN c0 THEN c1 END)', 'sum(nope)', 'sum(u.c0)', '(c0 + 1) IN (c1, sum(c2))', 'CASE WHEN count(*) THEN 1 END',
    'CAST(sum(c0) AS INT)', 'c0 BETWEEN sum(c1) AND 2', 'c0 LIKE c1 ESCAPE sum(c2)', 'sum(c0) COLLATE NOCASE', '-sum(c0)', 'c0', 't.c0', 'excluded.c0',
    'x.c0', '1', '?', 'random()', 'randomblob(2, 3)', 'printf()', 'char()', 'pi(1)', 'pi()', 'substr(c0)', 'substr(c0, 1, 2, 3)', 'current_date', 'current_date()',
    'strftime()', 'date()', 'likelihood(c0)', 'like(c0, c1, c2, c3)'];
foreach ($aggTexts as $t) {
    for ($k = 0; $k < 5; $k++) {
        fresh();
        $agg = $k % 2 === 0;
        record($t, ['mode' => 'validate', 'agg' => $agg]);
        record($t, ['mode' => 'const']);
    }
}
for ($i = 0; $i < 600; $i++) {
    fresh();
    $t = gen(mt_rand(1, 3));
    record($t, ['mode' => $i % 3 === 0 ? 'const' : 'validate', 'agg' => $i % 2 === 0]);
}
// 7. Query methods: column, exprAffinity, collationOf, decidesCollation, isAggregate.
$qs = static fn (): string => pick([
    column(), column(), column(), '(' . column() . ' COLLATE NOCASE)', '(' . column() . ' COLLATE rtrim)', '(' . column() . ' COLLATE binary)',
    'CAST(' . column() . ' AS ' . pick(CAST_TYPES) . ')', '+' . column(), '(+(' . column() . ' COLLATE NOCASE))', '(-' . column() . ')',
    'CAST((' . column() . ' COLLATE NOCASE) AS TEXT)', '(' . column() . ' || ' . column() . ')', '(' . column() . ' + 1)', 'abs(' . column() . ')',
    'coalesce(' . column() . ', ' . column() . ')', 'CASE ' . column() . ' WHEN 1 THEN ' . column() . ' END',
    '(' . column() . ' BETWEEN ' . column() . ' AND ' . column() . ')', '(' . column() . ' IN (' . column() . ', ' . column() . '))',
    '(' . column() . ' IN ((' . column() . ' COLLATE NOCASE)))', "('x' COLLATE NOCASE)", "'x'", '1', 'NULL', '?', 'max(' . column() . ')', 'count(*)',
    'min(' . column() . ', ' . column() . ')', 'max(' . column() . ', ' . column() . ')', '((' . column() . ' COLLATE NOCASE) BETWEEN 1 AND 2)',
    '(1 BETWEEN (' . column() . ' COLLATE NOCASE) AND 2)', '((' . column() . ' COLLATE RTRIM) IN (1, 2))', '(1 IN ((' . column() . ' COLLATE RTRIM), 2))',
    'CASE WHEN 1 THEN (' . column() . ' COLLATE NOCASE) END', 'CASE (' . column() . ' COLLATE NOCASE) WHEN 1 THEN 2 END',
]);
for ($i = 0; $i < 700; $i++) {
    fresh();
    queryCase($qs(), $qs());
}
// 8. Nodes the planner builds: resolved values and IN over subquery results.
for ($i = 0; $i < 500; $i++) {
    fresh();
    Evaluator::$context = null;
    $affs = [null, 'INTEGER', 'TEXT', 'REAL', 'NUMERIC', 'BLOB'];
    $mk = static fn (): array => ['resolved', anyValue(), pick($affs)] + (mt_rand(0, 2) === 0 ? [3 => [true, pick([null, 'NOCASE', 'RTRIM'])]] : []);
    $mkLeft = static function () {
        $x = parseOne(mt_rand(0, 1) ? column() : (mt_rand(0, 1) ? lit(anyValue()) : '(' . column() . ' COLLATE ' . pick(['NOCASE', 'RTRIM']) . ')'));
        return $x;
    };
    $x = $mkLeft();
    if ($x === null) continue;
    $kind = $i % 4;
    if ($kind === 0) {
        $items = [];
        for ($k = mt_rand(0, 24); $k > 0; $k--) $items[] = ['resolved', pick([anyValue(), intValue(), pick([1, 1.0, 'a', 'A', 'a ', 2.5, null])]), pick($affs)];
        if (mt_rand(0, 2) > 0 && $items) $items = array_map(static fn ($it) => [$it[0], $it[1], $items[0][2]], $items);
        $e = ['inselect', $x, $items, mt_rand(0, 1) === 1, pick([null, 'NOCASE', 'RTRIM']), mt_rand(0, 1) ? 'q' . mt_rand(1, 3) : null];
        if ($e[5] === null) unset($e[5]);
    } elseif ($kind === 1) {
        $e = ['binary', pick(['=', '<', 'IS', '>=', '<>', '||', '+']), $mk(), mt_rand(0, 1) ? $mk() : $x];
    } elseif ($kind === 2) {
        $e = ['in', $x, [$mk(), $mk()], mt_rand(0, 1) === 1];
    } else {
        $e = ['between', mt_rand(0, 1) ? $mk() : $x, $mk(), $mk(), mt_rand(0, 1) === 1];
    }
    finish($e);
}

function parseOne(string $text): ?array {
    try {
        return (new Parser('SELECT ' . $text))->parse()['cols'][0][0];
    } catch (SqlError) {
        return null;
    }
}

fwrite(STDERR, 'skipped: ' . json_encode($skipped, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
echo json_encode(['cases' => $cases, 'now' => NOW_MS], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
