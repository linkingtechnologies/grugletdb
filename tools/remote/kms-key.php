<?php

declare(strict_types=1);

require_once __DIR__ . '/../../src/Environment.php';

// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__ . '/../../src/Remote/AwsCloud.php';

use GrugletDB\{AwsCloudConfig, KeyEnvelope, StorageError};

try {
    if (PHP_SAPI !== 'cli') exit(1);
    $op = $argv[1] ?? '';
    if (count($argv) !== 2 || !in_array($op, ['create', 'verify'], true))
        throw new StorageError('Usage: kms-key.php create|verify (configuration via environment)');
    $region = \GrugletDB\Environment::get('AWS_REGION');
    $path = \GrugletDB\Environment::get('GRUGLETDB_KMS_WRAPPED_FILE');
    if (!$region || !$path) throw new StorageError('AWS_REGION and GRUGLETDB_KMS_WRAPPED_FILE required');
    foreach (['GRUGLETDB_KEY_FILE', 'GRUGLETDB_KEY_ENVELOPE', 'GRUGLETDB_KEK_FILE', 'GRUGLETDB_GCM_BUDGET'] as $n)
        if (\GrugletDB\Environment::get($n) !== false) throw new StorageError('Conflicting local key configuration');
    $signer = AwsCloudConfig::signer($region);
    $kms = AwsCloudConfig::kms($signer, $region);
    $context = AwsCloudConfig::context();
    if ($op === 'create') {
        if (\GrugletDB\Environment::get('GRUGLETDB_KMS_CREATE_CONFIRM') !== 'yes')
            throw new StorageError('Explicit KMS key envelope creation confirmation required');
        if (file_exists($path) || is_link($path)) throw new StorageError('Envelope already exists');
        KeyEnvelope::createExternalFile($path, $kms->generateWrappedMaster($context));
    } else {
        KeyEnvelope::fromExternal(
            $kms,
            KeyEnvelope::readExternalFile(
                $path,
                sys_get_temp_dir() . '/grugletdb-kms-verify-' . bin2hex(random_bytes(16))
            ),
            $context
        );
    }
    echo json_encode(['result' => 'PASS', 'operation' => $op, 'plaintext_exported' => false]) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(
        STDERR,
        'KMS key operation failed: ' . get_class($e)
            . '. Verify configuration, permissions and file state before retrying.' . PHP_EOL
    );
    exit(1);
}
