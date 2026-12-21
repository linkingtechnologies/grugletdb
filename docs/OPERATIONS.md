# Operating the alpha candidate (local Linux)

Use a trusted private parent with `umask 077`. For example, create a private directory outside the database parent for key material; keep offline copies separately. Commands use an existing key directory `/secure/grugletdb` and data parent `/data`. CI runs the regression on PHP 8.3, 8.4 and 8.5 on Linux; no filesystem is qualified yet. OpenSSL optional for plaintext, required for encryption. The intended first Beta keeps encryption experimental and excludes the experimental backends; see the [support boundary](SUPPORT_MATRIX.md#first-beta-boundary).

## New encrypted database

```sh
umask 077
php -n -r 'echo random_bytes(32);' > /secure/grugletdb/kek-1
php -n bin/key.php create /secure/grugletdb/customer.ldk /secure/grugletdb/kek-1
export GRUGLETDB_KEY_ENVELOPE=/secure/grugletdb/customer.ldk
export GRUGLETDB_KEK_FILE=/secure/grugletdb/kek-1
unset GRUGLETDB_KEY_FILE
```

```php
require 'src/Sql.php';
require 'src/KeyEnvelope.php';
$path = '/data/customers';
$provider = GrugletDB\KeyEnvelope::fromEnvironment($path);
if ($provider === null) throw new RuntimeException('Encryption configuration required');
$db = GrugletDB\openSql(new GrugletDB\LocalStore($path, encryption: $provider));
$db->execute('CREATE TABLE IF NOT EXISTS customers(id INTEGER PRIMARY KEY, name TEXT)');
```

For ADOdb configure `configureStore(fn($p) => new GrugletDB\LocalStore($p, encryption: GrugletDB\KeyEnvelope::fromFiles($envelope, $kek)))` before Connect. Do not rely on the driver default, which is plaintext.

## Wrap existing master / rotate KEK

Stop all application processes using this logical database and its archive, and serialize administrative operations. Backup and verify using the old configuration. To migrate a raw 32-byte master (0600) without rewriting data:

```sh
php -n bin/key.php wrap /secure/grugletdb/customer.ldk /secure/grugletdb/kek-1 /secure/grugletdb/old-master
```

For an existing envelope, create a new KEK in a private file and preserve an offline copy of the old envelope and old KEK:

```sh
umask 077
php -n -r 'echo random_bytes(32);' > /secure/grugletdb/kek-2
php -n bin/key.php rotate /secure/grugletdb/customer.ldk /secure/grugletdb/kek-1 /secure/grugletdb/kek-2
php -n bin/key.php verify /secure/grugletdb/customer.ldk /secure/grugletdb/kek-2
export GRUGLETDB_KEK_FILE=/secure/grugletdb/kek-2
php -n bin/grugletdb.php integrity_check /data/customers
php -n bin/backup.php verify /data/customers-archive
```

If a rotation reports uncertainty, do not overwrite or delete any key files; verify which KEK opens the active envelope and test database and archive restore. Retain the old credentials securely until restore is proven. This does not revoke a compromised master or remove old copies of envelopes. Offline key administration is not data-key rotation. The raw key CLI configuration remains `GRUGLETDB_KEY_FILE` alone; unset it before using the envelope.

## Command line

`php -n bin/grugletdb.php COMMAND DATABASE_DIR` (the Python port: `grugletdb-py COMMAND ...` or `python -m grugletdb COMMAND ...`, with the same commands, JSON output and exit codes):

| Command | Purpose |
|---|---|
| `integrity_check` | Full check: storage objects, then the SQL level (rows, indexes, constraints). Detects corruption, never repairs it |
| `quick_check` | Storage-level check only, without the SQL-level pass; faster on large stores |
| `compact`, `repack`, `gc [N]`, `stats` | Explicit compaction, repack into a new snapshot, collection (keeping `N` manifests) and statistics |
| `health`, `inspect`, `verify`, `verify-quick`, `tx-status DB TXID` | Redacted status reports, metadata probe, integrity and the outcome of one transaction |
| `history DB [LIMIT]` | Commits with snapshot ids and times, for [time travel](API.md#time-travel-reading-a-past-snapshot) |
| `export`, `import`, `salvage` | See [export, import and salvage](EXPORT_AND_SALVAGE.md) |
| `journal-verify`, `journal-replay` | See the [CSV journal](JOURNAL.md) |

Keys, rekeying, the GCM budget and backups have their own tools (`bin/key.php`, `bin/rekey.php`, `bin/gcm-budget.php`, `bin/backup.php`; in Python `grugletdb-py key|rekey|gcm-budget|backup`).

Automatic compaction after a commit is governed by `compactThreshold` (runs) and by a byte budget (`LocalStore` option `compactionByteBudget`, default 8 MiB; Python `compaction_byte_budget`): one pass merges runs only up to that many bytes, so a commit never pays for rewriting a very large store; the rest is left for later passes or an explicit `compact`.

## Maintenance

Perform online full/incremental archives via `bin/backup.php`; verify periodically and restore into a fresh private destination. Use named checkpoints to preserve history required for incremental capture: databases opened with `openSql` collect old snapshots automatically (see [API](API.md)), so either keep a checkpoint at the last captured snapshot or open them with `collectEvery: 0`. Monitor disk space, segment counts and archive retention. Run `integrity_check` before maintenance/migration and after restore; it detects corruption but does not repair it. There is no background daemon: `openSql` and the ADOdb driver compact and collect history inline after commits, on a best-effort basis that never fails a successful commit, and both operations can also be run explicitly. Do not retry an `UnknownCommit` blindly: reconcile by transaction ID. Ensure only compatible runtime versions write the same store. S3 remains append-only and experimental, without distributed GC.

## Composer

The included composer.json declares package `linkingtechnologies/grugletdb`, PHP >=8.3 <9, 64-bit, with optional ADOdb and OpenSSL. For local testing, add a Composer path repository pointing to the unpacked GrugletDB directory, require `linkingtechnologies/grugletdb` at a development constraint and load `vendor/autoload.php`. Alternatively require `src/Sql.php` directly, as above. CI installs the package from a path repository and from the PHP ZIP on PHP 8.3, 8.4 and 8.5 (see [distribution](DISTRIBUTION.md)). The published alpha is installed with `composer require linkingtechnologies/grugletdb:0.1.0-alpha.35`.

## M9d.2 — New master key migration (local)

Freeze writers for final cutover; verify source and retain an independently verified backup. Generate fresh KEK and fresh envelope outside source/destination. Never wrap the old master for rekey. Example (trusted local POSIX filesystem, private key paths):

```sh
umask 077
php -n -r 'echo random_bytes(32);' > /secure/new-kek
php -n bin/key.php create /secure/new.ldk /secure/new-kek
# Optional ledger, ONLY for fresh unused master. The destination must not exist.
GRUGLETDB_KEY_ENVELOPE=/secure/new.ldk GRUGLETDB_KEK_FILE=/secure/new-kek \
 php -n bin/gcm-budget.php init-fresh /data/db-new /secure/new-budget
# Choose only one key configuration per prefix (raw KEY_FILE or envelope + KEK_FILE).
GRUGLETDB_SRC_KEY_ENVELOPE=/secure/old.ldk GRUGLETDB_SRC_KEK_FILE=/secure/old-kek \
GRUGLETDB_DST_KEY_ENVELOPE=/secure/new.ldk GRUGLETDB_DST_KEK_FILE=/secure/new-kek \
GRUGLETDB_DST_GCM_BUDGET=/secure/new-budget php -n bin/rekey.php /data/db /data/db-new
```

If the source uses a budget, also supply GRUGLETDB_SRC_GCM_BUDGET; for a plaintext source leave all source key settings unset. Omit the destination budget setting only for explicitly unbudgeted operation. `--snapshot=ID` selects an ancestor of the captured HEAD; `--kv` requests physical/visible-key verification instead of SQL catalog validation (only for key-value databases). Destination must be new, not nested in source. The tool does not redirect applications. On any failure do not cut over: a destination may exist with orphan objects or a potentially published HEAD. Inspect with the new key; use a different fresh directory for a new attempt; never discard an uncertain result blindly. Keep the source and both keys.

Run `integrity_check`, application smoke tests and a FULL backup plus restore using the new envelope before directing traffic to the new database. With the new environment, set `GRUGLETDB_GCM_BUDGET=/secure/new-budget` for all writers, backup destinations and restores sharing that master. For programmatic use, explicitly wrap the provider with `GcmBudget::openLedger()`. Never run old/unbudgeted writers in the budgeted domain; storage itself does not enforce this. Retain the old key for old archives as required; a compromised old key still exposes old copies. Do not copy or reset the ledger to regain quota. If missing, damaged or exhausted, halt writes and migrate to a genuinely fresh key. To inspect, unset `GRUGLETDB_GCM_BUDGET` and run `bin/gcm-budget.php status STORE LEDGER` with the correct key configuration. This local ledger is not suitable for coordinating multiple hosts or S3 writers.

## Storage profile

Databases use manifest format 4 (O1) and need no configuration: packing, group commit, compaction, history collection and the choice between indexes are automatic. Older formats (1-3) are no longer readable; use fresh databases.

## Repacking and GCM budget

1. Take a verified backup and stop older runtimes. Do not mix binaries; no downgrade is supported.
2. For local DBs use the normal encryption environment (if encrypted), `php -n bin/grugletdb.php integrity_check ./db`, `php -n bin/grugletdb.php repack ./db`, then `php -n bin/grugletdb.php integrity_check ./db`. Repack publishes a new snapshot by compaction; it does not rewrite old snapshots. Do not discard original backup/keys. Existing pins/retention keep history; use normal verified GC only when retention permits.
3. Engine names `lsm-binary`, `lsm-group`, `lsm-packed` and `lsm-o1` are aliases of the same format-4 engine. No remote destructive operations; S3 still append-only.
4. GCM reservations are an explicit API opt-in, for example `GcmBudget::openLedger($provider, '/secure/fresh-key.budget', 32, 524288)`. Initialize exactly once before first encryption with the fresh master; all participants must use the single ledger. Status counts charged calls/bytes including unused reservations. Process exit/fork/crash does not refund them; never reset ledger or create a new ledger for an already-used key. The CLI's environment-based provider uses exact accounting. Stop writers and rotate/migrate to a fresh domain when capacity runs low. No distributed or anti-rollback service.
5. Packed read caches may hide external on-disk corruption until fresh checks; do not modify object files or lifecycle-delete S3 objects. `integrity_check` bypasses caches, including the snapshot and pack payload cache. Pack size increases cold-read transfer; monitor bytes and requests independently.

## Local recovery after an I/O failure

If a commit is uncertain, preserve its transaction ID, stop blind retries and reconcile. The runtime now attempts a local directory barrier before returning a reconciliation result. `null` means unresolved, including an unsuccessful barrier or missing history. A real device/fsync error can signal lost writeback; stop writers and destructive maintenance, inspect filesystem/device health, verify against independently preserved acknowledgments and restore from a verified backup if necessary. A successful subsequent fsync is not proof that the original device error lost no data. Do not use durable=false for production or promote a database written in that mode to a durable store without an explicit verified export/rebuild. Provision mountpoints and symlink aliases durably; initialization requires readable, fsync-capable canonical same-device ancestor directories. See LOCAL_QUALIFICATION.md.

## Export, import and salvage

`export` writes a human-readable copy (SQL schema and CSV files) of a healthy store at one snapshot without blocking writers, `import` rebuilds a store from it, and `salvage` recovers the newest readable snapshot of a damaged store without modifying it. See [EXPORT_AND_SALVAGE.md](EXPORT_AND_SALVAGE.md).

## Incremental journal

Optionally (`journal:` / `journal=` when opening) every committed transaction is also appended, after the commit, to a human-readable CSV journal outside the store; `journal-verify` checks it and `journal-replay` rebuilds a database from it. Best-effort audit and incremental copy, not a replacement for backups. See [JOURNAL.md](JOURNAL.md).

## Local probes and incident runbook

Use `bin/grugletdb` or `php -n bin/grugletdb.php` from the extracted package. Configure the existing `GRUGLETDB_KEY_FILE` or envelope/KEK environment (and GCM ledger where applicable), never pass secret material on the command line. Use a private operator account, a trusted filesystem, and restrict report access. New JSON reports omit raw exceptions, paths, names and identifiers, but counts and mode are still sensitive.

```sh
# Example Linux external deadlines; tune to measured DB size.
timeout 5s bin/grugletdb health /data/customers
timeout 15s bin/grugletdb inspect /data/customers 100000
timeout 120s bin/grugletdb verify-quick /data/customers
timeout 600s bin/grugletdb verify /data/customers
# Use the ID captured from UnknownCommit; do not retry the business operation.
timeout 30s bin/grugletdb tx-status /data/customers "$TXID" 100000
```

Exit codes: 0 successful inspection or committed match; 1 error, empty or degraded; 2 busy (retry probe with backoff, not a transaction); 3 transaction not_found/unknown; 64 bad arguments; timeout's external code is separate. JSON `schema: 1` is the report contract. Busy is not corruption. Health is metadata-only and never a write probe; verify checks the current snapshot, not all history or backup copies. Fresh stores without existing lock files report unavailable; do not create missing locks by hand. Missing marker with visible HEAD is degraded; isolate writers and investigate recovery before resuming. Read probes do not write files, but may update atime; they hold shared maintenance leases and may delay GC. Full verification may be costly in memory and time. The ledger's existing lock can block; deadlines are external, not hard engine deadlines. A killed inspection releases OS locks; do not use timeout to kill a mutating maintenance job casually.

`inspect` limits the number of examined directory entries to 1..1,000,000 (default 100,000). `complete:false` means the counts are partial; concurrent queue/object changes make even complete inventories approximate. `object_bytes` counts regular immutable object file lengths including ciphertext overhead, not allocated disk blocks; it is not the amount reclaimable by GC. Free/total bytes describe the filesystem, not the tenant quota. Queue counts may include stale files. Checkpoint count does not verify checkpoint contents. The persisted engine name `lsm-binary` covers multiple binary write profiles; it does not identify the current application's configured packing or batching policy.

### Incident triage

- Busy: retry the probe with jitter/backoff; correlate with writer load and maintenance activity. Repeated contention is an alert, not a reason to delete lock files.
- Error/degraded: stop risky maintenance, preserve files and keys, investigate environment, filesystem and last known backup. Run full verification only when resource budget permits; restore and verify a separate destination if corruption is suspected. Never edit HEAD manually.
- UnknownCommit: retain the transaction ID in a restricted application audit record; reconcile with `tx-status`. Only `committed` confirms a retained match after the local barrier. `unknown` and `not_found` require business-level idempotency/reconciliation; both return `safe_to_retry:false`. Missing historical objects after GC or restore can prevent resolution.
- Disk pressure: alert before exhaustion, examine inventory and growth; verify backup/restore and retention requirements before existing explicit compaction/GC. GC can invalidate old reconciliation history. No automatic deletion or repair is introduced.
- Backup: use existing `bin/backup.php` capture/verify/restore commands; periodically restore into a fresh private destination and verify. Record RPO/RTO from actual exercises. Schedule verification outside peak load.

### Application telemetry

```php
require 'src/GrugletDB.php';
$store = new GrugletDB\LocalStore('/data/customers');
$db = GrugletDB\openSql($store);
// Export from the actual application instance, not a fresh CLI process.
$json = json_encode($db->metrics(), JSON_THROW_ON_ERROR);
$prometheusText = $db->prometheusMetrics();
```

For native KV use `GrugletDB\Operations::metrics($db)` or `Operations::prometheus($db)`. Do not expose an unauthenticated monitoring endpoint. All counters are per instance, not database-wide; workers and connection recreation reset them. Count successful explicit opens, write/read-only commits, conflicts, uncertain outcomes, commit errors, rollbacks, CAS retries and aggregate commit nanoseconds; existing metrics include compaction, validation, metadata, engine cache, fsync, group batching and key locks. Maintenance error is a boolean gauge, no raw error text. Compute rates/deltas in the collector; no built-in latency quantiles. Monitor instance conflict/unknown rates, compaction input, cache efficiency, disk headroom, backup age and observed restore times; define alert thresholds from workload baselines, not arbitrary SLA promises.
