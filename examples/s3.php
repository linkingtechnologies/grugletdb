<?php

declare(strict_types=1);

// Experimental. Use only a dedicated test bucket/prefix, never a production database.
require __DIR__ . '/../src/Remote/Remote.php';

use GrugletDB\{S3Signer, S3HttpTransport, S3Store, Aes256Gcm, UnknownCommit};

function required(string $name): string {
    $value = getenv($name);
    if ($value === false || $value === '') throw new RuntimeException('Missing ' . $name);
    return $value;
}

$region = required('AWS_REGION');

$token = getenv('AWS_SESSION_TOKEN') ?: null;

$signer = new S3Signer(required('AWS_ACCESS_KEY_ID'), required('AWS_SECRET_ACCESS_KEY'), $token, $region);

$transport = new S3HttpTransport(
    $signer,
    getenv('GRUGLETDB_S3_ENDPOINT') ?: "https://s3.$region.amazonaws.com",
    required('GRUGLETDB_S3_BUCKET')
);

$keyFile = getenv('GRUGLETDB_KEY_FILE');

$encryption = $keyFile ? Aes256Gcm::fromKeyFile($keyFile) : null;

$store = new S3Store(
    $transport,
    required('GRUGLETDB_S3_PREFIX'),
    $encryption,
    create: getenv('GRUGLETDB_S3_CREATE') === '1'
);

$db = GrugletDB\openSql($store, 'lsm-o1', 0); // maintenance must be explicitly scheduled

try {
    $db->execute('CREATE TABLE IF NOT EXISTS sample(id INTEGER PRIMARY KEY, label TEXT)');
    print_r($db->query('SELECT * FROM sample')->fetchAll());
} catch (UnknownCommit $e) {
    fwrite(STDERR, "Unknown transaction outcome; reconcile ID " . $e->transactionId . " before retrying.\n");
    exit(2);
}
