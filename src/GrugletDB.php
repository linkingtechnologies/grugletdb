<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Native public bootstrap: the local profile. Persisted protocol labels are unchanged.
// The Remote backends (src/Remote, EXPERIMENTAL, unqualified) are loaded lazily on first use.
require_once __DIR__ . '/Sql.php';
require_once __DIR__ . '/Backup.php';
require_once __DIR__ . '/Integrity.php';
require_once __DIR__ . '/Operations.php';
require_once __DIR__ . '/KeyEnvelope.php';
require_once __DIR__ . '/DomainMigration.php';
require_once __DIR__ . '/GcmBudget.php';

spl_autoload_register(static function (string $class): void {
    static $map = [
        'GrugletDB\AwsApi' => 'AwsCloud', 'GrugletDB\AwsSts' => 'AwsCloud',
        'GrugletDB\AwsKmsMasterKeyProvider' => 'AwsCloud', 'GrugletDB\AwsCloudConfig' => 'AwsCloud',
        'GrugletDB\DistributedControl' => 'DistributedControl', 'GrugletDB\UnknownBatchCommit' => 'DistributedControl',
        'GrugletDB\DistributedQueue' => 'DistributedQueue', 'GrugletDB\PortableBackup' => 'PortableBackup',
        'GrugletDB\RecoveryWitness' => 'RecoveryWitness', 'GrugletDB\RemoteGarbageCollector' => 'RemoteGarbageCollector',
        'GrugletDB\S3Signer' => 'S3Signer', 'GrugletDB\RefreshingS3Signer' => 'S3Signer',
        'GrugletDB\S3Response' => 'S3Store', 'GrugletDB\S3Transport' => 'S3Store',
        'GrugletDB\S3HttpTransport' => 'S3Store', 'GrugletDB\S3Store' => 'S3Store',
    ];
    if (isset($map[$class])) require_once __DIR__ . '/Remote/' . $map[$class] . '.php';
});
