<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Microsecond instants as ISO 8601 text, in plain integer arithmetic so that PHP and Python agree exactly.
final class Instant {
    // 'YYYY-MM-DD[T ]hh:mm:ss[.f{1,6}]' followed by Z or +hh:mm / -hh:mm; null when the text is anything else.
    public static function parse(string $text): ?int {
        if (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,6}))?(Z|[+-]\d{2}:\d{2})\z/D', $text, $m))
            return null;
        [$y, $mo, $d, $h, $mi, $s] = array_map('intval', array_slice($m, 1, 6));
        $leap = $y % 4 === 0 && ($y % 100 !== 0 || $y % 400 === 0);
        $days = [31, $leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        if ($y < 1 || $mo < 1 || $mo > 12 || $d < 1 || $d > $days[$mo - 1] || $h > 23 || $mi > 59 || $s > 59) return null;
        $offset = 0;
        if ($m[8] !== 'Z') {
            $oh = (int) substr($m[8], 1, 2);
            $om = (int) substr($m[8], 4, 2);
            if ($oh > 23 || $om > 59) return null;
            $offset = ($oh * 3600 + $om * 60) * ($m[8][0] === '-' ? -1 : 1);
        }
        $a = $y - ($mo <= 2 ? 1 : 0);
        $era = intdiv($a, 400);
        $yoe = $a - $era * 400;
        $doy = intdiv(153 * ($mo + ($mo > 2 ? -3 : 9)) + 2, 5) + $d - 1;
        $doe = $yoe * 365 + intdiv($yoe, 4) - intdiv($yoe, 100) + $doy;
        $epochDays = $era * 146097 + $doe - 719468;
        $fraction = (int) str_pad($m[7] ?? '', 6, '0');
        return (($epochDays * 86400 + $h * 3600 + $mi * 60 + $s) - $offset) * 1000000 + $fraction;
    }

    // UTC, always six fractional digits: 2026-12-20T10:00:00.000000Z.
    public static function format(int $micros): string {
        $fraction = $micros % 1000000;
        if ($fraction < 0) $fraction += 1000000;
        $seconds = intdiv($micros - $fraction, 1000000);
        return gmdate('Y-m-d\TH:i:s', $seconds) . sprintf('.%06dZ', $fraction);
    }
}
