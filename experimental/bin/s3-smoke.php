<?php

declare(strict_types=1);

require_once __DIR__ . '/../../src/Environment.php';

// SPDX-License-Identifier: LGPL-3.0-only
// Integration probe for an explicitly authorized disposable S3-compatible bucket (protocol v9).
// Does not delete anything. Every execution creates an isolated random prefix.
require __DIR__ . '/../src/S3Store.php';
require __DIR__ . '/../../src/Integrity.php';
require __DIR__ . '/../src/AwsCloud.php';

use GrugletDB\{Aes256Gcm, Conflict, Integrity, S3HttpTransport, AwsCloudConfig, KeyEnvelope, S3Store};
use function GrugletDB\{openDatabase, openSql};

function need(string $name): string {
    $v = \GrugletDB\Environment::get($name);
    if ($v === false || $v === '') throw new InvalidArgumentException('Missing ' . $name);
    return $v;
}

function ck(bool $b, string $label): void {
    if (!$b) throw new RuntimeException($label);
}

if (PHP_SAPI !== 'cli') exit(1);

if (\GrugletDB\Environment::get('GRUGLETDB_S3_SMOKE_CONFIRM') !== 'yes') {
    fwrite(
        STDERR,
        "Refusing writes. Set GRUGLETDB_S3_SMOKE_CONFIRM=yes only for a dedicated test bucket. No cleanup is performed.\n"
    );
    exit(2);
}

$prefix = null;

try {
    $endpoint = need('GRUGLETDB_S3_ENDPOINT');
    $bucket = need('GRUGLETDB_S3_BUCKET');
    $region = need('AWS_REGION');
    $root = need('GRUGLETDB_S3_TEST_ROOT');
    if (!preg_match('/\A[A-Za-z0-9_-]+(?:\/[A-Za-z0-9_-]+)*\z/D', $root))
        throw new InvalidArgumentException('Invalid test root');
    $prefix = $root . '/smoke-' . bin2hex(random_bytes(12));
    $signer = AwsCloudConfig::signer($region);
    $http = new S3HttpTransport(
        $signer,
        $endpoint,
        $bucket,
        10,
        \GrugletDB\Environment::get('GRUGLETDB_S3_LOOPBACK_HTTP') === 'yes'
    );
    // The test prefix and payload are synthetic. Publish the cleanup location, no credentials.
    echo json_encode([
        'test_prefix' => $prefix,
        'warning' => 'Test objects are retained; do not clean up until all test clients have exited'
    ]) . PHP_EOL;
    $probe = $prefix . '/conditional-probe';
    $a = $http->request('PUT', $probe, ['if-none-match' => '*'], 'a');
    ck($a->status === 200, 'Conditional create');
    ck(
        $http->request('PUT', $probe, ['if-none-match' => '*'], 'bad')->status === 412,
        'Duplicate conditional create must return 412'
    );
    $r = $http->request('GET', $probe);
    ck($r->status === 200 && $r->body === 'a', 'Read original probe');
    $etag = $r->etag();
    ck($http->request('PUT', $probe, ['if-match' => $etag], 'b')->status === 200, 'Conditional replacement');
    ck($http->request('PUT', $probe, ['if-match' => $etag], 'bad')->status === 412, 'Stale ETag must return 412');
    ck($http->request('GET', $probe)->body === 'b', 'Preserved replacement');
    foreach (['plain', 'encrypted'] as $mode) {
        $enc = null;
        if ($mode === 'encrypted') {
            if (\GrugletDB\Environment::get('GRUGLETDB_S3_SMOKE_KMS') === 'yes') {
                $kms = AwsCloudConfig::kms($signer, $region);
                $context = ['grugletdb-domain' => $prefix . '/synthetic-smoke'];
                $wrapped = $kms->generateWrappedMaster($context);
                $enc = KeyEnvelope::fromExternal($kms, $wrapped, $context);
            } else $enc = new Aes256Gcm(random_bytes(32));
        }
        $p = $prefix . '/' . $mode;
        $s = new S3Store($http, $p, $enc, true, true);
        $db = openSql($s, 'lsm-o1', 0);
        $db->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, v TEXT UNIQUE)');
        $db->execute('BEGIN');
        for ($i = 1; $i <= 500; $i++) $db->execute('INSERT INTO t VALUES(?,?)', [$i, 'v' . $i . str_repeat('x', 100)]);
        $db->execute('COMMIT');
        ck($db->query('SELECT id FROM t WHERE id=?', [200])->rows === [[200]], 'Point read');
        $raw = openDatabase('lsm-o1', $s, 0);
        $other = new S3Store($http, $p, $enc, false, true);
        $otherDb = openDatabase('lsm-o1', $other, 0);
        $a = $raw->begin();
        $b = $otherDb->begin();
        $a->put('a', '1');
        $b->put('b', '2');
        $a->commit();
        $b->commit();
        $a = $raw->begin();
        $b = $otherDb->begin();
        $a->put('same', 'a');
        $b->put('same', 'b');
        $a->commit();
        $conflict = false;
        try {
            $b->commit();
        } catch (Conflict) {
            $conflict = true;
        }
        ck($conflict, 'Concurrent same-key conflict');
        ck(Integrity::check($raw, true)['rows'] === 500, 'Remote integrity');
        echo json_encode([
            'mode' => $mode,
            'result' => 'PASS',
            'rows' => 500,
            'http_cumulative' => $http->metrics
        ]) . PHP_EOL;
    }
    echo "PASS conditional writes, SQL, encrypted ranges, conflict detection, integrity. Synthetic test keys are ephemeral.\n";
} catch (Throwable $e) {
    fwrite(
        STDERR,
        'S3 smoke failed: ' . get_class($e) . '; inspect authorized endpoint, credentials and policy. Test prefix: '
            . ($prefix ?? '(not created)') . "\n"
    );
    exit(1);
}
