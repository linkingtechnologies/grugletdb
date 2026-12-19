# Operating the experimental distributed backends

The classes in `src/Remote/` load on first use. Moved from the main operations guide.

## M9e.2 — Authenticated S3 ranges

```php
$store = new GrugletDB\S3Store($transport, 'new-dedicated-prefix', $provider, create: true, rangePacks: true);
$db = GrugletDB\openSql($store, 'lsm-packed', 0);
```

Use a new empty encrypted prefix for physical format v2. Reopen with `create: false`; `rangePacks: false` disables the partial read optimization without changing v2 writes. Existing encrypted v1 prefixes remain full-read, not converted in place. Plaintext prefixes use checksummed range reads with digest-bearing descriptors. For a migration, use the same domain and snapshot-copy API (`$sourceDb->backup($store, $store)`), inspect/verify destination (`Integrity::check($targetDb)`), explicitly compact/repack if legacy descriptors lack digests, stop writers before final cutover and keep the original snapshot backup. Snapshot copy is not historical archive transfer. No mixed runtimes or automatic downgrade. S3 remains append-only; do not enable deletion policies. See ADR-022 and SECURITY.md for trust boundaries, accounting and partial-read limitations.

## M7.1a — Optional S3 cache and integration smoke

```php
$cache = new GrugletDB\S3ObjectCache('/private/grugletdb-cache', $endpoint.'/'.$bucket);
$store = new GrugletDB\S3Store($transport, 'dedicated-prefix', $provider,
    create: false, rangePacks: true, cache: $cache);
$db = GrugletDB\openSql($store, 'lsm-packed', 0);
```

Use a trusted local private directory, default max 64 MiB and 1,024 entries. Use a separate directory for each origin and security principal, not a shared authorization cache. Same limits for every process sharing the directory. All cached immutable bytes are validated, but normal reads can mask remote corruption until fresh checks. Integrity/backup/rekey bypass cache. Cache is disposable; stop users before deleting the directory, and never delete live remote objects. Monitor hit/miss/invalid/error/eviction metrics and GET/PUT bytes. `reuseHeadEtag:false` disables the new CAS optimization for comparison only. No format upgrade required beyond existing M9e.2 compatibility rules. See M7.1a and ADR-023 for authorized real endpoint smoke runner, conditional-write policy requirements, credential refresh hook and remaining gates. No production guarantee.

## Remote S3 (protocol v9)

Use a new dedicated prefix; copy a verified snapshot with `PortableBackup` or `Database::backup` into an empty prefix of the same identity domain. Do not change markers in place. Stop old writers during cutover.

```php
$store = new GrugletDB\S3Store($transport, 'new-prefix', $encryption, create: true, rangePacks: true);
$db = GrugletDB\openDatabase('lsm-o1', $store, 0);
$t = $db->begin(); $t->put('a', '1'); $t->commit();
```

Commits go through writer admission and the cooperative write queue. On failure inspect `control()` and `committed($id)` before any retry; never retry a potentially accepted transaction blindly. Use `pin('name')`, `pin('clone','name')` and `unpin('name',$snapshot,$observedRevision)` for explicit snapshot references. Snapshot copy does not copy pins or epoch. A crashed leader can hold the owner fence: no automatic revocation exists, so reconcile by reading `control()`.

### Queue operations

`tools/remote/s3-queue.php` offers `status`, `inventory`, `result`, `drain`, `ack`, `pin-reader`, `unpin-reader` and `fence`; mutations need `GRUGLETDB_S3_QUEUE_CONFIRM=yes`. Never interpret a pending request as rolled back, or a missing receipt as proof of abortion. Quiesce and resolve the queue before cutover.

## M7.2 AWS integration

See [Cloud qualification](CLOUD_QUALIFICATION.md) for STS role configuration, KMS key envelopes, the opt-in smoke on a dedicated bucket. Real AWS/MinIO tests have not been performed. No destructive remote GC or automatic cutover.

## M12.4e — Remote request amplification

See [request amplification](REQUEST_AMPLIFICATION.md) for saved-read counters, batch counters, the isolated round-trip comparison, and the synthetic request-cost model. Do not equate lower GET counts with a latency SLA or production readiness.
