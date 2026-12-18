<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Environment.php';

// SPDX-License-Identifier: LGPL-3.0-only
// Invoked by bin/grugletdb.php for the versioned operations interface.
require_once __DIR__ . '/../src/Operations.php';
require_once __DIR__ . '/../src/KeyEnvelope.php';

use GrugletDB\{LocalStore, Operations, StorageBusy, KeyEnvelope};

if (PHP_SAPI !== 'cli') exit(1);

ini_set('display_errors', '0');

ini_set('log_errors', '0');

set_error_handler(static function (int $severity): bool {
    if (!(error_reporting() & $severity)) return true;
    throw new RuntimeException('Runtime I/O error');
});

function opsOutput(array $r, int $code): never {
    echo json_encode($r, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit($code);
}

function opsLimit(string $s): int {
    if (!preg_match('/\A[1-9][0-9]{0,6}\z/D', $s) || (int) $s > 1000000) throw new InvalidArgumentException('Limit');
    return (int) $s;
}

$op = $argv[1] ?? '';

try {
    $tx = $op === 'tx-status';
    $inspect = $op === 'inspect';
    if (
        !in_array($op, ['health', 'inspect', 'verify', 'verify-quick', 'tx-status'], true)
            || count($argv) < 3
            || count($argv) > ($tx ? 5 : ($inspect ? 4 : 3))
            || ($tx && (!isset($argv[3]) || !preg_match('/\A[0-9a-f]{32}\z/D', $argv[3])))
    )
        throw new InvalidArgumentException('Usage');
    $limit = isset($argv[$tx ? 4 : 3]) ? opsLimit($argv[$tx ? 4 : 3]) : 100000;
    $path = $argv[2];
    if (
        str_contains($path, '://')
            || is_link($path)
            || !is_dir($path)
            || !is_file($path . '/STORAGE_MODE')
            || !is_dir($path . '/objects')
            || !is_file($path . '/commit.lock')
    )
        throw new RuntimeException('Existing store required');
    // Ledger is external mutable state. Do not initialize a missing ledger lock via a health probe.
    $budget = \GrugletDB\Environment::get('GRUGLETDB_GCM_BUDGET');
    if (!$tx && $budget !== false && (!is_file($budget . '.lock') || is_link($budget . '.lock')))
        throw new RuntimeException('Existing ledger lock required');
    $enc = KeyEnvelope::fromEnvironment($path);
    // Reconciliation is the one operation allowed to take an exclusive durability barrier.
    $store = $tx
        ? new LocalStore($path, encryption: $enc, nonBlockingOpen: true)
        : LocalStore::forInspection($path, $enc);
    if ($tx) {
        $r = Operations::transactionStatus($store, $argv[3], $limit);
        opsOutput($r, $r['status'] === 'committed' ? 0 : 3);
    }
    $r = Operations::inspect($store, $op === 'verify-quick' ? 'quick' : $op, $limit);
    opsOutput($r, $r['status'] === 'ok' ? 0 : 1);
} catch (StorageBusy $e) {
    opsOutput(['schema' => 1, 'scope' => 'local_store', 'status' => 'busy', 'reason' => 'lock_contention'], 2);
} catch (InvalidArgumentException $e) {
    opsOutput(
        [
            'schema' => 1,
            'status' => 'invalid_arguments',
            'usage' => 'health|inspect|verify|verify-quick DATABASE_DIR [inventory_limit for inspect]; tx-status DATABASE_DIR TXID [manifest_limit]'
        ],
        64
    );
} catch (Throwable $e) {
    opsOutput(
        [
            'schema' => 1,
            'scope' => 'local_store',
            'status' => 'error',
            'reason' => 'store_or_configuration_unavailable'
        ],
        1
    );
}
