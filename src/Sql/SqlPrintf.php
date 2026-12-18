<?php

declare(strict_types=1);

// SPDX-License-Identifier: LGPL-3.0-only

namespace GrugletDB\Sql;

require_once __DIR__ . '/Extended.php';

// printf() / format(), quote() and the formatting round() uses, as in SQLite 3.40.1.
//
// Translated to PHP from src/printf.c (sqlite3_str_vappendf with the arguments of an SQL function) and from
// sqlite3QuoteValue in src/func.c, both public domain and preserved under reference/sqlite/src/. Every conversion and
// flag follows the original, including "!" (more digits; width and precision in characters), precision and width in
// bytes without it, and output that ends at an unknown conversion. Digits are computed in Extended, the long double
// of x86-64; SQLite built for another processor may print other digits past the sixteenth.
final class SqlPrintf {
    private const LIMIT = 16777216;
    private const SQLITE_LENGTH = 1000000000; // SQLITE_MAX_LENGTH: past it the SQL function answers NULL
    private const ROUND = [5.0e-01, 5.0e-02, 5.0e-03, 5.0e-04, 5.0e-05, 5.0e-06, 5.0e-07, 5.0e-08, 5.0e-09, 5.0e-10];

    // Null when nothing at all was written, as the SQL function answers.
    public static function format(string $format, array $args): ?string {
        $format = self::cString($format);
        $out = null;
        $used = 0;
        $n = strlen($format);
        for ($i = 0; $i < $n; $i++) {
            if ($format[$i] !== '%') {
                $run = strcspn($format, '%', $i);
                $out .= substr($format, $i, $run);
                $i += $run;
                if ($i >= $n) break;
            }
            if (++$i >= $n) {
                $out .= '%';
                break;
            }
            $left = $alt = $alt2 = $zero = $comma = false;
            $prefix = '';
            $width = 0;
            $precision = -1;
            // Flags, width and precision: everything before the conversion letter.
            for (; $i < $n; $i++) {
                $c = $format[$i];
                if ($c === '-') $left = true;
                elseif ($c === '+') $prefix = '+';
                elseif ($c === ' ') $prefix = ' ';
                elseif ($c === '#') $alt = true;
                elseif ($c === '!') $alt2 = true;
                elseif ($c === '0') $zero = true;
                elseif ($c === ',') $comma = true;
                elseif ($c === 'l') {
                    $i++;
                    if (($format[$i] ?? '') === 'l') $i++;
                    break;
                } elseif ($c >= '1' && $c <= '9') {
                    $digits = strspn($format, '0123456789', $i);
                    $width = self::bounded(substr($format, $i, $digits));
                    $i += $digits;
                    $next = $format[$i] ?? '';
                    if ($next !== '.' && $next !== 'l') break;
                    $i--;
                } elseif ($c === '*') {
                    $width = self::int32(self::intArg($args, $used));
                    if ($width < 0) {
                        $left = true;
                        $width = $width >= -2147483647 ? -$width : 0;
                    }
                    $next = $format[$i + 1] ?? '';
                    if ($next !== '.' && $next !== 'l') {
                        $i++;
                        break;
                    }
                } elseif ($c === '.') {
                    $i++;
                    if (($format[$i] ?? '') === '*') {
                        $precision = self::int32(self::intArg($args, $used));
                        if ($precision < 0) $precision = $precision >= -2147483647 ? -$precision : -1;
                        $i++;
                    } else {
                        $digits = strspn($format, '0123456789', min($i, $n));
                        $precision = self::bounded(substr($format, $i, $digits));
                        $i += $digits;
                    }
                    if (($format[$i] ?? '') !== 'l') break;
                    $i--;
                } else break;
            }
            $c = $format[$i] ?? '';
            // Integers and %c expand to their precision, reals to their decimals; strings are only cut by it.
            if ($c !== '' && strpos('dirouxXpfeEgGcsqQwz%', $c) !== false) {
                if (strlen($out ?? '') + $width >= self::SQLITE_LENGTH) return null;
                if ($precision >= self::SQLITE_LENGTH - 10 && strpos('dirouxXpc', $c) !== false) return null;
                // Without "#", %g drops the zeros a precision adds, so any precision can be answered.
                if (($width > 100000 || $precision > 100000) && strpos('dirouxXpfeEgGc', $c) !== false
                    && ($width > 100000 || $alt || ($c !== 'g' && $c !== 'G'))) throw new SqlError('printf width too large');
            }
            $characters = false;
            switch ($c) {
                case 'd':
                case 'i':
                case 'r':
                case 'u':
                case 'x':
                case 'X':
                case 'o':
                case 'p':
                    $text = self::integer($c, self::intArg($args, $used), $prefix, $width, $precision, $alt, $zero, $comma);
                    break;
                case 'f':
                case 'e':
                case 'E':
                case 'g':
                case 'G':
                    $text = self::real($c, self::realArg($args, $used), $prefix, $width, $precision, $left, $alt, $alt2, $zero);
                    break;
                case '%':
                    $text = '%';
                    break;
                case 'n':
                    $text = '';
                    $width = 0;
                    break;
                case 'c':
                    // The first character of the argument's text; a NUL byte when there is none.
                    $s = self::textArg($args, $used) ?? '';
                    $one = $s === '' ? "\0" : $s[0];
                    if ((ord($one) & 0xc0) === 0xc0) {
                        for ($k = 1; $k < 4 && (ord($s[$k] ?? "\0") & 0xc0) === 0x80; $k++) $one .= $s[$k];
                    }
                    if ($precision > 1) {
                        $width -= $precision - 1;
                        if ($width > 1 && !$left) {
                            $out .= str_repeat(' ', $width - 1);
                            $width = 0;
                        }
                        $out .= str_repeat($one, $precision - 1);
                    }
                    $text = $one;
                    $characters = true;
                    break;
                case 's':
                case 'z':
                    $text = self::cString(self::textArg($args, $used) ?? '');
                    if ($precision >= 0) $text = substr($text, 0, $alt2 ? self::bytes($text, $precision) : $precision);
                    $characters = $alt2;
                    break;
                case 'q':
                case 'Q':
                case 'w':
                    $s = self::textArg($args, $used);
                    $null = $s === null;
                    $s = $null ? ($c === 'Q' ? 'NULL' : '(NULL)') : self::cString($s);
                    if ($precision >= 0) $s = substr($s, 0, $alt2 ? self::bytes($s, $precision) : $precision);
                    $quote = $c === 'w' ? '"' : "'";
                    $text = str_replace($quote, $quote . $quote, $s);
                    if ($c === 'Q' && !$null) $text = "'" . $text . "'";
                    $characters = $alt2;
                    break;
                default:
                    // An unknown conversion ends the output.
                    return $out;
            }
            // With "!" the width of a string counts characters, so add one for every continuation byte.
            if ($characters && $width > 0) $width += preg_match_all('/[\x80-\xBF]/', $text);
            $fill = $width - strlen($text);
            if ($fill > 100000) throw new SqlError('printf width too large');
            if ($fill > 0) $text = $left ? $text . str_repeat(' ', $fill) : str_repeat(' ', $fill) . $text;
            $out .= $text;
            if (strlen($out) > self::LIMIT) throw new SqlError('SQL value byte limit');
        }
        return $out;
    }

    // roundFunc() of func.c: with decimals, the value is printed with them and read back.
    public static function round(float $v, int $decimals): float {
        if ($v < -4503599627370496.0 || $v > 4503599627370496.0) return $v;
        $decimals = max(0, min(30, $decimals));
        if ($decimals === 0) return (float) (int) ($v + ($v < 0 ? -0.5 : 0.5));
        if (self::plain(abs($v), $decimals)) return (float) sprintf("%.{$decimals}F", $v);
        return (float) self::format('%.*f', [$decimals, $v]);
    }

    // True when C rounds $v >= 0 to these decimals as SQLite does, so that its slow arithmetic is not needed:
    // fewer than 12 digits are kept and what is cut off is not next to a half, where the two can part.
    private static function plain(float $v, int $decimals): bool {
        if ($decimals > 30 || !($v * 10.0 ** $decimals < 1e11)) return false;
        $cut = substr(sprintf('%.' . ($decimals + 4) . 'F', $v), -4);
        return $cut < '4998' || $cut > '5001';
    }

    // quote(): the SQL literal of a value.
    public static function quote(mixed $v): string {
        if ($v === null) return 'NULL';
        if ($v instanceof Blob) return "X'" . strtoupper(bin2hex($v->bytes)) . "'";
        if (is_string($v)) return "'" . str_replace("'", "''", self::cString($v)) . "'";
        if (is_int($v)) return (string) $v;
        $short = self::format('%!.15g', [$v]);
        return is_infinite($v) || (float) $short === $v ? $short : self::format('%!.20e', [$v]);
    }

    private static function cString(string $s): string {
        $end = strpos($s, "\0");
        return $end === false ? $s : substr($s, 0, $end);
    }

    private static function int32(int $v): int {
        $v &= 0xffffffff;
        return $v >= 0x80000000 ? $v - 0x100000000 : $v;
    }

    // A width or precision written in the format: an unsigned 32-bit counter of which 31 bits are kept.
    private static function bounded(string $digits): int {
        for ($v = $i = 0, $n = strlen($digits); $i < $n; $i++) $v = ($v * 10 + (int) $digits[$i]) & 0x7fffffff;
        return $v;
    }

    // Bytes taken by the first $count UTF-8 characters.
    private static function bytes(string $s, int $count): int {
        $n = strlen($s);
        for ($at = 0; $count > 0 && $at < $n; $count--) {
            if (ord($s[$at++]) >= 0xc0) while ($at < $n && (ord($s[$at]) & 0xc0) === 0x80) $at++;
        }
        return $at;
    }

    // The arguments as sqlite3_value_int64, _double and _text read them; past the last one, zero or NULL.
    private static function intArg(array $args, int &$used): int {
        return $used >= count($args) ? 0 : (Values::cast($args[$used++], 'INTEGER') ?? 0);
    }

    private static function realArg(array $args, int &$used): float {
        return $used >= count($args) ? 0.0 : (Values::cast($args[$used++], 'REAL') ?? 0.0);
    }

    private static function textArg(array $args, int &$used): ?string {
        return $used >= count($args) ? null : Values::text($args[$used++]);
    }

    private static function integer(
        string $c,
        int $v,
        string $prefix,
        int $width,
        int $precision,
        bool $alt,
        bool $zero,
        bool $comma
    ): string {
        if ($c === 'd' || $c === 'i' || $c === 'r') {
            if ($v < 0) $prefix = '-';
            $digits = ltrim((string) $v, '-');
        } else {
            $prefix = '';
            $digits = sprintf(['u' => '%u', 'x' => '%x', 'X' => '%X', 'o' => '%o', 'p' => '%X'][$c], $v);
        }
        if ($v === 0) $alt = false;
        // The suffix of an ordinal counts towards the zero padding, as it is written first.
        if ($c === 'r') {
            $magnitude = abs($v % 100);
            $last = $magnitude % 10;
            $digits .= ['th', 'st', 'nd', 'rd'][$last >= 4 || intdiv($magnitude, 10) === 1 ? 0 : $last];
        }
        if ($zero && $precision < $width - strlen($prefix)) $precision = $width - strlen($prefix);
        if ($precision > strlen($digits)) $digits = str_repeat('0', $precision - strlen($digits)) . $digits;
        if ($comma && ($c === 'd' || $c === 'i' || $c === 'u')) $digits = strrev(implode(',', str_split(strrev($digits), 3)));
        $lead = $alt ? (['x' => '0x', 'X' => '0X', 'o' => '0', 'p' => '0x'][$c] ?? '') : '';
        return $lead . $prefix . $digits;
    }

    private static function real(
        string $c,
        float $v,
        string $prefix,
        int $width,
        int $precision,
        bool $left,
        bool $alt,
        bool $alt2,
        bool $zero
    ): string {
        if (is_nan($v)) return 'NaN';
        if ($precision < 0) $precision = 6;
        if ($v < 0.0) {
            $v = -$v;
            $prefix = '-';
        }
        $generic = $c === 'g' || $c === 'G';
        $precision = min($precision, 100000000); // SQLITE_FP_PRECISION_LIMIT
        if ($generic && $precision > 0) $precision--;
        $at = $precision & 0xfff;
        $rounder = self::ROUND[$at % 10];
        for (; $at >= 10; $at -= 10) $rounder *= 1.0e-10;
        // Zeros that %g would drop again; past the largest exponent the choice of notation is the same.
        if ($generic && !$alt) $precision = min($precision, 400);
        if (is_infinite($v)) return $prefix . 'Inf';
        // The common case of amounts, "%.2f", without the long-double arithmetic.
        if ($c === 'f' && !$alt && !$alt2 && self::plain($v, $precision))
            return self::zeros($prefix . sprintf("%.{$precision}F", $v), strlen($prefix), $width, $left, $zero);
        $value = Extended::from($v);
        if ($c === 'f') {
            $binary = ((unpack('q', pack('d', $v))[1] >> 52) & 0x7ff) - 1023;
            if ($precision + intdiv($binary, 3) < 15) {
                $rounder = Extended::toDouble(Extended::add(
                    Extended::from($rounder),
                    Extended::mul($value, Extended::from(3e-16))
                ));
            }
            $value = Extended::add($value, Extended::from($rounder));
        }
        // Scale into [1, 10) and remember the decimal exponent.
        $exp = 0;
        if ($value[0] !== 0) {
            $scale = Extended::from(1.0);
            foreach ([[1e100, 100], [1e10, 10], [10.0, 1]] as [$factor, $step]) {
                $f = Extended::from($factor);
                while ($exp <= 350 && Extended::compare($value, Extended::mul($f, $scale)) >= 0) {
                    $scale = Extended::mul($scale, $f);
                    $exp += $step;
                }
            }
            $value = Extended::div($value, $scale);
            while (Extended::compare($value, Extended::from(1e-8)) < 0) {
                $value = Extended::mul($value, Extended::from(1e8));
                $exp -= 8;
            }
            while (Extended::compare($value, Extended::from(1.0)) < 0) {
                $value = Extended::mul($value, Extended::from(10.0));
                $exp--;
            }
            if ($exp > 350) return $prefix . 'Inf';
        }
        if ($c !== 'f') {
            $value = Extended::add($value, Extended::from($rounder));
            if (Extended::compare($value, Extended::from(10.0)) >= 0) {
                $value = Extended::mul($value, Extended::from(0.1));
                $exp++;
            }
        }
        $trim = $alt2;
        $exponential = $c === 'e' || $c === 'E';
        if ($generic) {
            $trim = !$alt;
            if ($exp < -4 || $exp > $precision) $exponential = true;
            else $precision -= $exp;
        }
        // Sixteen significant digits (26 with "!"), then zeros.
        $significant = $alt2 ? 26 : 16;
        $digits = static function (int $count) use (&$value, &$significant): string {
            $out = '';
            for (; $count > 0 && $significant > 0; $count--, $significant--) $out .= Extended::digit($value);
            return $count > 0 ? $out . str_repeat('0', $count) : $out;
        };
        $whole = $exponential ? 0 : $exp;
        $point = $precision > 0 || $alt || $alt2;
        $body = $prefix . ($whole < 0 ? '0' : $digits($whole + 1));
        if ($point) $body .= '.';
        $leading = max(0, -$whole - 1);
        $body .= str_repeat('0', $leading) . $digits($precision - $leading);
        if ($trim && $point) {
            $body = rtrim($body, '0');
            if (str_ends_with($body, '.')) $body = $alt2 ? $body . '0' : substr($body, 0, -1);
        }
        if ($exponential) {
            $body .= ($c === 'E' || $c === 'G' ? 'E' : 'e') . ($exp < 0 ? '-' : '+') . sprintf('%02d', abs($exp));
        }
        return self::zeros($body, strlen($prefix), $width, $left, $zero);
    }

    // The "0" flag of a real: zeros after the sign, up to the width.
    private static function zeros(string $body, int $sign, int $width, bool $left, bool $zero): string {
        if (!$zero || $left || strlen($body) >= $width) return $body;
        return substr($body, 0, $sign) . str_repeat('0', $width - strlen($body)) . substr($body, $sign);
    }
}
