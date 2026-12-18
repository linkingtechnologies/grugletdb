<?php

declare(strict_types=1);

// SPDX-License-Identifier: LGPL-3.0-only

namespace GrugletDB\Sql;

// Non-negative numbers with a 64-bit mantissa, rounded half to even: the "long double" in which SQLite's printf.c
// computes decimal digits on x86-64. PHP has only the 53 bits of a double, which give other digits past the
// sixteenth. Only the operations that code needs are here. A value is [high 32 bits, low 32 bits, exponent] and is
// (high * 2^32 + low) * 2^(exponent - 63), with the top bit of "high" set; zero is [0, 0, 0].
final class Extended {
    public const ZERO = [0, 0, 0];

    public static function from(float $v): array {
        if (!($v > 0.0)) return self::ZERO;
        $bits = unpack('q', pack('d', $v))[1];
        $exp = ($bits >> 52) & 0x7ff;
        $m = $bits & 0xfffffffffffff;
        if ($exp === 0) $exp = 1;
        else $m |= 1 << 52;
        return self::round([$m & 0xffff, ($m >> 16) & 0xffff, ($m >> 32) & 0xffff, ($m >> 48) & 0xffff], $exp - 1075);
    }

    public static function toDouble(array $a): float {
        [$hi, $lo, $exp] = $a;
        if ($hi === 0) return 0.0;
        $m = ($hi << 21) | ($lo >> 11);
        $rest = $lo & 0x7ff;
        if ($rest > 0x400 || ($rest === 0x400 && ($m & 1))) $m++;
        return (float) $m * 2.0 ** ($exp - 52);
    }

    public static function compare(array $a, array $b): int {
        if ($a[0] === 0 || $b[0] === 0) return $a[0] <=> $b[0];
        return [$a[2], $a[0], $a[1]] <=> [$b[2], $b[0], $b[1]];
    }

    private static function limbs(array $a): array {
        return [$a[1] & 0xffff, $a[1] >> 16, $a[0] & 0xffff, $a[0] >> 16];
    }

    // 32 bits starting at bit $from (which may be negative) of a little-endian array of 16-bit limbs.
    private static function field(array $limbs, int $from): int {
        $i = $from >> 4;
        $v = ($limbs[$i] ?? 0) | (($limbs[$i + 1] ?? 0) << 16) | (($limbs[$i + 2] ?? 0) << 32);
        return ($v >> ($from & 15)) & 0xffffffff;
    }

    // The integer in the limbs times 2^$exp, with $sticky standing for bits below it.
    private static function round(array $limbs, int $exp, bool $sticky = false): array {
        for ($i = count($limbs) - 1; $i >= 0 && !$limbs[$i]; $i--);
        if ($i < 0) return self::ZERO;
        $top = $i * 16 - 1;
        for ($v = $limbs[$i]; $v; $v >>= 1) $top++;
        $hi = self::field($limbs, $top - 31);
        $lo = self::field($limbs, $top - 63);
        $half = $top - 64;
        if ($half >= 0 && ($limbs[$half >> 4] >> ($half & 15)) & 1) {
            if (!$sticky) {
                $sticky = (bool) ($limbs[$half >> 4] & ((1 << ($half & 15)) - 1));
                for ($i = ($half >> 4) - 1; !$sticky && $i >= 0; $i--) $sticky = (bool) $limbs[$i];
            }
            if ($sticky || ($lo & 1)) {
                if (++$lo > 0xffffffff) {
                    $lo = 0;
                    if (++$hi > 0xffffffff) {
                        $hi = 0x80000000;
                        $top++;
                    }
                }
            }
        }
        return [$hi, $lo, $exp + $top];
    }

    public static function mul(array $a, array $b): array {
        if ($a[0] === 0 || $b[0] === 0) return self::ZERO;
        $x = self::limbs($a);
        $y = self::limbs($b);
        $p = [0, 0, 0, 0, 0, 0, 0, 0];
        for ($i = 0; $i < 4; $i++) {
            for ($j = 0; $j < 4; $j++) $p[$i + $j] += $x[$i] * $y[$j];
        }
        for ($i = 0, $carry = 0; $i < 8; $i++) {
            $v = $p[$i] + $carry;
            $p[$i] = $v & 0xffff;
            $carry = $v >> 16;
        }
        return self::round($p, $a[2] + $b[2] - 126);
    }

    public static function add(array $a, array $b): array {
        if ($a[0] === 0) return $b;
        if ($b[0] === 0) return $a;
        if ($a[2] < $b[2]) [$a, $b] = [$b, $a];
        $d = $a[2] - $b[2];
        if ($d >= 65) return $a;
        $sum = array_fill(0, 10, 0);
        foreach (self::limbs($a) as $i => $v) {
            $v <<= $d & 15;
            $sum[$i + ($d >> 4)] += $v & 0xffff;
            $sum[$i + ($d >> 4) + 1] += $v >> 16;
        }
        foreach (self::limbs($b) as $i => $v) $sum[$i] += $v;
        for ($i = 0, $carry = 0; $i < 10; $i++) {
            $v = $sum[$i] + $carry;
            $sum[$i] = $v & 0xffff;
            $carry = $v >> 16;
        }
        return self::round($sum, $b[2] - 63);
    }

    public static function div(array $a, array $b): array {
        if ($a[0] === 0 || $b[0] === 0) return self::ZERO;
        // Long division: floor(mantissa(a) * 2^65 / mantissa(b)), the remainder as the sticky bit.
        $r = [...self::limbs($a), 0];
        $d = [...self::limbs($b), 0];
        $q = [0, 0, 0, 0, 0];
        for ($bit = 65; $bit >= 0; $bit--) {
            for ($i = 4; $i > 0 && $r[$i] === $d[$i]; $i--);
            if ($r[$i] >= $d[$i]) {
                for ($i = 0, $borrow = 0; $i < 5; $i++) {
                    $v = $r[$i] - $d[$i] - $borrow;
                    $borrow = $v < 0 ? 1 : 0;
                    $r[$i] = $v & 0xffff;
                }
                $q[$bit >> 4] |= 1 << ($bit & 15);
            }
            if ($bit) {
                for ($i = 4; $i > 0; $i--) $r[$i] = (($r[$i] << 1) | ($r[$i - 1] >> 15)) & 0xffff;
                $r[0] = ($r[0] << 1) & 0xffff;
            }
        }
        return self::round($q, $a[2] - $b[2] - 65, (bool) array_filter($r));
    }

    // Splits off the integer part of a value below 2^31 and leaves ten times the rest.
    public static function digit(array &$a): int {
        [$hi, $lo, $exp] = $a;
        $d = 0;
        if ($hi !== 0 && $exp >= 0) {
            $d = $hi >> (31 - $exp);
            $hi &= (1 << (31 - $exp)) - 1;
            if ($hi === 0 && $lo === 0) $a = self::ZERO;
            else {
                $a = self::round([$lo & 0xffff, $lo >> 16, $hi & 0xffff, $hi >> 16], $exp - 63);
            }
        }
        if ($a[0] !== 0) $a = self::mul($a, [0xa0000000, 0, 3]);
        return $d;
    }
}
