<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Typed form of one immutable run descriptor (format "grugletdb-run-v1"). fromArray() is the
// single validator; toArray() emits the canonical key order, so the JSON bytes (and the object
// ids derived from them) are unchanged. Bounds are lowercase hex of the raw key bytes.
final class BlockRef {
    public function __construct(
        public readonly string $id,
        public readonly string $min,
        public readonly string $max,
        public readonly ?string $sha256 = null,
        public readonly ?int $offset = null,
        public readonly ?int $length = null,
        public readonly ?int $packSize = null
    ) {}

    public static function fromArray(array $b, bool $allowPacked): self {
        if (!is_string($b['id'] ?? null) || !is_string($b['min'] ?? null) || !is_string($b['max'] ?? null))
            throw new StorageError('Invalid block reference');
        Codec::checkId($b['id']);
        if (!RunDescriptor::validBound($b['min']) || !RunDescriptor::validBound($b['max']) || strcmp($b['min'], $b['max']) > 0)
            throw new StorageError('Block bounds mismatch');
        if (array_key_exists('sha256', $b)) {
            if (!is_string($b['sha256']) || !isset($b['offset'], $b['length']))
                throw new StorageError('Invalid block digest');
            Codec::checkId($b['sha256']);
        }
        if (
            array_key_exists('pack_size', $b)
                && (!isset($b['sha256']) || !is_int($b['pack_size']) || $b['pack_size'] < 8 || $b['pack_size'] > 1048576)
        )
            throw new StorageError('Invalid pack size');
        if (array_key_exists('offset', $b) || array_key_exists('length', $b)) {
            if (
                !$allowPacked
                    || !is_int($b['offset'] ?? null)
                    || !is_int($b['length'] ?? null)
                    || $b['offset'] < 4
                    || $b['length'] < 4
                    || $b['offset'] > 1048576
                    || $b['length'] > 1048576 - $b['offset']
                    || (isset($b['pack_size']) && $b['offset'] + $b['length'] > $b['pack_size'])
            )
                throw new StorageError('Invalid packed block reference');
        }
        return new self($b['id'], $b['min'], $b['max'], $b['sha256'] ?? null, $b['offset'] ?? null, $b['length'] ?? null, $b['pack_size'] ?? null);
    }

    public function isPacked(): bool {
        return $this->offset !== null || $this->length !== null;
    }

    public function toArray(): array {
        $a = ['min' => $this->min, 'max' => $this->max];
        if ($this->offset !== null) $a['offset'] = $this->offset;
        if ($this->length !== null) $a['length'] = $this->length;
        if ($this->sha256 !== null) $a['sha256'] = $this->sha256;
        $a['id'] = $this->id;
        if ($this->packSize !== null) $a['pack_size'] = $this->packSize;
        return $a;
    }
}

final class RunDescriptor {
    /** @param list<BlockRef> $blocks */
    public function __construct(
        public readonly string $min,
        public readonly string $max,
        public readonly array $blocks,
        public readonly string $bloom,
        public readonly int $count
    ) {}

    public static function validBound(string $hex): bool {
        return strlen($hex) <= 2097152
            && strlen($hex) % 2 === 0
            && ($hex === '' || strspn($hex, '0123456789abcdef') === strlen($hex));
    }

    public static function fromArray(array $r, bool $allowPacked): self {
        if (
            array_key_exists('_ref', $r)
                || !is_array($r['blocks'] ?? null)
                || !array_is_list($r['blocks'])
                || !$r['blocks']
                || !is_string($r['min'] ?? null)
                || !is_string($r['max'] ?? null)
                || !is_string($r['bloom'] ?? null)
                || !is_int($r['count'] ?? null)
                || $r['count'] < 1
        )
            throw new StorageError('Invalid immutable run descriptor');
        if (
            !self::validBound($r['min'])
                || !self::validBound($r['max'])
                || strcmp($r['min'], $r['max']) > 0
                || strlen($r['bloom']) > 1398104
        )
            throw new StorageError('Invalid run bounds or bloom');
        $bits = base64_decode($r['bloom'], true);
        if ($bits === false || strlen($bits) < 8 || strlen($bits) > 1048576) throw new StorageError('Invalid bloom');
        $blocks = [];
        $previous = null;
        foreach ($r['blocks'] as $b) {
            if (!is_array($b)) throw new StorageError('Invalid block reference');
            $block = BlockRef::fromArray($b, $allowPacked);
            if ($previous !== null && strcmp($previous, $block->min) >= 0) throw new StorageError('Block bounds mismatch');
            $previous = $block->max;
            $blocks[] = $block;
        }
        if ($blocks[0]->min !== $r['min'] || $previous !== $r['max'] || count($blocks) > $r['count'])
            throw new StorageError('Run bounds/count mismatch (Block bounds)');
        return new self($r['min'], $r['max'], $blocks, $r['bloom'], $r['count']);
    }

    public function isPacked(): bool {
        foreach ($this->blocks as $b) if ($b->isPacked()) return true;
        return false;
    }

    public function toArray(): array {
        return [
            'min' => $this->min,
            'max' => $this->max,
            'blocks' => array_map(static fn (BlockRef $b) => $b->toArray(), $this->blocks),
            'bloom' => $this->bloom,
            'count' => $this->count
        ];
    }
}
