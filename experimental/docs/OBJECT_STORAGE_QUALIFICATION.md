# M11.6 — Object storage qualification runbook

**Experimental.** Local signed HTTP simulation only has passed. Actual AWS S3 and MinIO qualification is open. Do not use production buckets, keys or application data. No deletion, automatic cleanup, lifecycle expiration, external mutation, or restore of old HEAD versions in active prefixes. Use general-purpose buckets, a trusted TLS endpoint, separate test credentials and billing authorization. Directory buckets/S3 Express, cross-region replicas and eventual-consistency endpoints are not qualified. The mutable control record (v4) resides in HEAD; it is not a second independently committed object.

## Setup

Install PHP 8.3+ (8.4.24 tested here), 64-bit, OpenSSL, trusted CA and Python 3 on Linux. For local simulation only install botocore. On a real endpoint use dedicated credentials securely provisioned in the environment (never log values). MinIO requires a deployed HTTPS endpoint and matching signing region. Unset the loopback override and unused AWS role/KMS variables. Use `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, optional `AWS_SESSION_TOKEN`; see CLOUD_QUALIFICATION.md for optional AWS AssumeRole/KMS. This harness uses a deliberately deterministic synthetic encryption key derived from the isolated prefix, not KMS or production key material.

```sh
export AWS_REGION=eu-west-1
export GRUGLETDB_S3_ENDPOINT=https://s3.eu-west-1.amazonaws.com
export GRUGLETDB_S3_BUCKET=your-dedicated-test-bucket
export GRUGLETDB_S3_TEST_ROOT=grugletdb-qualification
export GRUGLETDB_S3_SMOKE_CONFIRM=yes
unset GRUGLETDB_S3_LOOPBACK_HTTP
python3 experimental/tests/provider_qualify.py --workers 4 --ops 25 --timeout 900 --output /tmp/m116-aws.json
```

Allow s3:GetObject and s3:PutObject for the dedicated test prefix. A missing-key GET must return 404 (AWS S3 may return 403 without s3:ListBucket). Grant appropriately scoped ListBucket on the dedicated disposable bucket as required and verify the actual policy; never treat 403 as absence. No DeleteObject required. Verify bucket ownership, conditional PUT policy, encryption policy, versioning, lack of lifecycle expiration on the test prefix, region and request costs. Avoid granting permissions to production buckets. See https://docs.aws.amazon.com/AmazonS3/latest/API/API_GetObject.html and https://docs.aws.amazon.com/AmazonS3/latest/userguide/conditional-writes.html.

The orchestrator uses a random prefix, four separate databases (direct and queued, plain and encrypted), two conditional write races with a barrier, external process ACK lists and a fresh verification client. On failure it preserves prefix and completed case evidence and stops; an uncertain SQL result is never retried. Reconcile unknown commits with the original transaction identity when available; the test client reports only exception type and does not provide production recovery tooling. Retain the whole test prefix and independent external reports. The run is single-host, multi-process; a PASS_ENDPOINT_SINGLE_HOST_FUNCTIONAL is not a multi-host or service certification. Run separately against each product/version and capture region/vendor/version, IAM policy, TLS configuration, latency, request counts and evidence. No credentials in reports. Default small workload is not a soak; larger trials can cost many requests.

## Independent hosts and remaining gates

Use the same release and distinct clients/credentials on two or more hosts. The CLI client can be invoked separately: initialize a NEW `ROOT/m116-<random>/queue-plain` once using `php -n experimental/tests/provider_client.php init PREFIX plain queue`; start one `php -n experimental/tests/provider_client.php worker PREFIX plain queue WORKER_INDEX OPS` per independent host (indexes 0..N-1, same OPS). Each prints READY and waits for GO on stdin. Coordinate all barriers independently, collect each final JSON ACK list; after all exit, invoke `verify PREFIX plain queue N_TIMES_OPS` from a fresh host. Verify ACK union equals 1..N_TIMES_OPS with no duplicates, and save all reports independently. Repeat in encrypted and direct modes with new prefixes. This manual multi-host procedure is prepared but not executed; verify the exact deployed MinIO version. For raw conditional races use the `preflight`, `create-race`, `replace-race`, `read-probe` actions against a fresh common prefix, unique contender IDs and a barrier. Exactly one success per race, and GET must match the winner. Do not proceed if initial key exists or if any status other than expected is seen.

Execute the full smoke (including backup, restore, range reads and fenced rebuild) per experimental/docs/CLOUD_QUALIFICATION.md. On AWS independently verify STS renewal across actual expiry, KMS key envelope, TLS CA, permissions and rate/latency. On MinIO skip AWS-specific APIs. For multi-host stress use repeated workloads, writer/reader conflict scenarios, hot keys, long-running backups and fault campaigns (client death, connection reset after publication, partitions, server restart, throttle, actual lost response). Confirm no false ACKs, no duplicate effects, no accepted stale fence and no lost committed data. Perform sustained 24h qualification and independent security review. Do not claim physical durability from client ACKs alone. Distributed destructive GC remains disabled and is a separate M11.7 gate.

## Local reproduction

```sh
python3 experimental/tests/provider_loopback.py /tmp/m116-local.json
python3 experimental/tests/write_queue.py
python3 experimental/tests/aws_cloud.py
GRUGLETDB_S3_SMOKE_QUEUE=yes python3 experimental/tests/s3_smoke_loopback.py
sh tools/test-core.sh
```

The old queue regression writes its benchmark JSON in the checkout; run in a disposable copy to retain historical evidence. The loopback harness is in-memory and HTTP, not TLS, real MinIO, AWS, or durable storage. The before/after fault shim introduces a lost TCP reply, duplicate ETag on a 200 response, and incomplete Content-Length; it does not simulate all HTTP errors or service behaviors.

## M11.7 additional gate

Offline orphan GC requires the separate disposable conditional DELETE probe, enforced exclusive maintenance, explicit reviewed plan, and real-service verification of If-Match/404 behavior and policies. See [REMOTE_GC_V9.md](REMOTE_GC_V9.md). Real-service qualification remains open; do not infer it from loopback.
