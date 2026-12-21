<?php

declare(strict_types=1);

namespace GrugletDB\Sql;

// date(), time(), datetime(), julianday(), unixepoch() and strftime() with SQLite 3.40 semantics.
//
// Translated to PHP from SQLite 3.40.1 src/date.c (public domain), preserved in reference/sqlite/src/date.c:
// parsing, the computeJD/computeYMD/computeHMS fields, parseModifier and toLocaltime follow it function by
// function. A time value is a count of milliseconds since the Julian-day epoch; calendar fields are derived on
// demand and modifiers apply in order. Dates are not validated beyond the field ranges, so date('2024-02-30')
// is '2024-02-30', as in SQLite. One difference: the local time zone of 'localtime' and 'utc' is the PHP default
// time zone (date.timezone), not the TZ of the C library.
final class SqlDate {
    private const MAX_JD = 464269060799999;
    private const UNIX_EPOCH_MS = 210866760000000;
    // aXformType: name, limit, seconds per unit.
    private const UNITS = [
        'second' => [4.6427e+14, 1.0],
        'minute' => [7.7379e+12, 60.0],
        'hour' => [1.2897e+11, 3600.0],
        'day' => [5373485.0, 86400.0],
        'month' => [176546.0, 2592000.0],
        'year' => [14713.0, 31536000.0]
    ];

    // Time value of 'now', fixed for the running statement like SQLite's per-statement clock.
    public static ?int $now = null;

    private int $jd = 0;
    private int $y = 0, $mo = 0, $d = 0, $h = 0, $mi = 0;
    private float $s = 0.0;
    private int $tz = 0;
    private bool $validJd = false, $validYmd = false, $validHms = false, $validTz = false, $rawS = false;
    private bool $error = false, $tzSet = false;

    private static function now(): int {
        return self::$now ??= (int) (microtime(true) * 1000.0) + self::UNIX_EPOCH_MS;
    }

    // Parse the arguments of a date function. Null means the result is NULL.
    private static function parse(array $args): ?self {
        $p = new self();
        if (!$args) {
            $p->jd = self::now();
            $p->validJd = true;
        } else {
            $v = $args[0];
            if (is_int($v) || is_float($v)) $p->setRaw((float) $v);
            else {
                if ($v === null) return null;
                $text = Values::text($v);
                if (!$p->parseDateOrTime($text)) return null;
            }
            foreach (array_slice($args, 1) as $at => $m) {
                if ($m === null || !$p->modifier(Values::text($m), $at + 1)) return null;
            }
        }
        $p->computeJd();
        if ($p->error || $p->jd < 0 || $p->jd > self::MAX_JD) return null;
        return $p;
    }

    private function setRaw(float $r): void {
        $this->s = $r;
        $this->rawS = true;
        if ($r >= 0.0 && $r < 5373484.5) {
            $this->jd = (int) ($r * 86400000.0 + 0.5);
            $this->validJd = true;
        }
    }

    private static function digits(string $z, int $at, int $n, int $min, int $max): ?int {
        $part = substr($z, $at, $n);
        if (strlen($part) !== $n || strspn($part, '0123456789') !== $n) return null;
        $v = (int) $part;
        return $v < $min || $v > $max ? null : $v;
    }

    private static function isSpace(string $c): bool {
        return $c !== '' && strpos(" \t\n\v\f\r", $c) !== false;
    }

    private function parseDateOrTime(string $z): bool {
        if ($this->parseYmd($z)) return true;
        $this->reset();
        if ($this->parseHms($z, 0)) return true;
        $this->reset();
        if (strcasecmp($z, 'now') === 0) {
            $this->jd = self::now();
            $this->validJd = true;
            return true;
        }
        $n = self::wholeNumber($z);
        if ($n !== null) {
            $this->setRaw($n);
            return true;
        }
        return false;
    }

    private function reset(): void {
        $this->jd = $this->y = $this->mo = $this->d = $this->h = $this->mi = $this->tz = 0;
        $this->s = 0.0;
        $this->validJd = $this->validYmd = $this->validHms = $this->validTz = $this->rawS = false;
        $this->error = $this->tzSet = false;
    }

    // sqlite3AtoF() > 0: the whole string, apart from surrounding spaces, is a number.
    private static function wholeNumber(string $z): ?float {
        if (!preg_match('/\A[ \t\n\x0B\f\r]*([+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?)[ \t\n\x0B\f\r]*\z/D', $z, $m))
            return null;
        return (float) $m[1];
    }

    private function parseYmd(string $z): bool {
        $neg = false;
        $at = 0;
        if (($z[0] ?? '') === '-') {
            $neg = true;
            $at = 1;
        }
        $y = self::digits($z, $at, 4, 0, 14712);
        $m = $y === null || ($z[$at + 4] ?? '') !== '-' ? null : self::digits($z, $at + 5, 2, 1, 12);
        $d = $m === null || ($z[$at + 7] ?? '') !== '-' ? null : self::digits($z, $at + 8, 2, 1, 31);
        if ($d === null) return false;
        $at += 10;
        while ($at < strlen($z) && (self::isSpace($z[$at]) || $z[$at] === 'T')) $at++;
        if ($this->parseHms($z, $at)) {
            // The time part was read.
        } elseif ($at >= strlen($z)) $this->validHms = false;
        else return false;
        $this->validJd = false;
        $this->validYmd = true;
        $this->y = $neg ? -$y : $y;
        $this->mo = $m;
        $this->d = $d;
        if ($this->validTz) $this->computeJd();
        return true;
    }

    private function parseHms(string $z, int $at): bool {
        $h = self::digits($z, $at, 2, 0, 24);
        $m = $h === null || ($z[$at + 2] ?? '') !== ':' ? null : self::digits($z, $at + 3, 2, 0, 59);
        if ($m === null) return false;
        $at += 5;
        $s = 0;
        $ms = 0.0;
        if (($z[$at] ?? '') === ':') {
            $s = self::digits($z, $at + 1, 2, 0, 59);
            if ($s === null) return false;
            $at += 3;
            if (($z[$at] ?? '') === '.' && self::digit($z[$at + 1] ?? '')) {
                $scale = 1.0;
                $at++;
                while ($at < strlen($z) && self::digit($z[$at])) {
                    $ms = $ms * 10.0 + (ord($z[$at]) - 48);
                    $scale *= 10.0;
                    $at++;
                }
                $ms /= $scale;
            }
        }
        $this->validJd = false;
        $this->rawS = false;
        $this->validHms = true;
        $this->h = $h;
        $this->mi = $m;
        $this->s = $s + $ms;
        if (!$this->parseTimezone($z, $at)) return false;
        $this->validTz = $this->tz !== 0;
        return true;
    }

    private function parseTimezone(string $z, int $at): bool {
        while ($at < strlen($z) && self::isSpace($z[$at])) $at++;
        $this->tz = 0;
        $c = $z[$at] ?? '';
        if ($c === '') return true;
        if ($c === '-' || $c === '+') {
            $sign = $c === '-' ? -1 : 1;
            $hr = self::digits($z, $at + 1, 2, 0, 14);
            $mn = $hr === null || ($z[$at + 3] ?? '') !== ':' ? null : self::digits($z, $at + 4, 2, 0, 59);
            if ($mn === null) return false;
            $at += 6;
            $this->tz = $sign * ($mn + $hr * 60);
        } elseif ($c === 'Z' || $c === 'z') $at++;
        else return false;
        while ($at < strlen($z) && self::isSpace($z[$at])) $at++;
        $this->tzSet = true;
        return $at >= strlen($z);
    }

    private function computeJd(): void {
        if ($this->validJd) return;
        if ($this->validYmd) {
            $y = $this->y;
            $m = $this->mo;
            $d = $this->d;
        } else {
            $y = 2000;
            $m = 1;
            $d = 1;
        }
        if ($y < -4713 || $y > 9999 || $this->rawS) {
            $this->fail();
            return;
        }
        if ($m <= 2) {
            $y--;
            $m += 12;
        }
        $a = intdiv($y, 100);
        $b = 2 - $a + intdiv($a, 4);
        $x1 = intdiv(36525 * ($y + 4716), 100);
        $x2 = intdiv(306001 * ($m + 1), 10000);
        $this->jd = (int) (($x1 + $x2 + $d + $b - 1524.5) * 86400000);
        $this->validJd = true;
        if ($this->validHms) {
            $this->jd += $this->h * 3600000 + $this->mi * 60000 + (int) ($this->s * 1000 + 0.5);
            if ($this->validTz) {
                $this->jd -= $this->tz * 60000;
                $this->validYmd = $this->validHms = $this->validTz = false;
            }
        }
    }

    private function fail(): void {
        $this->reset();
        $this->error = true;
    }

    private function computeYmd(): void {
        if ($this->validYmd) return;
        if (!$this->validJd) {
            $this->y = 2000;
            $this->mo = 1;
            $this->d = 1;
        } elseif ($this->jd < 0 || $this->jd > self::MAX_JD) {
            $this->fail();
            return;
        } else {
            $z = intdiv($this->jd + 43200000, 86400000);
            $a = (int) (($z - 1867216.25) / 36524.25);
            $a = $z + 1 + $a - intdiv($a, 4);
            $b = $a + 1524;
            $c = (int) (($b - 122.1) / 365.25);
            $d = intdiv(36525 * ($c & 32767), 100);
            $e = (int) (($b - $d) / 30.6001);
            $x1 = (int) (30.6001 * $e);
            $this->d = $b - $d - $x1;
            $this->mo = $e < 14 ? $e - 1 : $e - 13;
            $this->y = $this->mo > 2 ? $c - 4716 : $c - 4715;
        }
        $this->validYmd = true;
    }

    private function computeHms(): void {
        if ($this->validHms) return;
        $this->computeJd();
        $ms = ($this->jd + 43200000) % 86400000;
        $this->s = $ms / 1000.0;
        $s = (int) $this->s;
        $this->s -= $s;
        $this->h = intdiv($s, 3600);
        $s -= $this->h * 3600;
        $this->mi = intdiv($s, 60);
        $this->s += $s - $this->mi * 60;
        $this->rawS = false;
        $this->validHms = true;
    }

    private function computeYmdHms(): void {
        $this->computeYmd();
        $this->computeHms();
    }

    private function clearFields(): void {
        $this->validYmd = $this->validHms = $this->validTz = false;
    }

    // toLocaltime(): years outside 1970..2037 borrow the calendar of a year of the same position in the leap cycle.
    private function toLocaltime(): void {
        $this->computeJd();
        $diff = 0;
        $jd = $this->jd;
        if ($jd < self::UNIX_EPOCH_MS || $jd > 213014145600000) {
            $x = clone $this;
            $x->computeYmdHms();
            $diff = (2000 + $x->y % 4) - $x->y;
            $x->y += $diff;
            $x->validJd = false;
            $x->computeJd();
            $jd = $x->jd;
        }
        $local = (new \DateTimeImmutable('@' . (intdiv($jd, 1000) - 21086676 * 10000)))
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        [$y, $mo, $d, $h, $mi, $s] = array_map('intval', explode(' ', $local->format('Y n j G i s')));
        $this->y = $y - $diff;
        $this->mo = $mo;
        $this->d = $d;
        $this->h = $h;
        $this->mi = $mi;
        $this->s = $s + ($this->jd % 1000) * 0.001;
        $this->validYmd = $this->validHms = true;
        $this->validJd = $this->rawS = $this->validTz = $this->error = false;
    }

    // 'utc': find the time whose local reading is this one; a value with an explicit zone already is UTC.
    private function toUtc(): void {
        if ($this->tzSet) return;
        $this->computeJd();
        $guess = $original = $this->jd;
        $error = $count = 0;
        do {
            $new = new self();
            $guess -= $error;
            $new->jd = $guess;
            $new->validJd = true;
            $new->toLocaltime();
            $new->computeJd();
            // iErr is a C int: before the start of the calendar the difference wraps, as in date.c.
            $error = ($new->jd - $original) & 0xffffffff;
            if ($error >= 0x80000000) $error -= 0x100000000;
        } while ($error && $count++ < 3);
        $this->reset();
        $this->jd = $guess;
        $this->validJd = true;
        $this->tzSet = true;
    }

    private function setUnix(float $seconds): void {
        $this->clearFields();
        $this->jd = (int) ($seconds * 1000.0 + 210866760000000.0 + 0.5);
        $this->validJd = true;
        $this->rawS = false;
    }

    // parseModifier(); $at is the position of the modifier among the arguments. False makes the result NULL.
    private function modifier(string $z, int $at): bool {
        $first = strtolower($z[0] ?? '');
        if ($first === 'a') {
            // A number is a Julian day when it is in that range, else seconds since 1970.
            if (strcasecmp($z, 'auto') !== 0 || $at > 1) return false;
            if (!$this->rawS || $this->validJd) $this->rawS = false;
            elseif ($this->s >= -210866760000.0 && $this->s <= 253402300799.0) $this->setUnix($this->s);
            else return false;
            return true;
        }
        if ($first === 'j') {
            if (strcasecmp($z, 'julianday') !== 0 || $at > 1 || !$this->validJd || !$this->rawS) return false;
            $this->rawS = false;
            return true;
        }
        if ($first === 'l') {
            if (strcasecmp($z, 'localtime') !== 0) return false;
            $this->toLocaltime();
            return true;
        }
        if ($first === 'u') {
            if (strcasecmp($z, 'unixepoch') === 0 && $this->rawS) {
                $r = $this->s * 1000.0 + 210866760000000.0;
                if ($at > 1 || !($r >= 0.0 && $r < 464269060800000.0)) return false;
                $this->setUnix($this->s);
                return true;
            }
            if (strcasecmp($z, 'utc') !== 0) return false;
            $this->toUtc();
            return true;
        }
        if ($first === 'w') {
            if (strncasecmp($z, 'weekday ', 8) !== 0) return false;
            $r = self::wholeNumber(substr($z, 8));
            if ($r === null || $r < 0.0 || $r >= 7.0 || (float) (int) $r !== $r) return false;
            $n = (int) $r;
            $this->computeYmdHms();
            $this->validTz = false;
            $this->validJd = false;
            $this->computeJd();
            $day = intdiv($this->jd + 129600000, 86400000) % 7;
            if ($day > $n) $day -= 7;
            $this->jd += ($n - $day) * 86400000;
            $this->clearFields();
            return true;
        }
        if ($first === 's') {
            if (strncasecmp($z, 'start of ', 9) !== 0) return false;
            if (!$this->validJd && !$this->validYmd && !$this->validHms) return false;
            $unit = substr($z, 9);
            $this->computeYmd();
            $this->validHms = true;
            $this->h = $this->mi = 0;
            $this->s = 0.0;
            $this->rawS = false;
            $this->validTz = false;
            $this->validJd = false;
            if (strcasecmp($unit, 'month') === 0) $this->d = 1;
            elseif (strcasecmp($unit, 'year') === 0) {
                $this->mo = 1;
                $this->d = 1;
            } elseif (strcasecmp($unit, 'day') !== 0) return false;
            return true;
        }
        if ($first === '+' || $first === '-' || self::digit($first)) return $this->shift($z);
        return false;
    }

    // "+NNN unit", "-NNN unit" and "+HH:MM:SS.FFF".
    private function shift(string $z): bool {
        $n = 1;
        $len = strlen($z);
        while ($n < $len && $z[$n] !== ':' && !self::isSpace($z[$n])) $n++;
        $r = self::wholeNumber(substr($z, 0, $n));
        if ($r === null) return false;
        if (($z[$n] ?? '') === ':') {
            $at = self::digit($z[0]) ? 0 : 1;
            $t = new self();
            if (!$t->parseHms($z, $at)) return false;
            $t->computeJd();
            $t->jd -= 43200000;
            $t->jd -= intdiv($t->jd, 86400000) * 86400000;
            if ($z[0] === '-') $t->jd = -$t->jd;
            $this->computeJd();
            $this->clearFields();
            $this->jd += $t->jd;
            return true;
        }
        $rest = ltrim(substr($z, $n), " \t\n\v\f\r");
        $m = strlen($rest);
        if ($m > 10 || $m < 3) return false;
        if (strtolower($rest[$m - 1]) === 's') $m--;
        $unit = strtolower(substr($rest, 0, $m));
        $this->computeJd();
        if (!isset(self::UNITS[$unit])) {
            $this->clearFields();
            return false;
        }
        [$limit, $seconds] = self::UNITS[$unit];
        if (!($r > -$limit && $r < $limit)) {
            $this->clearFields();
            return false;
        }
        $rounder = $r < 0 ? -0.5 : 0.5;
        if ($unit === 'month') {
            $this->computeYmdHms();
            $this->mo += (int) $r;
            $x = $this->mo > 0 ? intdiv($this->mo - 1, 12) : intdiv($this->mo - 12, 12);
            $this->y += $x;
            $this->mo -= $x * 12;
            $this->validJd = false;
            $r -= (int) $r;
        } elseif ($unit === 'year') {
            $this->computeYmdHms();
            $this->y += (int) $r;
            $this->validJd = false;
            $r -= (int) $r;
        }
        $this->computeJd();
        $this->jd += (int) ($r * 1000.0 * $seconds + $rounder);
        $this->clearFields();
        return true;
    }

    // Four digits of the year, with the sign before them: '-0001-03-15'.
    private function ymd(): string {
        return sprintf('%s%04d-%02d-%02d', $this->y < 0 ? '-' : '', abs($this->y), $this->mo, $this->d);
    }

    public static function date(array $args): ?string {
        $x = self::parse($args);
        if ($x === null) return null;
        $x->computeYmd();
        return $x->error ? null : $x->ymd();
    }

    public static function time(array $args): ?string {
        $x = self::parse($args);
        if ($x === null) return null;
        $x->computeHms();
        return $x->error ? null : sprintf('%02d:%02d:%02d', $x->h, $x->mi, (int) $x->s);
    }

    public static function datetime(array $args): ?string {
        $x = self::parse($args);
        if ($x === null) return null;
        $x->computeYmdHms();
        return $x->error ? null : $x->ymd() . sprintf(' %02d:%02d:%02d', $x->h, $x->mi, (int) $x->s);
    }

    public static function julianday(array $args): ?float {
        $x = self::parse($args);
        return $x === null ? null : $x->jd / 86400000.0;
    }

    public static function unixepoch(array $args): ?int {
        $x = self::parse($args);
        return $x === null ? null : intdiv($x->jd, 1000) - 21086676 * 10000;
    }

    public static function strftime(string $format, array $args): ?string {
        $x = self::parse($args);
        if ($x === null) return null;
        $x->computeJd();
        $x->computeYmdHms();
        if ($x->error) return null;
        $out = '';
        $n = strlen($format);
        for ($i = 0; $i < $n; $i++) {
            if ($format[$i] !== '%') {
                $out .= $format[$i];
                continue;
            }
            $i++;
            $c = $format[$i] ?? '';
            switch ($c) {
                case 'd':
                    $out .= sprintf('%02d', $x->d);
                    break;
                case 'f':
                    $out .= SqlPrintf::format('%06.3f', [min($x->s, 59.999)]);
                    break;
                case 'H':
                    $out .= sprintf('%02d', $x->h);
                    break;
                case 'W':
                case 'j':
                    $y = clone $x;
                    $y->validJd = false;
                    $y->mo = 1;
                    $y->d = 1;
                    $y->computeJd();
                    $day = intdiv($x->jd - $y->jd + 43200000, 86400000);
                    if ($c === 'W') {
                        $wd = intdiv($x->jd + 43200000, 86400000) % 7;
                        $out .= sprintf('%02d', intdiv($day + 7 - $wd, 7));
                    } else $out .= sprintf('%03d', $day + 1);
                    break;
                case 'J':
                    $out .= SqlPrintf::format('%.16g', [$x->jd / 86400000.0]);
                    break;
                case 'm':
                    $out .= sprintf('%02d', $x->mo);
                    break;
                case 'M':
                    $out .= sprintf('%02d', $x->mi);
                    break;
                case 's':
                    $out .= (string) (intdiv($x->jd, 1000) - 21086676 * 10000);
                    break;
                case 'S':
                    $out .= sprintf('%02d', (int) $x->s);
                    break;
                case 'w':
                    $out .= (string) (intdiv($x->jd + 129600000, 86400000) % 7);
                    break;
                case 'Y':
                    $out .= sprintf('%04d', $x->y);
                    break;
                case '%':
                    $out .= '%';
                    break;
                default:
                    return null;
            }
        }
        return $out;
    }

    private static function digit(string $c): bool {
        return strlen($c) === 1 && $c >= '0' && $c <= '9';
    }
}
