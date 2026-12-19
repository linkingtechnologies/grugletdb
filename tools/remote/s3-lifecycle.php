<?php

declare(strict_types=1);

// SPDX-License-Identifier: LGPL-3.0-only
// Trusted operator tool. No object deletion, expiry or automatic acknowledgement.
require_once __DIR__ . '/../../src/Remote/Remote.php';

use GrugletDB\{
    Environment, AwsCloudConfig, S3HttpTransport, S3Store, StorageError, Conflict, UnknownCommit, Codec,
    DistributedControl
};

function requiredLifecycle(string $name): string {
    $v = Environment::get($name);
    if ($v === false || $v === '') throw new StorageError('Missing ' . $name);
    return $v;
}

function readLifecyclePlan(string $file): array {
    if (!is_file($file)) throw new StorageError('Missing plan');
    $raw = file_get_contents($file, false, null, 0, 65537);
    if ($raw === false || strlen($raw) > 65536) throw new StorageError('Invalid or oversized plan');
    return Codec::decode($raw);
}

try {
    $op = $argv[1] ?? '';
    $counts = [
        'status' => 2,
        'metrics' => 2,
        'inventory' => 2,
        'result' => 3,
        'plan' => 2,
        'apply' => 4,
        'reconcile' => 4,
        'drain' => 2,
        'ack' => 4
    ];
    if (
        PHP_SAPI !== 'cli'
            || !isset($counts[$op])
            || (count($argv) !== $counts[$op] && !($op === 'result' && count($argv) === 4))
    )
        throw new StorageError(
            'Usage: status | metrics | inventory | result TXID [MAX_MANIFESTS] | plan | apply PLAN DIGEST | reconcile PLAN DIGEST | drain | ack TXID REQUEST_OBJECT_ID'
        );
    if (in_array($op, ['apply', 'drain', 'ack'], true) && Environment::get('GRUGLETDB_S3_LIFECYCLE_CONFIRM') !== 'yes')
        throw new StorageError('Explicit lifecycle confirmation required');
    if ($op === 'apply' && Environment::get('GRUGLETDB_S3_LIFECYCLE_EXTERNAL_QUIESCENCE') !== 'yes')
        throw new StorageError('External exclusion of ALL clients and in-flight requests required');
    if ($op === 'ack' && Environment::get('GRUGLETDB_S3_LIFECYCLE_RECEIPT_CONSUMED') !== 'yes')
        throw new StorageError('Durable receipt consumption must be confirmed');
    $version = requiredLifecycle('GRUGLETDB_S3_LIFECYCLE_VERSION');
    if (!in_array($version, ['8', '9'], true)) throw new StorageError('Only v8/v9 supported');
    $region = requiredLifecycle('AWS_REGION');
    $signer = AwsCloudConfig::signer($region);
    $enc = AwsCloudConfig::encryption(
        $signer,
        $region,
        sys_get_temp_dir() . '/grugletdb-remote-key-placeholder-' . bin2hex(random_bytes(16))
    );
    $http = new S3HttpTransport(
        $signer,
        requiredLifecycle('GRUGLETDB_S3_ENDPOINT'),
        requiredLifecycle('GRUGLETDB_S3_BUCKET'),
        10,
        Environment::get('GRUGLETDB_S3_LOOPBACK_HTTP') === 'yes'
    );
    $s = new S3Store(
        $http,
        requiredLifecycle('GRUGLETDB_S3_PREFIX'),
        $enc,
        rangePacks: Environment::get('GRUGLETDB_S3_RANGE_PACKS') !== 'no');
    $db = GrugletDB\openDatabase('lsm-o1', $s, 0);
    switch ($op) {
        case 'status':
            $out = $s->lifecycleStatus();
            break;
        case 'metrics':
            echo $s->lifecyclePrometheus();
            exit(0);
        case 'inventory':
            $out = $s->lifecycleInventory();
            break;
        case 'plan':
            $out = $s->lifecycleRecoveryPlan();
            break;
        case 'apply':
            $out = $s->applyLifecycleRecovery(readLifecyclePlan($argv[2]), $argv[3], true);
            break;
        case 'reconcile':
            $out = $s->reconcileLifecycleRecovery(readLifecyclePlan($argv[2]), $argv[3]);
            break;
        case 'drain':
            $out = ['resolved' => $s->drainQueue($db->planGroup(...)), 'status' => $s->lifecycleStatus()];
            break;
        case 'result':
            $limit = isset($argv[3]) ? (int) $argv[3] : 10000;
            if (isset($argv[3]) && (string) $limit !== $argv[3]) throw new StorageError('Invalid history scan limit');
            $out = $s->lifecycleTransactionStatus($argv[2], $limit);
            break;
        case 'ack':
            DistributedControl::checkToken($argv[2]);
            Codec::checkId($argv[3]);
            $r = $s->queueResult($argv[2]);
            if ($r === null || $r['status'] === 'pending' || $r['object'] !== $argv[3])
                throw new Conflict('Exact terminal receipt required; inspect result');
            $s->acknowledge($argv[2], $argv[3]);
            $out = ['receipt_absent_confirmed_by_ack' => true, 'retry_authorized' => false];
            break;
    }
    echo json_encode($out, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (UnknownCommit $e) {
    fwrite(STDERR, "Outcome unknown; keep exclusion and reconcile, never retry blindly.\n");
    exit(3);
} catch (Throwable $e) {
    fwrite(
        STDERR,
        'Lifecycle operation stopped: ' . get_class($e) . ': ' . $e->getMessage()
            . "\nInspect status; no object deletion authorized.\n"
    );
    exit(1);
}
