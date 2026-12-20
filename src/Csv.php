<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Original GrugletDB implementation of "grugletdb-csv-v1" (docs/EXPORT_AND_SALVAGE.md): RFC 4180 CSV, UTF-8
// (TEXT bytes are written as they are), LF line ends, with SQL values that survive a round trip unchanged.
// Mirrored by python/grugletdb/csvcodec.py; both must produce identical bytes.
//   NULL    unquoted empty field        INTEGER  decimal, signed 64 bit
//   REAL    shortest round-trip decimal that always has a "." or an exponent (see formatReal)
//   BLOB    x'lowercase hex', unquoted  TEXT     quoted whenever CSV needs it or whenever it could read as a non-text value
require_once __DIR__ . '/Sql/Values.php';

use GrugletDB\Sql\Blob;

final class CsvError extends \RuntimeException {}

final class Csv {
    public const FORMAT = 'grugletdb-csv-v1';

    /** The shortest decimal text that reads back as the same binary64, in one layout for every runtime. */
    public static function formatReal(float $v): string {
        if (is_nan($v) || is_infinite($v)) throw new CsvError('NaN and infinity cannot be stored');
        $negative = $v < 0 || ($v == 0.0 && fdiv(1.0, $v) < 0);
        $a = abs($v);
        if ($a == 0.0) return $negative ? '-0.0' : '0.0';
        $s = '';
        for ($p = 0; $p < 17; $p++) {
            $s = sprintf('%.' . $p . 'e', $a);
            if ((float) $s === $a) break;
        }
        if (preg_match('/\A([0-9])(?:\.([0-9]+))?e([+-][0-9]+)\z/D', $s, $m) !== 1) throw new CsvError('Real format');
        $digits = rtrim($m[1] . ($m[2] ?? ''), '0');
        $x = (int) $m[3];
        $n = strlen($digits);
        if ($x >= -4 && $x <= 16) {
            if ($x >= 0)
                $text = $n <= $x + 1
                    ? $digits . str_repeat('0', $x + 1 - $n) . '.0'
                    : substr($digits, 0, $x + 1) . '.' . substr($digits, $x + 1);
            else $text = '0.' . str_repeat('0', -$x - 1) . $digits;
        } else
            $text = $digits[0] . '.' . ($n > 1 ? substr($digits, 1) : '0') . 'e' . ($x < 0 ? '-' : '+') . abs($x);
        return ($negative ? '-' : '') . $text;
    }

    public static function encodeField(mixed $v): string {
        if ($v === null) return '';
        if (is_int($v)) return (string) $v;
        if (is_float($v)) return self::formatReal($v);
        if ($v instanceof Blob) return "x'" . bin2hex($v->bytes) . "'";
        if (!is_string($v)) throw new CsvError('Unsupported value');
        if (
            $v === ''
                || strpbrk($v, ",\"\r\n") !== false
                || $v[0] === ' '
                || $v[strlen($v) - 1] === ' '
                || preg_match('/\A(?:[+-]?[0-9.]|[xX]\x27)/D', $v) === 1
        )
            return '"' . str_replace('"', '""', $v) . '"';
        return $v;
    }

    /** One record including its line feed. */
    public static function encodeRow(array $values): string {
        $out = [];
        foreach ($values as $v) $out[] = self::encodeField($v);
        return implode(',', $out) . "\n";
    }

    private static function unquoted(string $f): mixed {
        if ($f === '') return null;
        if (preg_match('/\A(?:0|-?[1-9][0-9]*)\z/D', $f) === 1) {
            if ((string) (int) $f !== $f) throw new CsvError('Integer out of range: ' . $f);
            return (int) $f;
        }
        if (preg_match('/\A-?[0-9]+\.[0-9]+(?:e[+-][0-9]+)?\z/D', $f) === 1) {
            $r = (float) $f;
            if (is_infinite($r)) throw new CsvError('Real out of range: ' . $f);
            return $r;
        }
        if (preg_match('/\Ax\x27((?:[0-9a-f]{2})*)\x27\z/D', $f, $m) === 1) return new Blob((string) hex2bin($m[1]));
        if (
            preg_match('/\A(?:[+-]?[0-9.]|[xX]\x27)/D', $f) === 1
                || strpbrk($f, "\"\r") !== false
                || $f[0] === ' '
                || $f[strlen($f) - 1] === ' '
        )
            throw new CsvError('Malformed unquoted field');
        return $f;
    }

    /** Fields of one record without its line feed. */
    public static function parseRecord(string $rec): array {
        $fields = [];
        $n = strlen($rec);
        $p = 0;
        while (true) {
            if ($p < $n && $rec[$p] === '"') {
                $buf = '';
                $p++;
                while (true) {
                    $q = strpos($rec, '"', $p);
                    if ($q === false) throw new CsvError('Unterminated quoted field');
                    $buf .= substr($rec, $p, $q - $p);
                    if ($q + 1 < $n && $rec[$q + 1] === '"') {
                        $buf .= '"';
                        $p = $q + 2;
                        continue;
                    }
                    $p = $q + 1;
                    break;
                }
                $fields[] = $buf;
                if ($p === $n) break;
                if ($rec[$p] !== ',') throw new CsvError('Text after closing quote');
                $p++;
            } else {
                $q = strpos($rec, ',', $p);
                $fields[] = self::unquoted($q === false ? substr($rec, $p) : substr($rec, $p, $q - $p));
                if ($q === false) break;
                $p = $q + 1;
            }
        }
        return $fields;
    }

    /** All records of a string. */
    public static function decode(string $data): array {
        $f = fopen('php://memory', 'w+b');
        fwrite($f, $data);
        rewind($f);
        $rows = [];
        foreach ((new CsvReader($f))->rows() as $row) $rows[] = $row;
        fclose($f);
        return $rows;
    }
}

final class CsvWriter {
    /** @param resource $stream */
    public function __construct(private $stream, private bool $hash = false) {
        $this->ctx = $hash ? hash_init('sha256') : null;
    }

    private $ctx;
    public int $rows = 0;

    public function writeRow(array $values): void {
        $line = Csv::encodeRow($values);
        if ($this->ctx !== null) hash_update($this->ctx, $line);
        if (fwrite($this->stream, $line) !== strlen($line)) throw new CsvError('Write failed');
        $this->rows++;
    }

    /** SHA-256 of everything written so far (only with $hash = true). */
    public function sha256(): string {
        return hash_final(hash_copy($this->ctx));
    }
}

final class CsvReader {
    /** @param resource $stream */
    public function __construct(private $stream) {}

    /** The next record, or null at the end. A record without a final line feed is accepted. */
    public function readRow(): ?array {
        $line = fgets($this->stream);
        if ($line === false) return null;
        $quotes = substr_count($line, '"');
        while ($quotes % 2 === 1) {
            $more = fgets($this->stream);
            if ($more === false) throw new CsvError('Unterminated quoted field');
            $quotes += substr_count($more, '"');
            $line .= $more;
        }
        if ($line[strlen($line) - 1] === "\n") $line = substr($line, 0, -1);
        return Csv::parseRecord($line);
    }

    public function rows(): \Generator {
        while (($row = $this->readRow()) !== null) yield $row;
    }
}
