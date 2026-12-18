<?php

declare(strict_types=1);

namespace GrugletDB\Adodb;

// SPDX-License-Identifier: LGPL-3.0-only
// Original GrugletDB code. Maps SQLite declared types to ADOdb's one-letter meta types and back, following
// the documented ADOdb meta type letters (C X B D T L I N R) and SQLite's affinity rules.

final class TypeMap {
    /** @return array{0: string, 1: int, 2: int} base type name (upper case), length (-1 when none), scale */
    public static function parse(string $declared): array {
        $declared = trim($declared);
        $len = -1;
        $scale = 0;
        if (preg_match('/\A([^(]*)\(\s*(\d+)\s*(?:,\s*(\d+)\s*)?\)(.*)\z/Ds', $declared, $m) === 1) {
            $len = (int) $m[2];
            $scale = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : 0;
            $declared = trim($m[1] . ' ' . $m[4]);
        }
        return [strtoupper(preg_replace('/\s+/', ' ', $declared)), $len, $scale];
    }

    public static function meta(string $declared, int $len = -1): string {
        [$base, $parsedLen] = self::parse($declared);
        if ($len < 0) $len = $parsedLen;
        if ($base === '') return 'B';
        if ($base === 'DATE') return 'D';
        if (in_array($base, ['DATETIME', 'TIMESTAMP', 'TIME'], true)) return 'T';
        if (in_array($base, ['BOOL', 'BOOLEAN', 'BIT'], true) || ($base === 'TINYINT' && $len === 1)) return 'L';
        if (str_contains($base, 'INT')) return 'I';
        if (str_contains($base, 'BLOB') || str_contains($base, 'BINARY') || $base === 'BYTEA') return 'B';
        if (str_contains($base, 'CLOB') || str_contains($base, 'TEXT') || in_array($base, ['JSON', 'XML'], true))
            return 'X';
        if (str_contains($base, 'CHAR')) return 'C';
        if (
            str_contains($base, 'REAL') || str_contains($base, 'FLOA') || str_contains($base, 'DOUB')
                || str_contains($base, 'DEC') || str_contains($base, 'NUM')
        )
            return 'N';
        return 'N';
    }

    /** The SQLite type that stores an ADOdb meta type, as ADOdb's own SQLite data dictionary names it. */
    public static function actual(string $meta): string {
        return match (strtoupper($meta)) {
            'C', 'C2' => 'VARCHAR',
            'X' => 'TEXT',
            'XL', 'X2' => 'LONGTEXT',
            'B' => 'BLOB',
            'D' => 'DATE',
            'T' => 'DATETIME',
            'L' => 'BOOLEAN',
            'I1' => 'TINYINT',
            'I', 'I4', 'R' => 'INTEGER',
            'I2' => 'SMALLINT',
            'I8' => 'BIGINT',
            'F' => 'DOUBLE',
            'N' => 'NUMERIC',
            default => $meta
        };
    }
}
