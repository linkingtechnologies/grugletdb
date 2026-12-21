<?php

declare(strict_types=1);

namespace GrugletDB\Sql;

// SQL values: type affinity, coercion, comparison, collations and the stored encoding of a row.
require_once __DIR__ . '/PosqlFunctions.php';
require_once __DIR__ . '/SqlPrintf.php';

final class Blob {
    public function __construct(public readonly string $bytes) {}
}

final class Values {
    // Adaptation of SQLite 3.40.1 src/build.c sqlite3AffinityType and its
    // documented ordering of affinity rules (public-domain SQLite core).
    public static function affinity(string $type): string {
        $type = strtoupper($type);
        if (str_contains($type, 'INT')) return 'INTEGER';
        if (str_contains($type, 'CHAR') || str_contains($type, 'CLOB') || str_contains($type, 'TEXT')) return 'TEXT';
        if ($type === '' || str_contains($type, 'BLOB')) return 'BLOB';
        if (str_contains($type, 'REAL') || str_contains($type, 'FLOA') || str_contains($type, 'DOUB')) return 'REAL';
        return 'NUMERIC';
    }

    public static function type(mixed $v): string {
        return match (true) {
            $v === null => 'null',
            is_int($v) => 'integer',
            is_float($v) => 'real',
            is_string($v) => 'text',
            $v instanceof Blob => 'blob',
            default => throw new SqlError('Unsupported value type')
        };
    }

    public static function normalize(mixed $v): mixed {
        if (is_bool($v)) return (int) $v;
        if (is_float($v) && is_nan($v)) return null;
        self::type($v);
        return $v;
    }

    public static function text(mixed $v): ?string {
        if ($v === null) return null;
        if ($v instanceof Blob) return $v->bytes;
        if (is_float($v)) {
            if (is_infinite($v)) return $v > 0 ? 'Inf' : '-Inf';
            if ($v == 0.0) return '0.0'; // SQLite prints negative zero without its sign
            // SQLite formats with its own "%!.15g": it rounds a half up where C rounds to even, and far from 1 the
            // powers of ten it scales by are inexact. In those cases ask SqlPrintf; elsewhere C gives the same text.
            if (abs($v) < 1e-8 || abs($v) >= 1e27 || preg_match('/\A-?\d\.\d{14}(?:499|500)/', sprintf('%.17e', $v)))
                return SqlPrintf::format('%!.15g', [$v]);
            $s = sprintf('%.15g', $v);
            $s = str_replace(',', '.', $s);
            $parts = explode('e', strtolower($s));
            if (!str_contains($parts[0], '.')) $parts[0] .= '.0';
            if (isset($parts[1])) {
                $exp = (int) $parts[1];
                return $parts[0] . 'e' . ($exp < 0 ? '-' : '+') . str_pad((string) abs($exp), 2, '0', STR_PAD_LEFT);
            }
            return $parts[0];
        }
        return (string) $v;
    }

    private static function integral(float $v): bool {
        return is_finite($v) && $v >= -9223372036854775808.0 && $v < 9223372036854775808.0 && floor($v) === $v;
    }

    public static function number(mixed $v, bool $prefix = false): int | float | null {
        if ($v === null) return null;
        if (is_int($v) || is_float($v)) return $v;
        if ($v instanceof Blob) $v = $v->bytes;
        if (!is_string($v)) throw new SqlError('Expected numeric value');
        $pattern = $prefix
            ? '/\A[ \t\r\n\x0B\f]*([+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?)/'
            : '/\A[ \t\r\n\x0B\f]*([+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?)[ \t\r\n\x0B\f]*\z/D';
        if (!preg_match($pattern, $v, $m)) return $prefix ? 0 : null;
        $n = $m[1] + 0;
        return $n;
    }

    public static function apply(mixed $v, string $aff): mixed {
        if ($v === null || $v instanceof Blob || $aff === 'BLOB') return $v;
        if ($aff === 'TEXT') return self::text($v);
        if (is_string($v)) {
            $n = self::number($v);
            if ($n === null) return $v;
            $v = $n;
        }
        if ($aff === 'REAL') return (float) $v;
        if (is_float($v) && self::integral($v)) return (int) $v;
        return $v;
    }

    public static function cast(mixed $v, string $type): mixed {
        if ($v === null) return null;
        $aff = self::affinity($type);
        if ($aff === 'TEXT') return self::text($v);
        if ($aff === 'BLOB') return $v instanceof Blob ? $v : new Blob(self::text($v));
        if ($aff === 'INTEGER') {
            if (is_int($v)) return $v;
            if (is_string($v) || $v instanceof Blob) {
                $s = self::text($v);
                if (!preg_match('/\A[ \t\r\n\x0B\f]*([+-]?[0-9]+)/', $s, $m)) return 0;
                $v = $m[1] + 0;
            }
            if (is_int($v)) return $v;
            if ($v >= 9223372036854775808.0) return PHP_INT_MAX;
            if ($v <= -9223372036854775808.0) return PHP_INT_MIN;
            return (int) $v;
        }
        if ($aff === 'REAL') return (float) self::number($v, true);
        // SQLite NUMERIC CAST on existing real values is a no-op.
        if (is_int($v) || is_float($v)) return $v;
        $n = self::number($v, true);
        return is_float($n) && self::integral($n) && abs($n) < 2251799813685248.0 ? (int) $n : $n;
    }

    public static function integerKey(mixed $v): int {
        $v = self::apply($v, 'INTEGER');
        if (!is_int($v)) throw new SqlError('Datatype mismatch: rowid must be integer');
        return $v;
    }

    public static function truth(mixed $v): ?int {
        if ($v === null) return null;
        return self::number($v, true) != 0 ? 1 : 0;
    }

    private static function rank(mixed $v): int {
        return match (self::type($v)) {
            'null' => 0,
            'integer',
            'real' => 1,
            'text' => 2,
            'blob' => 3
        };
    }

    public static function compare(mixed $a, mixed $b): int {
        $x = self::rank($a);
        $y = self::rank($b);
        if ($x !== $y) return $x <=> $y;
        if ($x === 0) return 0;
        if ($x === 1) {
            // Avoid losing the integer's low bits in mixed int/real comparisons.
            if (is_int($a) && is_float($b)) {
                if ($b >= 9223372036854775808.0) return -1;
                if ($b < -9223372036854775808.0) return 1;
                $c = $a <=> (int) $b;
                return $c !== 0 ? $c : ((float) (int) $b <=> $b);
            }
            if (is_float($a) && is_int($b)) return -self::compare($b, $a);
            return $a <=> $b;
        }
        return strcmp($a instanceof Blob ? $a->bytes : $a, $b instanceof Blob ? $b->bytes : $b) <=> 0;
    }

    // Collating sequences. SQLite has BINARY, NOCASE (ASCII case folding) and RTRIM built in.
    public static function collation(?string $name): ?string {
        if ($name === null) return null;
        $name = strtoupper($name);
        if (!in_array($name, ['BINARY', 'NOCASE', 'RTRIM'], true)) throw new SqlError('No such collation sequence: ' . $name);
        return $name === 'BINARY' ? null : $name;
    }

    // The value as it sorts and compares under a collation; only text is affected.
    public static function fold(mixed $v, ?string $collation): mixed {
        if ($collation === null || !is_string($v)) return $v;
        return match ($collation) {
            'NOCASE' => strtolower($v),
            'RTRIM' => rtrim($v, ' '),
            default => throw new SqlError('No such collation sequence: ' . $collation)
        };
    }

    public static function compareWith(mixed $a, mixed $b, ?string $collation): int {
        return $collation === null ? self::compare($a, $b) : self::compare(self::fold($a, $collation), self::fold($b, $collation));
    }

    public static function compareAffinity(mixed $a, mixed $b, ?string $aa, ?string $ba): array {
        $numeric = ['INTEGER', 'REAL', 'NUMERIC'];
        if (in_array($aa, $numeric, true) && !in_array($ba, $numeric, true)) $b = self::apply($b, 'NUMERIC');
        elseif (in_array($ba, $numeric, true) && !in_array($aa, $numeric, true)) $a = self::apply($a, 'NUMERIC');
        elseif ($aa === 'TEXT' && $ba === null) $b = self::apply($b, 'TEXT');
        elseif ($ba === 'TEXT' && $aa === null) $a = self::apply($a, 'TEXT');
        return [$a, $b];
    }

    public static function literal(string $kind, string $v): mixed {
        return match ($kind) {
            'text' => $v,
            'blob' => new Blob(hex2bin($v)),
            'real' => (float) $v,
            'int' => str_starts_with(strtolower($v), '0x') ? self::hexInt(substr($v, 2)) : ($v + 0),
            default => throw new SqlError('Unknown literal')
        };
    }

    private static function hexInt(string $s): int {
        $v = 0;
        foreach (str_split($s) as $c) $v = ($v << 4) | hexdec($c);
        return $v;
    }

    public static function tag(mixed $v): array {
        return match (self::type($v)) {
            'null' => ['n'],
            'integer' => ['i', (string) $v],
            'real' => ['r', bin2hex(pack('E', $v))],
            'text' => ['t', base64_encode($v)],
            'blob' => ['b', base64_encode($v->bytes)]
        };
    }

    public static function untag(array $v): mixed {
        if ($v === ['n']) return null;
        if (!array_is_list($v) || count($v) !== 2 || !is_string($v[0]) || !is_string($v[1]))
            throw new SqlError('Invalid stored value tag');
        [$tag, $raw] = $v;
        if ($tag === 'i') {
            $n = (int) $raw;
            if ((string) $n !== $raw) throw new SqlError('Invalid stored integer');
            return $n;
        }
        if ($tag === 'r') {
            if (strlen($raw) !== 16 || strspn($raw, '0123456789abcdef') !== 16)
                throw new SqlError('Invalid stored real');
            return unpack('E', hex2bin($raw))[1];
        }
        if ($tag === 't' || $tag === 'b') {
            $bytes = base64_decode($raw, true);
            if ($bytes === false || base64_encode($bytes) !== $raw) throw new SqlError('Invalid stored byte string');
            return $tag === 'b' ? new Blob($bytes) : $bytes;
        }
        throw new SqlError('Unknown stored value type');
    }

    // Original GrugletDB typed row format: magic/version, field count and
    // length-delimited native SQLite-style storage classes, no JSON/base64.
    public static function encodeRow(array $row): string {
        if (count($row) > 2000) throw new SqlError('Row field limit exceeded');
        $bytes = 'GRS1' . pack('n', count($row));
        foreach ($row as $v) {
            $v = self::normalize($v);
            $type = self::type($v);
            $size = match ($type) {
                'null' => 1,
                'integer',
                'real' => 9,
                'text' => 5 + strlen($v),
                'blob' => 5 + strlen($v->bytes)
            };
            if ($size > 16777216 - strlen($bytes)) throw new SqlError('SQL row byte limit');
            $bytes .= match ($type) {
                'null' => "\0",
                'integer' => "\1" . pack('J', $v),
                'real' => "\2" . pack('E', $v),
                'text' => "\3" . pack('N', strlen($v)) . $v,
                'blob' => "\4" . pack('N', strlen($v->bytes)) . $v->bytes
            };
        }
        return $bytes;
    }

    public static function decodeRow(string $row): array {
        $len = strlen($row);
        if ($len < 6 || substr($row, 0, 4) !== 'GRS1') throw new SqlError('Unsupported SQL row format');
        $count = unpack('n', substr($row, 4, 2))[1];
        if ($count > 2000) throw new SqlError('Invalid SQL row field count');
        $p = 6;
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            if ($p >= $len) throw new SqlError('Truncated SQL row');
            $t = ord($row[$p++]);
            if ($t === 0) {
                $out[] = null;
            } elseif ($t === 1 || $t === 2) {
                if ($len - $p < 8) throw new SqlError('Truncated SQL row');
                $out[] = unpack($t === 1 ? 'J' : 'E', $row, $p)[1];
                $p += 8;
            } elseif ($t === 3 || $t === 4) {
                if ($len - $p < 4) throw new SqlError('Truncated SQL row');
                $n = unpack('N', $row, $p)[1];
                $p += 4;
                if ($n > $len - $p) throw new SqlError('Truncated SQL row');
                $v = substr($row, $p, $n);
                $p += $n;
                $out[] = $t === 3 ? $v : new Blob($v);
            } else {
                throw new SqlError('Unknown SQL row tag');
            }
        }
        if ($p !== $len) throw new SqlError('Trailing bytes in SQL row');
        return $out;
    }
}

// Legacy PHP type names; native declarations above are authoritative.
