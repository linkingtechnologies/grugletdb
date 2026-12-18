# M12.3 — Disposable object-storage qualification lab

**Experimental alpha only. Synthetic disposable data only. Do not run these destructive tests against any production bucket, existing database prefix or shared application credentials.** No infrastructure was provisioned during M12.3; Terraform provider, Docker, real TLS, IAM, STS and KMS remain unqualified. The engine is unchanged from alpha.23.

## 1. AWS S3 lab

Prerequisites: a dedicated AWS test account, approved spending and IAM review; Terraform 1.5+ with AWS provider 6.x; Linux/PHP 8.3+ 64-bit with OpenSSL and a valid system trust store; Python 3; securely obtained short-lived AWS credentials. Use only a newly created **general-purpose, unversioned** bucket. The example uses SSE-S3 at rest and a separate symmetric customer-managed KMS key for GrugletDB's optional client-side envelope encryption, not SSE-KMS. Both AWS charges and key deletion waiting periods apply.

```sh
cd experimental/tools/s3-lab/terraform
terraform init
terraform validate
terraform plan -var='account_id=YOUR_12_DIGIT_LAB_ACCOUNT' \
  -var='bucket_name=grugletdb-m123-YOUR-UNIQUE-SUFFIX' -out=lab.tfplan
# Inspect the actual target account, region, resource plan, policy, and cost first.
terraform apply lab.tfplan
terraform output -json
```

Replace placeholders (the bucket name must be lowercase). Terraform pins the AWS account, blocks public access, uses bucket-owner-enforced ownership, SSE-S3, and a TLS-only bucket policy. It creates a **managed policy but does not attach it**. Have the administrator review and attach it only to a new disposable role whose trust policy and remaining privileges are independently reviewed. `s3:GetObject`, `s3:PutObject` and `s3:DeleteObject` are scoped to `qualification/*`; ListBucket is deliberately allowed on the dedicated bucket so that a missing key can return 404 rather than 403. KMS permission is restricted to the generated key and `grugletdb-domain` context matching `qualification/*`. The role needs no IAM mutation, bucket mutation or version deletion permissions. The policy does not prove that the role has no additional permissions and does not enforce conditional headers for arbitrary clients. Test policy separately before deployment. `force_destroy=false`; no lifecycle expiration is configured. Do not enable lifecycle rules over a live database prefix.

Return to the source root, obtain explicit test-role credentials (do not commit or print them), and set:

```sh
export AWS_REGION=eu-west-1
export GRUGLETDB_S3_ENDPOINT=https://s3.eu-west-1.amazonaws.com
export GRUGLETDB_S3_BUCKET=grugletdb-m123-your-unique-suffix
export GRUGLETDB_S3_TEST_ROOT=qualification
export GRUGLETDB_M123_CONFIRM=disposable-synthetic-only
unset GRUGLETDB_S3_LOOPBACK_HTTP
umask 077
python3 experimental/tests/s3_qualify.py --backend aws --workers 4 --ops 25 \
  --timeout 900 --output /tmp/m123-aws-v9.json
```

Use a new report file for each run. Each execution creates a random `qualification/m123-<24 hex>/` prefix. With the example parameters the v9 parallel workload confirms 200 inserts (four workers, 25 each, in two modes), plus the small GC/restore/recovery fixtures. Unknown commits are not retried. The suite deliberately deletes synthetic probe objects and GC-selected orphans, but performs **no bulk deletion, no prefix cleanup, no modification of existing database prefixes**. Recovery is authorized only for this isolated fixture: it kills a process after it has synchronously registered a pending request and reached its ready barrier. No external process may access the test prefix. A failed run leaves the remote prefix in quarantine; do not retry an uncertain operation or reuse that prefix. Temporary archive and intent files are deleted locally after the run; this is a qualification fixture, not a recovery utility. Preserve the private report; use administrative runbooks for inspection and obtain approval for teardown.

The first probe requires specific ETag DELETE semantics: stale tag must return 412 and preserve the object; correct tag must return 204 and subsequent GET 404. Any mismatch fails the run **before** v9 GC tests. The probe also exercises conditional create/replace. AWS documents conditional PUT and DELETE support; MinIO must be empirically tested with the exact installed version. A versioned bucket may leave previous versions behind even when GET returns 404; this harness does not certify physical reclamation or versioning semantics.

Additional independent conditional-write races and direct/queued SQL tests (legacy v4 path):

```sh
export GRUGLETDB_S3_SMOKE_CONFIRM=yes
python3 experimental/tests/provider_qualify.py --workers 4 --ops 25 --timeout 900 \
  --output /tmp/m123-aws-conditional-races.json
```

## 2. MinIO lab (separate service, not an AWS emulator)

Use a disposable Linux host with Docker Compose, a reviewed MinIO image that you are entitled to use, an immutable image digest, and a TLS certificate whose subject matches the endpoint. Keep cert/private key and credential environment file outside the repository. The compose example binds API and console to loopback only; an SSH tunnel or an independently secured network design is needed for remote clients. Do not expose the MinIO root account or console to an untrusted network. Create a new non-root test user/policy restricted to the dedicated test bucket and prefix, using the supported administrative interface for the deployed version. The root credentials are only for bootstrap, not the qualification client.

```sh
export MINIO_IMAGE='your-reviewed-registry/image@sha256:REPLACE_WITH_64_HEX_DIGEST'
export MINIO_PRIVATE_ENV=/secure/minio/m123.env
export MINIO_CERT_DIR=/secure/minio/certs
export GRUGLETDB_M123_CONFIRM=disposable-synthetic-only
sh experimental/tools/s3-lab/minio-start.sh
```

The private env file supplies `MINIO_ROOT_USER` and `MINIO_ROOT_PASSWORD` securely; cert directory has `public.crt` and `private.key`. The script rejects unpinned images and missing files. Configure a CA trusted by the PHP runtime; never disable TLS verification. The example expects a reviewed image supporting the supplied server command; verify the exact version and record its digest before qualifying. Nothing is downloaded or deployed automatically here.

Create `grugletdb-m123-minio` as a dedicated unversioned bucket. Supply the limited user's credentials via `AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY`, remove AWS session token and AWS role/KMS configuration (including legacy aliases); set the actual configured signing region. Use the certificate's hostname resolving to the loopback binding (or independently configured secure endpoint).

```sh
export AWS_REGION=us-east-1
export GRUGLETDB_S3_ENDPOINT=https://localhost:9000
export GRUGLETDB_S3_BUCKET=grugletdb-m123-minio
export GRUGLETDB_S3_TEST_ROOT=qualification
export GRUGLETDB_M123_CONFIRM=disposable-synthetic-only
unset AWS_SESSION_TOKEN GRUGLETDB_S3_LOOPBACK_HTTP
python3 experimental/tests/s3_qualify.py --backend minio --workers 4 --ops 25 \
  --timeout 900 --output /tmp/m123-minio-v9.json
```

Run the M11.6 concurrent qualification separately as for AWS (with the MinIO configuration and its own output file). If MinIO does not support ETag-specific DELETE, do not enable GC. Do not use the AWS KMS/STS smoke commands against MinIO. No MinIO release or license compatibility is asserted; the image is not bundled.

## 3. AWS KMS and STS: separate gate

Use the Terraform KMS key ARN and the AWS configuration above. For a real KMS envelope smoke using the existing v4 engine test:

```sh
export GRUGLETDB_KMS_KEY_ARN='ARN_FROM_TERRAFORM'
export GRUGLETDB_S3_SMOKE_CONFIRM=yes
export GRUGLETDB_S3_SMOKE_KMS=yes
export GRUGLETDB_S3_SMOKE_QUEUE=yes
export GRUGLETDB_S3_TEST_LOCAL_DIR=$(mktemp -d)
php -n experimental/bin/s3-smoke.php
```

This invokes GenerateDataKeyWithoutPlaintext and Decrypt; it is **not** a v9 KMS restore qualification. The v9 runner uses deterministic synthetic AES-256-GCM keys to coordinate independent processes; never use those keys for real data. For persisted KMS envelope tests, see CLOUD_QUALIFICATION.md; use a unique test context under `qualification/`. Test STS separately with the reviewed `GRUGLETDB_AWS_ROLE_ARN`, optional external ID and authorized base credentials. Native runtime credential renewal is not the complete SDK chain. Test expiry, network faults, permissions, KMS v9 restore and cross-host key management separately. Neither the KMS key nor plaintext key material is included in reports.

## 4. Evidence and release gates

- `PASS_LOOPBACK_CONTROL`: simulator only. `PASS_DECLARED_ENDPOINT_SINGLE_HOST_SELECTED`: selected endpoint functions passed with independent local processes; the provider identity and configuration are declared by the operator, not attested by the runner. `FAIL`: qualification failed; do not reinterpret a partial report as a pass.
- Record bucket ARN/account/region or MinIO exact version/image digest, TLS certificate configuration, test policy and PHP version, plus elapsed time and storage/request costs. Keep credentials, tokens and plans out of public evidence. Preserve reports of failed runs. Verify external exclusion separately. The runner does not prove cross-host identity, actual packet loss, long-term durability, or physical reclamation.
- Local regression found one intermittent failure of the strict post-workload requirement that queue/receipts/reader/writer registrations be fully drained, although acknowledged rows and checkpoint checks had succeeded. Three repetitions passed; root cause of the one failing run was not captured. The engine has bounded best-effort pin and receipt cleanup. Treat this as an operational gate: test longer workloads, inspect `s3-lifecycle.php status` and inventory, reconcile and explicitly acknowledge terminal receipts, and do not clear live registrations based on time alone. No automatic recovery or hidden retries were added.
- The current phase still requires mark/prepare under an exclusive barrier. Work during an intent and independent writer/reader held across finish are tested; the exact ordering of DELETE vs commit at the service is not forced by the real endpoint test. The loopback fault suite M11.7f can force a delayed response, but real network partition/reconnect and 24–72 h endurance remain M12.4 gates.
- Teardown is a separately approved administrative action after all clients are stopped and all intended evidence has been retained. Empty only the dedicated test bucket, review Terraform destroy plan, detach the test policy, destroy the lab, and verify scheduled KMS key deletion. Never run a broad recursive delete against an existing application bucket. No automatic teardown or deletion of MinIO volumes is provided.

Reference AWS docs: https://docs.aws.amazon.com/AmazonS3/latest/userguide/conditional-writes.html ; https://docs.aws.amazon.com/AmazonS3/latest/userguide/conditional-deletes.html ; https://docs.aws.amazon.com/AmazonS3/latest/userguide/conditional-delete-enforce.html .
