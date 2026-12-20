<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
// PHP side of awscloud_cross.py. Endpoints come from GRUGLETDB_M72_AWS_ENDPOINT and GRUGLETDB_M72_S3_ENDPOINT.
// Usage: awscloud_php.php sts | kms-generate | kms-unwrap <blobfile> | kms-sql-read <prefix> <blobfile>
//        | resign <requestfile> | reach <prefix> <keyfile|->
require __DIR__ . '/../../src/Sql.php';
require __DIR__ . '/../../src/Remote/AwsCloud.php';
require __DIR__ . '/../../src/Remote/S3Store.php';
use GrugletDB\{AwsApi, AwsSts, AwsKmsMasterKeyProvider, S3Signer, S3Store, S3HttpTransport, KeyEnvelope, Aes256Gcm};
use function GrugletDB\{openSql, openDatabase};

$region = 'us-east-1';
$role = 'arn:aws:iam::123456789012:role/test/GrugletDB';
$arn = 'arn:aws:kms:us-east-1:123456789012:key/12345678-1234-1234-1234-123456789abc';
$endpoint = getenv('GRUGLETDB_M72_AWS_ENDPOINT');
$base = new S3Signer('TESTBASEACCESS1234567', 'base-secret-test-only', 'base-test-token', $region);
$action = $argv[1];

function roleSigner(S3Signer $base, string $endpoint, string $role): S3Signer {
    return (new AwsSts(new AwsApi($base, 'us-east-1', 'sts', $endpoint)))->assumeRole($role, 'grugletdb-test', 900, 'test:external')['signer'];
}

if ($action === 'resign') {
    // Recompute the Authorization header PHP's S3Signer gives for a request captured from the other runtime.
    $r = json_decode(file_get_contents($argv[2]), true);
    $headers = $r['headers'];
    unset($headers['authorization'], $headers['x-amz-date'], $headers['x-amz-content-sha256'], $headers['x-amz-security-token']);
    $creds = $r['service'] === 'sts' ? $base : new S3Signer('ASIAEXAMPLE0123456789', str_repeat('A', 40), 'test-session-role', $region);
    $signed = $creds->signRequest('POST', '/', '', $headers, hash('sha256', base64_decode($r['body'])), (int) $r['timestamp'], $r['service']);
    echo $signed['authorization'], "\n";
    exit;
}
if ($action === 'sts') {
    roleSigner($base, $endpoint, $role);
    echo "ok\n";
    exit;
}
$signer = roleSigner($base, $endpoint, $role);
$kms = new AwsKmsMasterKeyProvider(new AwsApi($signer, $region, 'kms', $endpoint), $arn);
$ctx = ['grugletdb-domain' => 'unit', 'purpose' => 'test'];
if ($action === 'kms-generate') {
    echo base64_encode($kms->generateWrappedMaster($ctx)), "\n";
} elseif ($action === 'kms-unwrap') {
    echo bin2hex($kms->unwrapMaster(base64_decode(trim(file_get_contents($argv[2])), true), $ctx)), "\n";
} elseif ($action === 'kms-sql-read' || $action === 'reach') {
    if ($action === 'kms-sql-read') {
        $enc = KeyEnvelope::fromExternal($kms, base64_decode(trim(file_get_contents($argv[3])), true), $ctx);
        $prefix = $argv[2];
    } else {
        $prefix = $argv[2];
        $enc = $argv[3] === '-' ? null : Aes256Gcm::fromKeyFile($argv[3]);
    }
    $http = new S3HttpTransport($signer, getenv('GRUGLETDB_M72_S3_ENDPOINT'), 'test-bucket', 10, true);
    $s = new S3Store($http, $prefix, $enc, rangePacks: $action === 'kms-sql-read');
    if ($action === 'reach') {
        echo json_encode(openDatabase('lsm-o1', $s, 0)->remoteReachability()), "\n";
    } else {
        echo json_encode(openSql($s, 'lsm-o1', 0)->query('SELECT id, v FROM t ORDER BY id')->rows), "\n";
    }
} else {
    throw new RuntimeException('unknown action');
}
