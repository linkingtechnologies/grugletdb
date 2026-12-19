<?php

declare(strict_types=1);

// SPDX-License-Identifier: LGPL-3.0-only
// Experimental generation-aware GC; dedicated disposable prefixes only.
require_once __DIR__ . '/../../src/Remote/Remote.php';

use GrugletDB\{
    Environment, AwsCloudConfig, S3HttpTransport, S3Store, RemoteGarbageCollector, StorageError, Codec,
    DistributedControl
};

function need(string $name): string {
    $v = Environment::get($name);
    if ($v === false || $v === '') throw new StorageError('Missing ' . $name);
    return $v;
}

function readInput(string $file): array {
    if (!is_file($file) || filesize($file) > 8388608) throw new StorageError('Missing or oversized input');
    $raw = file_get_contents($file, false, null, 0, 8388609);
    if ($raw === false || strlen($raw) > 8388608) throw new StorageError('Invalid input');
    return Codec::decode($raw);
}

function epoch(string $v): int {
    $n = (int) $v;
    if ($n < 1 || (string) $n !== $v) throw new StorageError('Invalid epoch');
    return $n;
}

try {
    $op = $argv[1] ?? '';
    $argcExpected = [
        'status' => 2,
        'acquire' => 2,
        'plan' => 4,
        'prepare' => 5,
        'sweep' => 5,
        'finish' => 4,
        'release' => 3
    ];
    if (PHP_SAPI !== 'cli' || !isset($argcExpected[$op]) || count($argv) !== $argcExpected[$op])
        throw new StorageError(
            'Usage: status | acquire | plan EPOCH INVENTORY | prepare EPOCH PLAN DIGEST | sweep EPOCH DIGEST ID | finish EPOCH DIGEST | release EPOCH'
        );
    if (!in_array($op, ['status', 'plan'], true) && Environment::get('GRUGLETDB_S3_GC_V9_CONFIRM') !== 'yes')
        throw new StorageError('Explicit experimental GC confirmation required');
    if (
        in_array($op, ['prepare', 'sweep', 'finish'], true)
            && (
                Environment::get('GRUGLETDB_S3_GC_CONDITIONAL_DELETE_QUALIFIED') !== 'yes'
                    || Environment::get('GRUGLETDB_S3_GC_V9_PROTOCOL_CLIENTS_ONLY') !== 'yes'
            )
    )
        throw new StorageError('Conditional DELETE qualification and exclusion of bypass clients required');
    $region = need('AWS_REGION');
    $signer = AwsCloudConfig::signer($region);
    $enc = AwsCloudConfig::encryption(
        $signer,
        $region,
        sys_get_temp_dir() . '/grugletdb-remote-key-placeholder-' . bin2hex(random_bytes(16))
    );
    $http = new S3HttpTransport(
        $signer,
        need('GRUGLETDB_S3_ENDPOINT'),
        need('GRUGLETDB_S3_BUCKET'),
        10,
        Environment::get('GRUGLETDB_S3_LOOPBACK_HTTP') === 'yes'
    );
    $s = new S3Store(
        $http,
        need('GRUGLETDB_S3_PREFIX'),
        $enc,
        rangePacks: Environment::get('GRUGLETDB_S3_RANGE_PACKS') !== 'no');
    if ($op === 'status') {
        $c = $s->control();
        $t = Environment::get('GRUGLETDB_S3_GC_TOKEN');
        $r = [
            'format' => $c['format'],
            'epoch' => $c['epoch'],
            'revision' => $c['revision'],
            'barrier_held' => $c['gc_barrier'] !== null,
            'matches_supplied_token' => is_string($t) && $c['gc_barrier'] === $t,
            'writers' => count($c['writers']),
            'readers' => count($c['readers']),
            'queue' => count($c['queue']),
            'receipts' => count($c['receipts']),
            'object_generation' => $c['object_generation'],
            'active_intent_capacity' => DistributedControl::MAX_GC_TARGETS,
            'intent_epoch' => $c['gc_intent']['epoch'] ?? null,
            'intent_matches_supplied_token' => is_string($t) && ($c['gc_intent']['token'] ?? null) === $t,
            'intent_digest' => $c['gc_intent']['digest'] ?? null,
            'intent_targets' => array_keys($c['gc_intent']['targets'] ?? [])
        ];
    } else {
        $t = need('GRUGLETDB_S3_GC_TOKEN');
        $e = $op === 'acquire' ? 0 : epoch($argv[2]);
        switch ($op) {
            case 'acquire':
                $r = ['epoch' => $s->acquireGcBarrier($t)];
                break;
            case 'plan':
                $r = RemoteGarbageCollector::plan(
                    GrugletDB\openDatabase('lsm-o1', $s, 0),
                    readInput($argv[3]),
                    $e,
                    $t
                );
                break;
            case 'prepare':
                $r = $s->beginGcIntent(readInput($argv[3]), $e, $t, $argv[4]);
                break;
            case 'sweep':
                $r = ['outcome' => $s->sweepGcTarget($e, $t, $argv[3], $argv[4])];
                break;
            case 'finish':
                $s->finishGcIntent($e, $t, $argv[3]);
                $r = ['intent_cleared' => true, 'barrier_retained' => false];
                break;
            case 'release':
                $s->releaseGcBarrier($e, $t);
                $r = ['barrier_held' => false];
                break;
        }
    }
    echo json_encode($r, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(
        STDERR,
        'GC stopped: ' . get_class($e) . ': ' . $e->getMessage()
            . "\nInspect status; do not blindly retry, reset object generation, or reuse the prefix.\n"
    );
    exit(1);
}
