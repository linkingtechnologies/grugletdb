# M11.9 — Distributed recovery and lifecycle operations

**Experimental. Only disposable data.** Applies to S3 v8/v9 binary LSM prefixes. Does not change the persisted storage/control schema, automatically expire leases, delete objects, perform IAM fencing, or authorize retry of an application transaction. Real AWS S3/MinIO qualification remains open.

## Operating principle

A reader or writer registration without a heartbeat is not evidence that its process died. The existing fail-closed admission and GC barriers remain unchanged. The new operator recovery clears all observed reader/writer registrations and any ordinary writer owner in one conditional control update, increments the epoch, and assigns a new revision. The logical HEAD, physical generation, checkpoint roots, durable queue and terminal receipts are preserved exactly. This is not a selective per-client revocation, online recovery, or a method to cancel pending work.

Before executing recovery, the operator MUST externally exclude **every** application client and competing maintenance actor, including suspended processes, old credentials, direct storage writers and outstanding/in-flight requests (including any ambiguous prior administrative CAS). Do not rely on a timeout, local process list, credential rotation alone, or the absence of observed traffic as proof of quiescence. Terminate/quarantine old clients; enforce infrastructure access controls; verify that no old requests can still complete; keep the isolation through reconciliation and subsequent maintenance. If this cannot be established, leave protections in place and investigate or recover into a fresh isolated prefix using a verified backup. The CLI's environment confirmation is only an attestation; it does not enforce the required infrastructure controls. Never edit or roll back HEAD, reset the generation, or reuse a retired prefix.

## Configure the operator

Use the existing normal AWS region/credentials, endpoint, bucket, prefix and encryption configuration (same domain and layout as the database). Set `GRUGLETDB_S3_LIFECYCLE_VERSION=9` (or `8`). Do not use loopback HTTP outside the local test harness. Use a dedicated privileged maintenance identity, not general application credentials. The lifecycle operations do not require DeleteObject; status, plan, inventory, result, metrics and reconcile use read-only storage operations. Apply, drain and ack need the existing conditional PUT permissions. Do not copy secret material or transaction identifiers into public logs.

## Inspect and monitor

```sh
php experimental/bin/s3-lifecycle.php status
php experimental/bin/s3-lifecycle.php metrics
php experimental/bin/s3-lifecycle.php inventory
php experimental/bin/s3-lifecycle.php result "$TXID" 10000
```

`status` is a point-in-time control observation, not a health certification, death detector or reservation of the GC barrier. `barrier_ready_at_observation` indicates no currently observed owner, pins, queue, receipts, GC barrier or intent; acquisition can still race or fail. `metrics` returns fixed-name, unlabeled Prometheus gauges for counts/flags, not per-process counters or timers. An external scheduler can collect status/metrics periodically; never configure automatic recovery or receipt acknowledgement based on these gauges. Inventory and result expose opaque transaction/object identifiers for trusted operators, not request payloads. Treat this output as restricted operational data.

`result` observes pending queue entries or terminal receipts from the atomic control record. If neither exists, it searches retained immutable manifest history (default 10,000, explicit range 1..100,000 manifests). A matching transaction is `committed`; a terminal receipt can be `conflict`. Missing/unreadable history, scan limit, or unobserved IDs remain `unknown`. A changed control revision yields `changed_during_observation`. Receipt evidence is not a data-integrity check. None of these responses authorizes a retry; use application-specific reconciliation and idempotency records. The history scan does not register a new reader because these protocols preserve committed history in-place; future in-place pruning must revisit this assumption.

## Recover abandoned registrations

After externally excluding all clients and in-flight requests:

```sh
umask 077
php experimental/bin/s3-lifecycle.php plan > recovery-plan.json
# Inspect the file, the matching status and the independently approved digest.
export GRUGLETDB_S3_LIFECYCLE_CONFIRM=yes
export GRUGLETDB_S3_LIFECYCLE_EXTERNAL_QUIESCENCE=yes
php experimental/bin/s3-lifecycle.php apply recovery-plan.json "$APPROVED_DIGEST"
php experimental/bin/s3-lifecycle.php reconcile recovery-plan.json "$APPROVED_DIGEST"
```

The plan is bound to the exact control record (digest + revision), prefix/endpoint/bucket/domain/protocol scope and the expected post-recovery record excluding the fresh revision. It is not a signature; protect the approved digest independently. Apply recomputes the plan, rejects stale/altered/foreign plans, validates the post-state using the existing control decoder and performs one CAS. No retry loop. A successful response removes all registrations present in the plan; queue and receipts remain. If control is changed, stop and investigate. A missing response (CLI exit 3 for UnknownCommit) does not imply failure. Keep the exclusion in place and reconcile without writes. The possible observations are `original_state_observed`, `expected_state_observed` and `different_state_observed`. They describe the current matching state, not the identity of the actor that changed it, and do not authorize a retry. If necessary, investigate outstanding requests and issue a new explicitly approved plan only after renewed verified exclusion. Never reset HEAD. A no-op plan is rejected.

The lifecycle tool refuses a held GC barrier or any GC intent; reconcile those using the exact token/epoch/digest and the dedicated v8/v9 GC runbook. Never clear an intent with this recovery. If that token is lost, or exclusion cannot be established, remain fail-closed and use a separately verified recovery strategy.

## Drain and acknowledge

Once the ordinary owner has been safely recovered, the trusted operator may drain the already durable queue using the existing cooperative group planner. Drain is one bounded batch operation, not a retry of the original application request. It can also be used normally without recovery on a cooperating v8/v9 prefix. Do not replace queued requests or invent receipts. If a batch is ambiguous, keep isolation as needed, inspect the queue and receipts, and follow the recovery procedure. A corrupt request or exhausted capacity needs investigation, not repeated automatic drain attempts.

```sh
php experimental/bin/s3-lifecycle.php inventory
php experimental/bin/s3-lifecycle.php drain  # requires GRUGLETDB_S3_LIFECYCLE_CONFIRM=yes
php experimental/bin/s3-lifecycle.php result "$TXID"
# First durably record/consume the terminal result in the application's reconciliation system.
export GRUGLETDB_S3_LIFECYCLE_RECEIPT_CONSUMED=yes
php experimental/bin/s3-lifecycle.php ack "$TXID" "$REQUEST_OBJECT_ID"
```

Acknowledgement requires the exact currently observed terminal receipt, its request object ID, explicit general confirmation and separate durable-consumption attestation. Do not acknowledge pending transactions or drop receipts merely to free capacity. Never reuse a transaction ID. An absent receipt is not evidence of an abort; a later lookup may still find the retained manifest. An ambiguous acknowledgement is not permission to re-execute a transaction. No acknowledgement is automatic in the lifecycle CLI.

## Periodic maintenance

Collect status/metrics read-only; alert on sustained nonempty queue/receipt counts or persistent maintenance blockers; investigate before mutating. Schedule backup and GC through the existing v8/v9 runbooks after successful recovery and explicit receipt reconciliation. Keep old clients excluded; only start fresh clients after verifying application state, SQL indexes and checkpoint integrity, ensuring the proper protocol/version and completing any outstanding maintenance. A portable restore with an uncertain publication still follows the separate isolation and fresh-prefix procedure in PORTABLE_BACKUP.md; this tool does not authorize reusing a failed restore destination. No embedded scheduler or daemon is introduced.

## Qualification

`python3 experimental/tests/lifecycle_loopback.py /tmp/m119.json` exercises signed HTTP on a local simulator (Python botocore and PHP CLI); set `M119_OLD_ROOT` to an extracted alpha.19 source tree for the optional old-release compatibility check. `sh tools/test-core.sh` runs local release regression. The simulator tests SIGKILL, explicit recovery with durable pending requests and receipts, before/after CAS and batch-publication failures, stale/foreign/tampered plans, competing recovery CAS, GC barriers/intents, read-only status/metrics, result scan limits and the CLI. This is not a real-service, cross-host, security/IAM or power-loss qualification. No automatic reclamation of abandoned clients or garbage collection mark-phase optimization; protocols v1–v7 unsupported by this tool. No release for production data.
