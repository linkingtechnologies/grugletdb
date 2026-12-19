<?php

declare(strict_types=1);

require_once __DIR__ . '/../../src/Environment.php';

// SPDX-License-Identifier: LGPL-3.0-only
// Trusted operator CLI. Never creates or deletes a database/prefix.
require __DIR__ . '/../../src/Remote/S3Store.php';
require __DIR__ . '/../../src/Database.php';
require __DIR__ . '/../../src/KeyEnvelope.php';
require __DIR__ . '/../../src/Remote/AwsCloud.php';

use GrugletDB\{
    S3Store, S3HttpTransport, S3Signer, KeyEnvelope, AwsCloudConfig, Codec, DistributedControl,
    UnknownCommit, StorageError
};
use function GrugletDB\openDatabase;

function epochArg(string $v): int {
    if (!preg_match('/\A[0-9]+\z/D', $v) || (string) (int) $v !== $v || (int) $v < 1)
        throw new InvalidArgumentException('Invalid epoch');
    return (int) $v;
}

function requiredEnv(string $n): string {
    $v = \GrugletDB\Environment::get($n);
    if ($v === false || $v === '') throw new InvalidArgumentException('Missing ' . $n);
    return $v;
}

try {
    if (PHP_SAPI !== 'cli') exit(1);
    $op = $argv[1] ?? '';
    $args = array_slice($argv, 2);
    $counts = [
        'status' => 0,
        'inventory' => 0,
        'result' => 1,
        'drain' => 0,
        'ack' => 2,
        'pin-reader' => 1,
        'unpin-reader' => 2,
        'fence' => 1
    ];
    if (!isset($counts[$op]) || count($args) !== $counts[$op])
        throw new InvalidArgumentException(
            'Usage: s3-queue.php status|inventory|result TXID|drain|ack TXID REQUEST_OBJECT_ID|pin-reader TOKEN|unpin-reader TOKEN SNAPSHOT_OR_EMPTY|fence TOKEN'
        );
    if (
        in_array(
            $op,
            ['drain', 'ack', 'pin-reader', 'unpin-reader', 'fence'],
            true
        )
            && \GrugletDB\Environment::get('GRUGLETDB_S3_QUEUE_CONFIRM') !== 'yes'
    )
        throw new StorageError('Set GRUGLETDB_S3_QUEUE_CONFIRM=yes for authorized mutations');
    // Never pass key material as an argv value.
    $region = requiredEnv('AWS_REGION');
    $signer = AwsCloudConfig::signer($region);
    $enc = AwsCloudConfig::encryption(
        $signer,
        $region,
        sys_get_temp_dir() . '/grugletdb-remote-key-placeholder-' . bin2hex(random_bytes(16))
    );
    $http = new S3HttpTransport(
        $signer,
        requiredEnv('GRUGLETDB_S3_ENDPOINT'),
        requiredEnv('GRUGLETDB_S3_BUCKET'),
        10,
        \GrugletDB\Environment::get('GRUGLETDB_S3_LOOPBACK_HTTP') === 'yes'
    );
    $s = new S3Store(
        $http,
        requiredEnv('GRUGLETDB_S3_PREFIX'),
        $enc,
        rangePacks: \GrugletDB\Environment::get('GRUGLETDB_S3_RANGE_PACKS') !== 'no');
    $db = openDatabase('lsm-o1', $s, 0);
    switch ($op) {
        case 'fence':
            $out = ['epoch' => $s->acquireFence($args[0])];
            break;
        case 'status':
            $out = $s->control();
            break;
        case 'inventory':
            $out = $db->remoteReachability();
            break;
        case 'result':
            $out = ['receipt' => $s->queueResult($args[0]), 'committed' => $db->committed($args[0])];
            break;
        case 'drain':
            $out = ['resolved' => $s->drainQueue($db->planGroup(...))];
            break;
        case 'ack':
            $s->acknowledge($args[0], $args[1]);
            $out = ['acknowledged' => true];
            break;
        case 'pin-reader':
            $out = ['snapshot' => $s->pinReader($args[0])];
            break;
        case 'unpin-reader':
            $s->unpinReader($args[0], $args[1] === 'EMPTY' ? null : $args[1]);
            $out = ['released' => true];
            break;
    }
    echo json_encode($out, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
} catch (UnknownCommit $e) {
    fwrite(STDERR, 'Outcome unknown. Inspect status and receipt; never retry blindly.' . PHP_EOL);
    exit(3);
} catch (Throwable $e) {
    fwrite(STDERR, 'Operation failed: ' . get_class($e) . ': ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
