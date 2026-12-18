<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Hand-written JSON encoder that reproduces json_encode(JSON_UNESCAPED_SLASHES) byte for byte,
// so object ids do not depend on the PHP runtime. Rules: no whitespace; object keys keep
// insertion order; strings are UTF-8, with " \ \b \f \n \r \t and other C0 controls escaped,
// non-ASCII as lowercase \uXXXX (UTF-16 surrogate pairs above U+FFFF); "/" and DEL are literal;
// integers are decimal. A PHP list is a JSON array, any other array an object; empty is [].
// Floats are the one runtime-dependent case: the shortest round-trip form is delegated to PHP.
final class CanonicalJson {
    public static function encode(mixed $v): string {
        if ($v === null) return 'null';
        if ($v === true) return 'true';
        if ($v === false) return 'false';
        if (is_int($v)) return (string) $v;
        if (is_float($v)) {
            if (!is_finite($v)) throw new StorageError('Non-finite number');
            return json_encode($v, JSON_THROW_ON_ERROR);
        }
        if (is_string($v)) return self::string($v);
        if (!is_array($v)) throw new StorageError('Unsupported JSON value');
        $out = [];
        if (array_is_list($v)) {
            foreach ($v as $item) $out[] = self::encode($item);
            return '[' . implode(',', $out) . ']';
        }
        foreach ($v as $k => $item) $out[] = self::string((string) $k) . ':' . self::encode($item);
        return '{' . implode(',', $out) . '}';
    }

    private static function string(string $s): string {
        if (preg_match('//u', $s) !== 1) throw new StorageError('Invalid UTF-8');
        if (preg_match('/[^\x20\x21\x23-\x5b\x5d-\x7f]/', $s) !== 1) return '"' . $s . '"';
        return '"' . preg_replace_callback('/[^\x20\x21\x23-\x5b\x5d-\x7f]/u', static function (array $m): string {
            $c = $m[0];
            switch ($c) {
                case '"': return '\\"';
                case '\\': return '\\\\';
                case "\x08": return '\\b';
                case "\x0c": return '\\f';
                case "\n": return '\\n';
                case "\r": return '\\r';
                case "\t": return '\\t';
            }
            $b = unpack('C*', $c);
            $cp = match (count($b)) {
                1 => $b[1],
                2 => (($b[1] & 0x1f) << 6) | ($b[2] & 0x3f),
                3 => (($b[1] & 0x0f) << 12) | (($b[2] & 0x3f) << 6) | ($b[3] & 0x3f),
                default => (($b[1] & 0x07) << 18) | (($b[2] & 0x3f) << 12) | (($b[3] & 0x3f) << 6) | ($b[4] & 0x3f),
            };
            if ($cp > 0xffff) {
                $cp -= 0x10000;
                return sprintf('\\u%04x\\u%04x', 0xd800 | ($cp >> 10), 0xdc00 | ($cp & 0x3ff));
            }
            return sprintf('\\u%04x', $cp);
        }, $s) . '"';
    }
}
