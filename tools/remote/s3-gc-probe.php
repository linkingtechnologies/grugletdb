<?php

declare(strict_types=1);

// SPDX-License-Identifier: LGPL-3.0-only
// Disposable namespace probe. Never targets a configured database prefix.
require_once __DIR__ . '/../../src/Remote/Remote.php';

use GrugletDB\{Environment, AwsCloudConfig, S3HttpTransport, StorageError};

function probeEnv(string $n): string {
    $v = Environment::get($n);
    if ($v === false || $v === '') throw new StorageError('Missing ' . $n);
    return $v;
}

try {
    if (PHP_SAPI !== 'cli' || count($argv) !== 1 || Environment::get('GRUGLETDB_S3_GC_PROBE_CONFIRM') !== 'yes')
        throw new StorageError('Explicit disposable namespace authorization required');
    $root = probeEnv('GRUGLETDB_S3_GC_PROBE_ROOT');
    if (!preg_match('/\A[A-Za-z0-9_-]+(?:\/[A-Za-z0-9_-]+)*\z/D', $root)) throw new StorageError('Invalid probe root');
    $region = probeEnv('AWS_REGION');
    $h = new S3HttpTransport(
        AwsCloudConfig::signer($region),
        probeEnv('GRUGLETDB_S3_ENDPOINT'),
        probeEnv('GRUGLETDB_S3_BUCKET'),
        10,
        Environment::get('GRUGLETDB_S3_LOOPBACK_HTTP') === 'yes'
    );
    $data = random_bytes(32);
    $key = $root . '/gc-probe-' . bin2hex(random_bytes(16)) . '/objects/' . hash('sha256', $data);
    if ($h->request('PUT', $key, ['if-none-match' => '*'], $data)->status !== 200)
        throw new StorageError('Probe creation failed');
    $r = $h->request('GET', $key);
    if ($r->status !== 200 || $r->body !== $data) throw new StorageError('Probe GET failed');
    $tag = $r->etag();
    $wrong = '"' . bin2hex(random_bytes(32)) . '"';
    if ($tag === $wrong) throw new StorageError('Unexpected ETag collision');
    if ($h->conditionalObjectDelete($key, $wrong)->status !== 412)
        throw new StorageError('Endpoint does not enforce specific If-Match on DELETE');
    $r = $h->request('GET', $key);
    if ($r->status !== 200 || $r->etag() !== $tag || $r->body !== $data)
        throw new StorageError('Wrong ETag changed probe object');
    if ($h->conditionalObjectDelete($key, $tag)->status !== 204 || $h->request('GET', $key)->status !== 404)
        throw new StorageError('Conditional delete or visibility failed');
    echo json_encode(
        ['status' => 'PASS_CONDITIONAL_DELETE_PROBE', 'probe_key' => $key, 'physical_reclaim_verified' => false],
        JSON_THROW_ON_ERROR
    ) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(
        STDERR,
        'Probe failed: ' . $e->getMessage()
            . "\nInspect the disposable probe namespace; never enable GC based on a failed probe.\n"
    );
    exit(1);
}
