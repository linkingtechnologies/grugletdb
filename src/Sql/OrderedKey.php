<?php
// SPDX-License-Identifier: LGPL-3.0-only

declare(strict_types=1);

namespace GrugletDB\Sql;

require_once __DIR__ . '/Values.php';

/** Persisted O1 codec for the explicit opt-in manifest-4 profile. See docs/STORAGE_FORMAT.md. */
final class OrderedKey {
    public static function value(mixed $value, ?string $collation = null): string {
        $value = Values::fold(Values::normalize($value), Values::collation($collation));
        return match (Values::type($value)) {
            'null' => "\x10",
            'integer', 'real' => "\x20" . self::number($value),
            'text' => "\x30" . self::bytes($value),
            'blob' => "\x40" . self::bytes($value->bytes),
        };
    }

    /** Concatenation is prefix-free per component; no tuple length is prepended. */
    public static function tuple(array $values, array $collations = []): string {
        if (!array_is_list($values) || !array_is_list($collations)
            || ($collations !== [] && count($values) !== count($collations)))
            throw new \InvalidArgumentException('O1 tuple/collation arity');
        $out = '';
        foreach ($values as $i => $value) $out .= self::value($value, $collations[$i] ?? null);
        return $out;
    }

    public static function rowid(int $id): string {
        return pack('J', $id ^ PHP_INT_MIN);
    }

    private static function bytes(string $value): string {
        return str_replace("\0", "\0\xff", $value) . "\0\0";
    }

    private static function bits(string $bytes): string {
        $out = '';
        for ($i = 0; $i < strlen($bytes); $i++) $out .= sprintf('%08b', ord($bytes[$i]));
        return $out;
    }

    private static function number(int|float $v): string {
        if ($v == 0) return "\x30";
        $negative = $v < 0;
        if (is_float($v) && is_infinite($v)) return $negative ? "\x10" : "\x50";
        if (is_int($v)) {
            $raw = pack('J', $v);
            // Unsigned magnitude, including INT64_MIN, without abs() or a float cast.
            if ($negative) {
                $raw = ~$raw;
                for ($i = 7; $i >= 0; $i--) {
                    $n = ord($raw[$i]) + 1;
                    $raw[$i] = chr($n & 255);
                    if ($n < 256) break;
                }
            }
            $bits = ltrim(self::bits($raw), '0');
            $exponent = strlen($bits) - 1;
        } else {
            $raw = self::bits(pack('E', $v));
            $biased = bindec(substr($raw, 1, 11));
            $fraction = substr($raw, 12);
            if ($biased === 0) {
                $bits = ltrim($fraction, '0');
                $exponent = strlen($bits) - 1075;
            } else {
                $bits = '1' . $fraction;
                $exponent = $biased - 1023;
            }
        }
        // Magnitude = significand * 2^(exponent-63); leading bit is always one.
        $bits = str_pad($bits, 64, '0');
        $magnitude = pack('n', $exponent + 1074);
        for ($i = 0; $i < 64; $i += 8) $magnitude .= chr(bindec(substr($bits, $i, 8)));
        return $negative ? "\x20" . (~$magnitude) : "\x40" . $magnitude;
    }
}
