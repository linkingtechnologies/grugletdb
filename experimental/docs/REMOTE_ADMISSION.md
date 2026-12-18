# Remote writer admission and persistent GC barriers (experimental v6)

**No destructive GC is implemented for v6.** This is an opt-in protocol for cooperative, trusted GrugletDB clients on a freshly created, dedicated prefix. Do not edit the STORAGE_MODE of an existing prefix. Older runtimes reject the new marker, but this is not an IAM or storage-service authorization boundary. Disable independent lifecycle expiration. No migration/cutover from v5, destructive maintenance, abandoned-pin reclamation, full backup/restore or cloud qualification has been delivered for v6.

## Configure a fresh prefix

```php
$store = new GrugletDB\S3Store(
    $transport, $prefix, $encryption,
    create: true, // only for a new, independently verified empty namespace
    rangePacks: true, coordination: true, queue: true,
    automaticReaderPins: true, retainedHistory: true,
    writerAdmission: true
);
$db = GrugletDB\openDatabase('lsm-packed', $store, 32);
```

Use `create: false` to reopen. `writerAdmission: true` requires v5 retained-history configuration, including mandatory normal transaction reader pins and disabled automatic fence revocation. Never share credentials with an untrusted/raw storage client. Each process must construct its own store; do not fork live transactions or share a writer scope across Fibers. Store serialization is explicitly unsupported; v6 cloning is refused. No migration from another protocol is implied by the marker.

Normal write transactions, direct CAS transactions, packed/group commit, compaction, manifest upgrade and standalone queue draining obtain a writer registration automatically. Low-level writes require `withWriter(callable)` around **all** preparation, object uploads and publication; returning a generator or deferring work beyond the scope is not supported. Example of a deliberately unreferenced test object (not production data):

```php
$id = $store->withWriter(fn() => $store->put('disposable test object'));
```

The scope is not an authorization system or a substitute for application-level correctness. Do not reuse stale unpublished object references across scopes. The scope registers via HEAD CAS before the first upload. The registration remains until the callback has finished and the release CAS is confirmed. At most 32 writers are supported, subject also to the 64 KiB control-record limit. There are no wall-clock leases. An uncertain admission does not invoke the callback. A failed immutable PUT or ambiguous control publication poisons the scope and leaves its registration in HEAD if present. A release failure is exposed in `unresolvedWriterPins` without masking a confirmed callback result. A killed process leaves persistent registration; there is deliberately no command to forcibly remove it. Unknown outcomes must be reconciled, not automatically replayed. A stranded owner/reader/writer can prevent maintenance indefinitely. Do not modify HEAD by hand.

## Barrier management (no DELETE)

Set `AWS_REGION`, `GRUGLETDB_S3_ENDPOINT`, `GRUGLETDB_S3_BUCKET`, `GRUGLETDB_S3_PREFIX`, `GRUGLETDB_S3_RANGE_PACKS` and encryption/credentials as usual. The CLI opens an existing v6 prefix only. Supply a fresh private 32-character lowercase hex token via `GRUGLETDB_S3_GC_TOKEN`; do not log it. For acquire/release set `GRUGLETDB_S3_BARRIER_CONFIRM=yes` explicitly.

```sh
php experimental/bin/s3-barrier.php status
php experimental/bin/s3-barrier.php acquire
php experimental/bin/s3-barrier.php status
php experimental/bin/s3-barrier.php release "$EPOCH"
```

The status command is read-only and gives counts, revision, epoch, barrier ownership and whether the supplied token matches. Acquire requires no owner, registered writer, reader, pending queue request or unacknowledged receipt. Named checkpoints may exist; they must remain roots for any future GC. Acquire increments the epoch and registers the barrier atomically with the owner. While held, ordinary control mutations and new writer/reader registration are denied; ordinary fence release/revocation is not a barrier release path. The barrier has no automatic expiry. The exact epoch and token are required to release it. If acquisition or release response is lost, inspect status with the same token; do not blindly retry. No barrier operation performs DELETE. Legacy v4/v5 GC and retention tools reject v6. Explicit fenced batches, generic backups, direct low-level snapshot reads, cross-prefix maintenance and recovery from abandoned registrations are not qualified for v6.

## Remaining safety gates

Before enabling destructive GC: prove all reader and writer paths (including low-level APIs, backups, maintenance, cached/range reads, recovery and alternate clients) are protected; qualify storage-enforced exclusion and in-flight requests; define safe recovery of abandoned registrations without time-only expiry; implement durable candidate/deletion state and recovery; verify reachability and history/receipt retention; ensure a stale or paused GC worker cannot DELETE after barrier release. This release does not provide writer-draining fairness or concurrent reader/writer operation during a barrier. Under sustained load the barrier can starve; a maintenance admission stop at the application layer may still be necessary. Never use these APIs to authorize external DELETE or lifecycle expiration. Real S3/MinIO tests remain mandatory.

## Reproduction

`python3 experimental/tests/gc_barriers_loopback.py /tmp/m117c.json` (PHP CLI/OpenSSL, Python with Botocore for independent SigV4 checking). Optionally set `M117C_OLD_ROOT` to an extracted alpha.14 tree to verify old-runtime rejection. Results are loopback-only, not cloud qualification.
