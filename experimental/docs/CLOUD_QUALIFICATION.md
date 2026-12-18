# Cloud qualification — M7.2 (experimental)

No AWS or MinIO real endpoint has been exercised in the bundled M7.2 results. Do not use production buckets or KMS keys for these probes. A dedicated disposable general-purpose bucket, a symmetric customer-managed KMS test key, IAM review, billing approval and synthetic data are required. No test creates IAM resources or deletes S3 objects. Results on AWS S3 and MinIO must be recorded separately; MinIO's S3 compatibility does not imply support for AWS STS/KMS APIs.

See [M11.6 concurrent qualification runbook](OBJECT_STORAGE_QUALIFICATION.md) for updated functional gates. AWS S3 may return 403 for a missing object when s3:ListBucket is absent; the engine requires an actual 404 for initialization. Grant suitable ListBucket access on a dedicated test bucket and verify the policy; do not treat 403 as absence.

## 1. Prerequisites and authorization

PHP 8.4.24/Linux was tested locally. OpenSSL and a valid TLS CA trust store are required. Base AWS credentials must already be securely supplied in `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, and optionally `AWS_SESSION_TOKEN`. Do not paste credentials in commands, reports or source control. Use short-lived credentials where possible. If using a role, grant only the needed `sts:AssumeRole` on that role, with the appropriate trust policy; optional external ID as configured by the trust policy. The role needs narrowly scoped `s3:GetObject` and `s3:PutObject` on the test prefix (and any KMS permissions required by bucket policy). The test intentionally needs no `s3:DeleteObject`. The KMS test uses `kms:GenerateDataKeyWithoutPlaintext` and `kms:Decrypt` on the specified key, subject to key policy and encryption-context restrictions. These are permission starting points, not a complete IAM policy. Conditional-write bucket policies must permit the required If-Match/If-None-Match patterns. No lifecycle expiration on live prefixes.

```sh
export AWS_REGION=eu-west-1
export GRUGLETDB_S3_ENDPOINT=https://s3.eu-west-1.amazonaws.com
export GRUGLETDB_S3_BUCKET=your-dedicated-test-bucket
export GRUGLETDB_S3_TEST_ROOT=grugletdb-tests
export GRUGLETDB_S3_TEST_LOCAL_DIR=$(mktemp -d)
export GRUGLETDB_S3_SMOKE_CONFIRM=yes
export GRUGLETDB_S3_SMOKE_QUEUE=yes
# Optional STS role (replace placeholder with authorized role):
# export GRUGLETDB_AWS_ROLE_ARN=arn:aws:iam::123456789012:role/GrugletDBTest
# export GRUGLETDB_AWS_ROLE_SESSION=grugletdb-smoke
php -n experimental/bin/s3-smoke.php
```

This path checks conditional creates/replacements, stale ETags, SQL, range reads, encryption, conflicts, fencing, queue receipts, backup and restore. It reports the generated prefix and HTTP counters. S3-compatible MinIO: use its actual HTTPS endpoint, region and credentials; unset AWS role/KMS options. HTTP is accepted only for an explicitly enabled loopback S3 test. No cross-endpoint redirection is supported. Preserve sanitized reports, endpoint vendor/version, region, PHP version, network latency and bucket configuration, and do not treat simulator results as cloud passes. Retain the output test prefix for authorized cleanup after all clients are stopped. The CLI never cleans up remotely. A normal smoke uses ephemeral encryption keys; those synthetic encrypted test databases are not intended for later use.

## 2. AWS KMS test (AWS only)

With the previous AWS configuration and a dedicated symmetric KMS key ARN (not an alias):

```sh
export GRUGLETDB_KMS_KEY_ARN=arn:aws:kms:eu-west-1:123456789012:key/12345678-1234-1234-1234-123456789abc
export GRUGLETDB_S3_SMOKE_KMS=yes
php -n experimental/bin/s3-smoke.php
```

The encrypted branch now generates a synthetic KMS envelope and unwraps it in memory. The actual new envelope CLI can be exercised separately:

```sh
umask 077
export GRUGLETDB_KMS_WRAPPED_FILE=/secure/grugletdb/test-master.kms
export GRUGLETDB_KMS_DOMAIN=grugletdb-test-domain-01
export GRUGLETDB_KMS_CREATE_CONFIRM=yes
php -n experimental/bin/kms-key.php create
php -n experimental/bin/kms-key.php verify
```

The private parent must already exist and the envelope must not exist. Keep secure backups of the ciphertext blob and the nonsecret key ARN/context configuration. Never create a new blob to open an existing database; doing so creates a different master. The exact context is required for decryption and is not secret (it can appear in CloudTrail). If replacing the file or changing KMS keys is necessary, use a separately verified procedure; this increment does not implement KMS rewrap. Do not combine local key/GCM budget environment settings with KMS settings. Key material is not printed; the master is present in PHP memory on open. Use a unique master per logical database. Same master/context is required for its backups and replicas. GCM usage accounting is not distributed.

### Native PHP integration

```php
require 'experimental/src/AwsCloud.php';
require 'experimental/src/S3Store.php';
require 'src/Sql.php';
$region = 'eu-west-1';
$signer = GrugletDB\AwsCloudConfig::signer($region);
$enc = GrugletDB\AwsCloudConfig::encryption($signer, $region, '/secure/grugletdb/local-data-placeholder');
if ($enc === null) throw new RuntimeException('Encryption required');
$http = new GrugletDB\S3HttpTransport($signer, 'https://s3.eu-west-1.amazonaws.com', 'your-test-bucket');
$store = new GrugletDB\S3Store($http, 'test/customers', $enc, create: true, rangePacks: true, coordination: true, queue: true);
$db = GrugletDB\openSql($store, 'lsm-packed', 0);
```

Production base credentials need a secure renewal mechanism outside the library; this is not the full SDK credential chain. An AssumeRole refresh failure fails closed rather than continuing with a soon-expiring signer. AWS service calls are not automatically retried. KMS is used for key management, not for each block.

## 3. Cutover to a new prefix (not destructive GC)

Cut over to a new empty isolated v9 prefix initialized with the **same master**: take a verified full backup, quiesce all clients (including unregistered readers and backups), drain the queue, reconcile and acknowledge every receipt, then restore with `PortableBackup`. `status` and `inventory` return control information including tokens: keep it private.


## 4. Open acceptance gates

- Real AWS S3 full smoke with temporary role credentials, KMS and all conditional write checks, including independent multi-host tests and a long-duration workload.
- Real MinIO HTTPS smoke with the exact deployed version and conditional write semantics.
- Real cloud credential renewal over expiry and under network faults, IAM least-privilege review, TLS and request billing/latency measurement.
- Distributed online GC protocol, reader/backup protection, safe content-ID reuse and fencing across deletion. No delete permission for the active database.
- M9f.2 24-hour soak, PHP 8.3/8.5 matrix, power-loss and 10M record qualification remain open.
