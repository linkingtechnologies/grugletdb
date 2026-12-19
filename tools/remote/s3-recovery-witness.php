<?php

declare(strict_types=1);

// SPDX-License-Identifier: LGPL-3.0-only
require_once __DIR__ . '/../../src/Remote/Remote.php';
require_once __DIR__ . '/../../src/Remote/RecoveryWitness.php';

use GrugletDB\{Environment, AwsCloudConfig, S3HttpTransport, S3Store, StorageError, Codec, RecoveryWitness};

function witnessEnv(string $name): string {
    $v = Environment::get($name);
    if ($v === false || $v === '') throw new StorageError('Missing ' . $name);
    return $v;
}

try {
    $op = $argv[1] ?? '';
    if (PHP_SAPI !== 'cli' || !(($op === 'capture' && count($argv) === 2) || ($op === 'verify' && count($argv) === 4)))
        throw new StorageError('Usage: capture | verify WITNESS APPROVED_SHA256');
    if (Environment::get('GRUGLETDB_S3_WITNESS_EXTERNAL_QUIESCENCE') !== 'yes')
        throw new StorageError('External exclusion required');
    $w = null;
    if ($op === 'verify') {
        Codec::checkId($argv[3]);
        if (!is_file($argv[2])) throw new StorageError('Missing witness file');
        $raw = file_get_contents($argv[2], false, null, 0, 8193);
        if ($raw === false || strlen($raw) > 8192 || !hash_equals($argv[3], Codec::id($raw)))
            throw new StorageError('Invalid witness bytes or approval digest');
        $w = Codec::decode($raw);
        if (Codec::encode($w) !== $raw) throw new StorageError('Noncanonical witness');
    }
    $v = witnessEnv('GRUGLETDB_S3_WITNESS_VERSION');
    if (!in_array($v, ['6', '7', '8', '9'], true)) throw new StorageError('Only v6-v9 supported');
    $region = witnessEnv('AWS_REGION');
    $signer = AwsCloudConfig::signer($region);
    $enc = AwsCloudConfig::encryption(
        $signer,
        $region,
        sys_get_temp_dir() . '/grugletdb-witness-key-placeholder-' . bin2hex(random_bytes(16))
    );
    $http = new S3HttpTransport(
        $signer,
        witnessEnv('GRUGLETDB_S3_ENDPOINT'),
        witnessEnv('GRUGLETDB_S3_BUCKET'),
        10,
        Environment::get('GRUGLETDB_S3_LOOPBACK_HTTP') === 'yes'
    );
    $s = new S3Store(
        $http,
        witnessEnv('GRUGLETDB_S3_PREFIX'),
        $enc,
        rangePacks: Environment::get('GRUGLETDB_S3_RANGE_PACKS') !== 'no');
    $db = GrugletDB\openDatabase('lsm-o1', $s, 0);
    // Capture bytes have no trailing newline so sha256sum matches the API digest.
    echo Codec::encode(
        $op === 'capture' ? RecoveryWitness::capture($db, true) : RecoveryWitness::verify($db, $w, $argv[3], true)
    );
} catch (Throwable $e) {
    fwrite(
        STDERR,
        'Witness operation stopped: ' . get_class($e) . ': ' . $e->getMessage()
            . "\nKeep external exclusion; no retry or cutover authorized.\n"
    );
    exit(1);
}
