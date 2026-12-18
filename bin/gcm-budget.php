<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Environment.php';

require __DIR__ . '/../src/KeyEnvelope.php';

use GrugletDB\{Aes256Gcm, GcmBudget, KeyEnvelope, StorageError};

try {
    if (count($argv) < 4 || count($argv) > 6)
        throw new InvalidArgumentException(
            'Usage: gcm-budget.php init-fresh|status STORE LEDGER [CALL_LIMIT] [BYTE_LIMIT]'
        );
    if (\GrugletDB\Environment::get('GRUGLETDB_GCM_BUDGET') !== false)
        throw new StorageError('Unset GRUGLETDB_GCM_BUDGET for explicit ledger administration');
    $provider = KeyEnvelope::fromEnvironment($argv[2]);
    if (!$provider instanceof Aes256Gcm) throw new StorageError('AES key required');
    $parent = realpath(dirname($argv[3]));
    $store = realpath($argv[2]);
    $storeParent = realpath(dirname($argv[2]));
    if ($parent === false || ($store === false && $storeParent === false))
        throw new StorageError('Invalid store/ledger path');
    $store = $store === false ? $storeParent . '/' . basename($argv[2]) : $store;
    $path = $parent . '/' . basename($argv[3]);
    if ($path === $store || str_starts_with($path, $store . '/'))
        throw new StorageError('Ledger must be outside store');
    if ($argv[1] === 'init-fresh') {
        if (file_exists($store) || is_link($store))
            throw new StorageError('Fresh store path must not exist; key must also be new and unused');
        $ledger = GcmBudget::initialize(
            $provider,
            $path,
            isset($argv[4]) ? (int) $argv[4] : 16777216,
            isset($argv[5]) ? (int) $argv[5] : 1099511627776
        );
    } elseif ($argv[1] === 'status' && count($argv) === 4) $ledger = GcmBudget::openLedger($provider, $path);
    else throw new InvalidArgumentException('Unknown command');
    echo json_encode($ledger->status(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
