# Experimental S3 v9 online sweep

Use a new disposable prefix, never irreplaceable data. v9 requires v8 physical addressing, recoverable GC, mandatory reader pins, writer admission, retained history, queue and coordination. No persistent object cache. Example:

```php
$store = new GrugletDB\S3Store($transport, $prefix, $encryption,
    create: true, rangePacks: true, coordination: true, queue: true,
    automaticReaderPins: true, retainedHistory: true, writerAdmission: true,
    recoverableGc: true, generationAware: true, onlineGc: true);
```

Subsequent opens use `create: false`. All clients must use the compatible protocol. Storage marker `GrugletDB-s3-v9`; control format `grugletdb-control-v6`. The physical digest formula remains v8. The control object is the sole CAS arbitration point. Never roll back or reuse a prefix, restore an old HEAD in place, or grant access to bypass clients. Exclude incompatible clients with infrastructure controls before qualification. The CLI flags are operator attestations, not IAM enforcement.

## Procedure

Use the same endpoint, credentials, encryption and prefix as the application. First qualify conditional DELETE on a disposable prefix. Set `GRUGLETDB_S3_GC_TOKEN` to a unique random 32-hex token, `GRUGLETDB_S3_GC_V9_CONFIRM=yes`, `GRUGLETDB_S3_GC_CONDITIONAL_DELETE_QUALIFIED=yes`, `GRUGLETDB_S3_GC_V9_PROTOCOL_CLIENTS_ONLY=yes` only after satisfying the documented requirements. Keep the token and digest private and durable. Status does not print the token.

```
php experimental/bin/s3-gc.php status
php experimental/bin/s3-gc.php acquire
php experimental/bin/s3-gc.php plan "$EPOCH" inventory.json > plan.json
# inspect the plan; independently approve its digest and scope
php experimental/bin/s3-gc.php prepare "$EPOCH" plan.json "$DIGEST"
# barrier now released atomically; use the ORIGINAL GC epoch for sweep/finish
php experimental/bin/s3-gc.php sweep "$EPOCH" "$DIGEST" "$ID"
# repeat explicitly for each target in the approved intent
php experimental/bin/s3-gc.php finish "$EPOCH" "$DIGEST"
```

`release` is only for abandoning an exclusive barrier **before** prepare; do not call it after successful prepare. `status` distinguishes current writer epoch from `intent_epoch`, shows whether the supplied token matches, and lists remaining intent targets (including those already absent). Only one active intent. At most 128 targets. `plan` checks all confirmed history and checkpoints; partial inventory can omit candidates but cannot authorize a live object. Prepare recomputes the plan and verifies the revision; the CAS increments generation, installs target ETags and intent epoch/token/digest, and removes barrier/owner in one transition. New readers and writers may enter immediately. `get` and verified ranges reject scheduled objects; new binary manifest publication validates descriptors and block references using fresh reads; control decode rejects scheduled roots. These safeguards assume cooperative compatible clients and no external alteration of immutable objects or control. Unpinned low-level reads of unreferenced objects have no snapshot guarantee.

Sweep checks the exact intent identity and conditional DELETE, then confirms absence. On ambiguous response, inspect status and explicitly reconcile the exact target; no automatic retry. Changed ETag or malformed response: stop, do not overwrite or reset. Finish confirms absence of every target and CASes the latest control preserving all unrelated fields. If a normal writer races the CAS, re-read status and explicitly retry finish only for the same intent. A delayed old DELETE cannot target a new generation. An abandoned intent blocks another GC, not normal transactions. A crashed writer can still prevent a future mark barrier. There is no automatic collector, lease expiration or abandoned-registration recovery.

## Limits and tests

Mark/prepare still require exclusive drained state. Entire confirmed history remains live. This is online sweep, not wait-free GC; continuous workload may starve acquisition and completion CAS. Full traversal can be expensive; per-object target checks incur HEAD reads. No production qualification, actual S3/MinIO tests, v8→v9 migration, generation-aware portable backup/restore, history pruning, or independent cryptographic audit. Raw bypass clients and direct storage rollback are unsupported. Versioned bucket deletion may not free physical storage. Retain the v8 restrictions on legacy maintenance paths.

Reproduce: `M117F_OLD_ROOT=/path/to/alpha.17 python3 experimental/tests/gc_online_loopback.py /tmp/m117f.json` (PHP CLI, Python, botocore). Without the variable the old-runtime check is skipped. `sh tools/test-core.sh` runs local regressions.

**M11.8 update:** An explicit offline portable archive/restore path for v8/v9 is now available; see [PORTABLE_BACKUP.md](PORTABLE_BACKUP.md). The legacy paths remain disabled. No in-place pruning or restore.
