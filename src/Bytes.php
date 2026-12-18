<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Fixed-width big-endian integers over byte strings. Every binary integer of the storage
// format goes through here, so a port needs only these few functions. Bounds are checked.
final class Bytes {
    public static function u32(string $b, int $p): int {
        if ($p < 0 || $p + 4 > strlen($b)) throw new StorageError('Truncated integer');
        return unpack('N', $b, $p)[1];
    }

    /** @return list<int> */
    public static function u32s(string $b, int $p, int $count): array {
        if ($p < 0 || $count < 1 || $p + 4 * $count > strlen($b)) throw new StorageError('Truncated integer');
        return array_values(unpack('N' . $count, $b, $p));
    }

    public static function putU32(int $v): string {
        if ($v < 0 || $v > 0xffffffff) throw new StorageError('Integer out of range');
        return pack('N', $v);
    }

    /** Signed two's-complement, 64 bits. */
    public static function i64(string $b, int $p): int {
        if ($p < 0 || $p + 8 > strlen($b)) throw new StorageError('Truncated integer');
        return unpack('J', $b, $p)[1];
    }
}
