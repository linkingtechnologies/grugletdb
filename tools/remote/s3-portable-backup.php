<?php

declare(strict_types=1);

// SPDX-License-Identifier: LGPL-3.0-only
require_once __DIR__ . '/../../src/Remote/Remote.php';

use GrugletDB\{
    Environment, AwsCloudConfig, S3HttpTransport, S3Store, LocalStore, KeyEnvelope, PortableBackup, StorageError,
    UnknownCommit, Codec
};

function need(string $n): string {
    $v = Environment::get($n);
    if ($v === false || $v === '') throw new StorageError('Missing ' . $n);
    return $v;
}

function positive(string $v): int {
    if ((string) (int) $v !== $v || (int) $v < 1) throw new StorageError('Expected positive integer');
    return (int) $v;
}

function localArchive(string $path, bool $fresh): LocalStore {
    if ($fresh) {
        if (file_exists($path) && (!is_dir($path) || (new FilesystemIterator($path))->valid()))
            throw new StorageError('Archive directory must be new or empty');
    } elseif (!is_file($path . '/HEAD')) throw new StorageError('Archive HEAD missing');
    return new LocalStore($path, encryption: KeyEnvelope::fromEnvironment($path, 'GRUGLETDB_ARCHIVE_'));
}

try {
    $op = $argv[1] ?? '';
    $n = count($argv);
    $valid = match ($op) {
        'verify' => $n === 3,
        'capture' => $n === 4 || $n === 5,
        'init-destination' => $n === 2,
        'restore',
        'reconcile' => $n === 4,
        default => false
    };
    if (PHP_SAPI !== 'cli' || !$valid)
        throw new StorageError(
            'Usage: capture ARCHIVE EPOCH [RETAIN] | verify ARCHIVE | init-destination | restore ARCHIVE CATALOG | reconcile ARCHIVE CATALOG'
        );
    if ($op === 'verify') {
        $out = (new PortableBackup(localArchive($argv[2], false)))->verify();
    } else {
        if (
            in_array($op, ['capture', 'init-destination', 'restore'], true)
                && Environment::get('GRUGLETDB_S3_PORTABLE_OFFLINE_CONFIRM') !== 'yes'
        )
            throw new StorageError('External exclusive maintenance required');
        $version = need('GRUGLETDB_S3_PORTABLE_VERSION');
        if (!in_array($version, ['8', '9'], true)) throw new StorageError('Only v8 and v9 supported');
        $region = need('AWS_REGION');
        $signer = AwsCloudConfig::signer($region);
        $prefix = need('GRUGLETDB_S3_PREFIX');
        $enc = AwsCloudConfig::encryption(
            $signer,
            $region,
            sys_get_temp_dir() . '/grugletdb-portable-key-placeholder-' . bin2hex(random_bytes(16))
        );
        $http = new S3HttpTransport(
            $signer,
            need('GRUGLETDB_S3_ENDPOINT'),
            need('GRUGLETDB_S3_BUCKET'),
            10,
            Environment::get('GRUGLETDB_S3_LOOPBACK_HTTP') === 'yes'
        );
        if (
            $op === 'init-destination'
                && (
                    $http->request('GET', $prefix . '/STORAGE_MODE')->status !== 404
                        || $http->request('GET', $prefix . '/HEAD')->status !== 404
                )
        )
            throw new StorageError('Destination prefix already initialized');
        $s = new S3Store(
            $http,
            $prefix,
            $enc,
            create: $op === 'init-destination',
            rangePacks: Environment::get('GRUGLETDB_S3_RANGE_PACKS') !== 'no');
        if ($op === 'init-destination') {
            $out = ['initialized' => $s->head() === null, 'external_isolation_required' => true];
        } else {
            $repo = new PortableBackup(localArchive($argv[2], $op === 'capture'));
            if ($op === 'capture')
                $out = $repo->capture(
                    GrugletDB\openDatabase('lsm-o1', $s, 0),
                    positive($argv[3]),
                    need('GRUGLETDB_S3_GC_TOKEN'),
                    isset($argv[4]) ? positive($argv[4]) : null
                );
            else {
                Codec::checkId($argv[3]);
                $out = $op === 'restore' ? $repo->restore($s, $argv[3], true) : $repo->reconcile($s, $argv[3]);
            }
        }
    }
    echo json_encode($out, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (UnknownCommit $e) {
    fwrite(STDERR, "Publication outcome unknown. Keep prefix isolated; reconcile, never blindly retry.\n");
    exit(3);
} catch (Throwable $e) {
    fwrite(
        STDERR,
        'Portable backup stopped: ' . get_class($e) . ': ' . $e->getMessage()
            . "\nKeep external isolation and any source barrier; do not reuse an uncertain destination prefix.\n"
    );
    exit(1);
}
