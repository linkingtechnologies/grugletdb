<?php

declare(strict_types=1);

namespace GrugletDB;

require_once __DIR__ . '/Storage.php';

// Keys and values are byte strings; null is a tombstone, not SQL NULL. BinaryLsm is the implementation.
interface IndexEngine {
    public function name(): string;

    public function empty(): array;

    public function get(array $state, string $key): ?string;

    public function apply(array $state, array $writes): array;

    public function rows(array $state): iterable;

    // Live pairs of [$lo, $hi), a null bound being open, in either direction.
    public function range(array $state, ?string $lo, ?string $hi, bool $reverse = false): iterable;

    public function objects(array $state): iterable;
}

interface PreparedEngine extends IndexEngine {
    public function prepare(array $writes): array;

    public function attach(array $state, array $run): array;

    public function compact(array $state): array;
}
