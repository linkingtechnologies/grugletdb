# PHP reference API

Load `src/GrugletDB.php` or Composer `vendor/autoload.php`. GrugletDB is the native namespace. The names used before the rename are not accepted. Do not mix engine releases within one PHP process. Use instanceof rather than exact class-name strings.

## Open and query

```php
$store = new GrugletDB\LocalStore('/private/data');
$db = GrugletDB\openSql($store, 'lsm-o1', 32, collectEvery: 256, retain: 64);
$db->execute('CREATE TABLE IF NOT EXISTS t(id INTEGER PRIMARY KEY, name TEXT)');
$stmt = $db->prepare('INSERT INTO t(name) VALUES (?)');
$stmt->execute(['example']);
$rows = $db->query('SELECT * FROM t ORDER BY id')->fetchAll();
```

`execute(sql,params)` returns Result with numeric `rows`, `columns`, `affected`, `plan`, `declaredTypes`, `fetch()`, `fetchAssoc()`, `fetchAll()`. Native Blob is `new GrugletDB\Sql\Blob($bytes)`. Prepared statements are connection-owned. `beginTransaction`, `commit`, `rollBack`, `inTransaction` operate on an explicit transaction; SQL savepoints are supported. Query results are materialized. `committed(transactionId)` reconciles retained history; see TRANSACTION_PROTOCOL.md.

### Conflicts

```php
$total = $db->transaction(function ($db) {
    $db->execute('UPDATE account SET balance = balance - 10 WHERE id = 1');
    $db->execute('UPDATE account SET balance = balance + 10 WHERE id = 2');
    return $db->query('SELECT sum(balance) FROM account')->fetch()[0];
});
```

`transaction(callable $work, int $maxRetries = 50)` commits what `$work` did and returns its result. On `Conflict` it rolls back, pauses briefly and runs `$work` again on a fresh snapshot, so `$work` must be safe to repeat. It must not commit or roll back itself, and cannot be nested. `UnknownCommit` is never retried. A single statement executed outside a transaction is retried in the same way (50 times). Transactions opened with `beginTransaction()` or `BEGIN` are not retried.

### Automatic compaction

`openSql(store, engine, compactThreshold: 32)` merges runs after a write commit once their number reaches `compactThreshold` (`0` disables it, `1` is refused; below 8 does nothing useful). Each pass is also limited by the byte budget of the store (`new LocalStore($path, compactionByteBudget: 8388608)`; Python `compaction_byte_budget`), so one commit never rewrites a very large store; `compact` from the [command line](OPERATIONS.md#command-line) runs a full pass. Like collection, compaction is best effort and never fails a commit.

### Automatic garbage collection

`openSql(..., collectEvery: 256, retain: 64)` collects unreachable files of a `LocalStore` after a write commit, about every `collectEvery` commits (less often as the database grows). It keeps the newest `retain` snapshots and the history back to every checkpoint. It never blocks: while another transaction, backup or integrity check is active it is postponed. A failure is reported in `Database::$maintenanceError` and does not affect the commit.

Collection removes history: `committed($id)` returns `null` (unknown) for older transactions, an old snapshot ID may no longer open, and an incremental backup fails with a history gap if more than `retain` commits passed since the previous capture. Use `collectEvery: 0` or a [checkpoint](OPERATIONS.md) where that matters. ADOdb: fourth argument of `configureStore`. `openDatabase` defaults to `collectEvery: 0`.

### Time travel: reading a past snapshot

A `SELECT` can read the database as of an earlier commit. This is a GrugletDB extension (not SQLite syntax), available in the native/SQLite dialect only; `Sql92Dialect` and `MySQLDialect` refuse it with "FOR SYSTEM_TIME AS OF is not supported by this SQL dialect".

```sql
SELECT * FROM orders FOR SYSTEM_TIME AS OF TIMESTAMP '2026-12-20T10:00:00Z' o WHERE o.id = 1;
SELECT * FROM orders FOR SYSTEM_TIME AS OF SNAPSHOT '<64 hex digits>';
SELECT * FROM orders FOR SYSTEM_TIME AS OF CHECKPOINT 'before-migration';
```

The clause follows the table (or view) name and precedes its alias.

- `TIMESTAMP` takes an ISO 8601 date and time with a time zone (`Z` or `±hh:mm`) and up to six fractional digits. It selects the newest commit whose `time_us` is at or before that instant (commit times strictly increase). An instant after the head reads the head. An instant before the oldest retained commit is an error.
- `SNAPSHOT` takes a manifest id as listed by `history()`; `CHECKPOINT` a name created with `LocalStore::createCheckpoint` (local stores only).
- The whole statement reads one snapshot. Several tables may carry the clause if they resolve to the same snapshot; mixing tables with and without it is rejected (v1 restriction), as is a clause on a subquery or table-valued function. Tables, columns, indexes, collations and views come from the catalog of that snapshot, so tables dropped or altered since still read correctly.
- Only `SELECT` (including CTEs, joins, subqueries, aggregates and `EXPLAIN`). The clause inside `INSERT … SELECT`, `UPDATE`, `DELETE`, `CREATE VIEW` or `CREATE TABLE … AS` is an error, and no view or trigger definition can contain it.
- It works in autocommit and inside an open transaction; pending writes of the transaction are neither visible to the past read nor affected by it. It takes no writer lock.
- **Garbage collection:** the statement holds the same shared maintenance lease as any reader, so collection cannot remove its blocks mid-query, but it does not keep the snapshot alive afterwards. Collection keeps only the newest `retain` commits and the history back to each checkpoint; a collected snapshot, or a timestamp older than the retained history, fails with `Snapshot not available: history was collected (see checkpoints and collectEvery)`. Create a checkpoint, or use `collectEvery: 0`, for history you want to read later.

To find snapshots use `Database::history(int $limit = 100)` (Python `Database.history(limit=100)`): newest first, a list of `['snapshot', 'parent', 'time_us', 'time', 'tx']` (`time` is the ISO 8601 UTC time; `tx` is the transaction id, or the ids of a group commit joined by commas). It stops where history was collected. The same list is available in SQL as `SELECT * FROM grugletdb_history(100)` (columns `snapshot, parent, time_us, time, tx`; the limit is optional) and from the command line as `php -n bin/grugletdb.php history DATABASE_DIR [LIMIT]` / `python -m grugletdb history DATABASE_DIR [LIMIT]` (JSON). `grugletdb_history` always reports the current history, also inside a time travel statement.

### Incremental CSV journal

`openSql(..., journal: '/audit/journal', journalSync: false)` and `openDatabase(..., journal:, journalSync:)` (Python: `open_database(..., journal=, journal_sync=)`; or `Database::attachJournal(dir, sync)` / `attach_journal`) append every committed transaction to a CSV journal after the commit is published. The directory must be outside the store; commits never fail or wait because of it (`Journal::stats()` reports `errors` / `last_error`). Disabled by default with no code loaded. CLI: `journal-verify`, `journal-replay`. See [JOURNAL.md](JOURNAL.md).

### Cost of many small commits

Every statement outside a transaction is its own commit. Measured on Linux (WSL2) with the default `openSql` settings, 10,000 single-row `INSERT` statements in autocommit took:

| Store | Time | PHP memory |
|---|---|---|
| `MemoryStore` | 11 s | 52 MB |
| `LocalStore`, `durable: false` | 26 s | 5 MB |
| `LocalStore`, durable | about 16 ms per statement (2,000 statements: 31 s) | 5 MB |
| `MemoryStore`, one transaction for all 10,000 | 1.6 s | 14 MB |

- `MemoryStore` is never garbage-collected, so every commit leaves a snapshot behind and memory grows by about 5 KB per commit. Many writes to a `MemoryStore` (tests, imports) should be grouped into transactions, or the default PHP `memory_limit` of 128 MB will be reached after about 25,000 commits.
- The cost of a commit grows slowly with the size of the database and the number of commits.
- A durable commit waits for the disk, so a bulk load in autocommit is bound by fsync latency. Load data inside `BEGIN … COMMIT` (or `transaction()`) in batches of a few hundred to a few thousand rows.
- Smaller `collectEvery` and `retain` values make this slower: with `collectEvery: 16, retain: 4` the same 10,000 statements on a non-durable `LocalStore` took over 80 s.

## Key-value and maintenance

```php
$engine = GrugletDB\openDatabase('lsm-o1', $store, 0);
$tx = $engine->begin();
$tx->put('app:key', 'value');
$tx->commit();
```

Use a separate database for raw key-value examples to avoid accidental modifications of SQL internal keys. `get`, `put`, `delete`, `range`, `rows`, `rollback`; `range` is half-open. Maintenance: `compact`, `collect`, `GrugletDB\Integrity::check`, `BackupRepository::capture/restore`. Local backup repository must be separate, same identity domain. Do not use archive directory as live SQL database. `DomainMigration::copy` rekeys a snapshot to a new destination; no in-place cutover. See OPERATIONS.md.

## ADOdb

```php
require_once '/path/to/adodb.inc.php';
require_once __DIR__.'/../src/GrugletDB.php';
require_once __DIR__.'/../drivers/adodb/register.php';
$db = ADONewConnection('grugletdb');
$db->configureStore(fn($path) => new GrugletDB\LocalStore($path), 'lsm-o1');
$db->Connect('/private/data');
$db->Execute('CREATE TABLE IF NOT EXISTS t(id INTEGER PRIMARY KEY, name TEXT)');
$db->Execute('INSERT INTO t(name) VALUES (?)', ['example']);
```

Driver uses ADOdb documented external factory hook. The driver classes are `ADODB_grugletdb` and `ADORecordSet_grugletdb`; `databaseType` is `grugletdb`. No vendor source modifications. Persistent result caching disabled. UnknownCommit throws rather than returning a normal false. Examples in examples/.

Driver features for applications written for ADOdb's SQLite drivers:

- **Sequences.** `GenID($name, $startID = 1)`, `CreateSequence($name, $startID = 1)`, `DropSequence($name)`. A sequence is a one-row table named `$name` (`[A-Za-z_][A-Za-z0-9_]{0,63}`) changed by `UPDATE … SET id = id + 1` on a second connection to the same store, so the number survives a rollback of the caller's transaction, a reopen of the database and any number of concurrent processes: competing commits are serialised by the commit check and the loser retries. `GenIDBlock($name, $count, $startID = 1)` takes `$count` consecutive numbers in one commit and returns the first; for bulk loads, reserve the block before `BeginTrans()`. Unused numbers are lost. The first number is `$startID`; a later `$startID` is ignored. A name that is not a sequence table makes `GenID()` return `false`.
- **Dates.** `BindTimeStamp()` and `BindDate()` return `Y-m-d H:i:s` / `Y-m-d` text, which SQLite's date functions read back, and `null` for an empty value. Accepted inputs: ISO text (a time zone offset is converted to PHP's default zone), `DateTimeInterface`, Unix timestamps (int or digit string), ADOdb's 14-digit `YmdHis`. An invalid date returns `false` and sets `ErrorMsg()`. `DBDate()`/`DBTimeStamp()` give the quoted forms (`'null'` when empty); `$sysDate`/`$sysTimeStamp` are `date('now','localtime')` / `datetime('now','localtime')`.
- **`SET NAMES`.** `SET NAMES x`, `SET CHARACTER SET x` and `SET CHARSET x` (optionally with `COLLATE`) succeed without running anything when `x` is `utf8`, `utf8mb3`, `utf8mb4`, `utf-8` or `default`, and fail for any other charset, because GrugletDB stores UTF-8 only. `SetCharSet()` follows the same rule; `GetCharSet()` returns the current name.
- **Metadata.** `MetaColumns()` keeps the declared case, reports `VARCHAR(50)` as type `VARCHAR`, `max_length` 50 (and `scale` for `DECIMAL(10,2)`), defaults as text (`CURRENT_TIMESTAMP` for expression defaults); `MetaPrimaryKeys()`, `MetaIndexes()` and `MetaType()` (letters `C X B D T L I N`) follow ADOdb's conventions.
- **Data dictionary.** The driver reports the data provider `sqlite`, as ADOdb's own `sqlite3` driver does, so `adoSchema` (and Camila's `create_table()`) get ADOdb's SQLite dictionary with no copying: `INTEGER`, `DATETIME`, `TEXT` and `PRIMARY KEY AUTOINCREMENT`, the same DDL as on SQLite, but no statements for `DROP COLUMN` or `RENAME COLUMN`. For those, call `$db->NewDataDictionary()`, which returns the GrugletDB dictionary; or copy `drivers/adodb/datadict-grugletdb.inc.php` (with `TypeMap.php`) into ADOdb's `datadict/` folder. `SQLDate()` supports the letters `Y y m d D H h i s A a Q w` and `\` escapes. The GrugletDB dictionary, unlike ADOdb's SQLite one, returns real `ALTER TABLE … DROP COLUMN` and `RENAME COLUMN` statements. `AlterColumnSQL()` returns nothing: SQLite semantics cannot change a column type.
- **XML schema.** `$db->ExtractSchema($indent = '  ', $prefix = '')` writes the ADOdb xmlschema 0.3 layout (`<table>`, `<field type size>`, `<KEY/>`, `<NOTNULL/>`, `<AUTOINCREMENT/>`, `<DEFAULT value/>`, `<DEFTIMESTAMP/>`, `<index><UNIQUE/><col/></index>`) without the ADOdb library; `$db->CreateFromSchema($xml)` runs such a document in one transaction. ADOdb's own `adoSchema::ExtractSchema()` and `ParseSchemaString()` also work on the driver (tested with ADOdb 5.22.12). Table names are the lower-case names GrugletDB stores.

## Encryption

`Aes256Gcm`, `KeyEnvelope` and `GcmBudget` are available through the native bootstrap. Use `GRUGLETDB_*` configuration variables. Use `bin/grugletdb` for local maintenance. The S3 and AWS KMS classes are not part of the native bootstrap: see `docs/remote/README.md` in the Source Edition.

### Query planning

`$db->query('EXPLAIN QUERY PLAN SELECT id FROM t WHERE code=?', ['x'])` returns rows with `id`, `parent`, `notused`, `detail`, describing the simple SELECT execution path. These strings are diagnostic, not SQLite-compatible plan IDs or a stable machine interface. The operation validates the simple SELECT and evaluates necessary planning constants, but does not execute projections or scan table rows. Subqueries, joins, aliases that use the advanced executor, grouping and DML are explicitly rejected for EXPLAIN in this candidate. An explicit transaction remains open; outside a transaction the read snapshot is rolled back. `Result.plan` is still available for actual execution. Query plans can change across releases. SQL without explicit ORDER BY has no guaranteed result order.

`Transaction::range($lo, $hi, $reverse = false)` registers the full half-open range even if only a few rows are consumed. Binary storage scans in the requested direction.

### Advisory planner statistics and bounded sorting

With the default `lsm-o1` profile no command is needed to choose between indexes. When a `WHERE` can use more than one of them, or an index and a rowid range, the planner counts the entries each lookup would read on the transaction's snapshot, in samples of at most 32, 256 and 4096, and leaves the first choice only for one that costs less than half. The counts follow the data immediately, are never stored, so reading writes nothing and concurrent writers share no statistics key, and are not reads of the transaction: they add no conflict. A statement with a single usable index does not count anything. The cost is at most a few thousand index entries per lookup; every lookup of a join or of a correlated subquery chooses for its own values. The order of rows without `ORDER BY` can differ with the index chosen.

`$db->execute('ANALYZE customers')` collects exact counts from the current transaction's table and index ranges, and stores advisory statistics in its schema. Only `ANALYZE table_name` is supported; no global/index-qualified ANALYZE or sqlite_stat1 system table. It is a write statement and follows normal transactional rollback, savepoints and optimistic conflicts. It does not update data rows. Re-run after substantial data changes; DDL creating/dropping an index clears the estimates.

Simple SELECT and its EXPLAIN can use valid estimates to prefer a selective secondary index or table scan. ROWID point lookups and full non-NULL UNIQUE access retain their existing priority. Joins, `UPDATE` and `DELETE` do not use `ANALYZE` estimates; they use the samples above. For non-aggregate, non-DISTINCT simple SELECT with a required sort and positive LIMIT + nonnegative OFFSET <= 1024, the executor may retain only the best rows using a stable bounded heap. It still scans/evaluates the complete eligible source; the diagnostic plan reports `USE BOUNDED TOP-N SORT FOR ORDER BY`. Materialized result estimates remain capped.


### Cooperative local contention control

```php
// Acquire the complete set of application keys BEFORE opening a transaction.
// This example assumes a pre-existing account table and a retry policy outside
// this callback. Bind application keys consistently among all participants.
$store->withKeyLocks(['account:10', 'account:20'], function () use ($db) {
    $db->beginTransaction();
    try {
        $db->execute('UPDATE account SET balance=balance-? WHERE id=?', [10, 10]);
        $db->execute('UPDATE account SET balance=balance+? WHERE id=?', [10, 20]);
        $db->commit();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
});
```

`withKeyLocks` is a LocalStore-only cooperative callback API, not a row-locking SQL statement. It accepts a nonempty list of 1–256 strings (at most 1 MiB per key); hashes them to the historical 256 lock stripes in the current identity domain; deduplicates stripes and acquires them in sorted filename order. `withKeyLock` shares the same implementation. Locks are released on callback exit, exception or process termination. Collision of unrelated keys may cause benign extra serialization. Never nest lock sets (even through another LocalStore instance or database in the same process), acquire them from within an open transaction, fork with held locks, or perform arbitrary lock-file removal. Blocking flock does not guarantee fairness or a timeout. Keep callbacks short; all cooperating writers must use the same logical keys, database and encryption domain. Nonparticipating writers are still governed by OCC; conflicts can occur and require safe retry of a known abort. Never blindly retry UnknownCommit. No automatic retries or side-effect management are provided by the lock helper. Not available on remote object storage or unqualified shared filesystem profiles.

`$store->keyLockMetrics` contains process-instance `sets`, `stripes` and cumulative `wait_ns` (includes lock-open overhead). `$engine->compactionMetrics` reports successful binary merge `published`, `input_runs`, `input_records`, `output_records`, `max_input_records`; counts include tombstones as stored, not only live rows. It excludes failed/orphan output and is not a durable or multi-process aggregate. Automatic local tiered selection for thresholds >=8 uses a bounded fallback when no similar-size group exists; manual `compact()` remains full compaction. Threshold 0 disables automatic maintenance; thresholds 2–7 keep their prior behavior. See ADR-035.

### Local performance controls

```php
$store = new GrugletDB\LocalStore('/private/data',
    compactionByteBudget: 8 * 1024 * 1024,
    adaptiveLocalGroup: true);
$db = GrugletDB\openDatabase('lsm-o1', $store, 32);
```

Both options are trailing named constructor arguments and default to 8 MiB / true. Pass `0` / `false` to disable the respective policy for controlled comparisons. O1 enables group commit on capable local stores; large requests retain individual publication. The positive integer budget is a soft input-file-byte budget, not an output/physical I/O/memory limit. Negative budgets are invalid. It applies only to tiered maintenance on coordinated local binary engines at thresholds >=8; manual `compact()` remains a full merge. `storedRunBytes()` is a local planning helper requiring an active maintenance lease. Byte counters in `$db->compactionMetrics` (`planned_input_bytes`, `max_planned_input_bytes`, `byte_budget_exceeded`) cover successful byte-aware compactions only; previous record counters cover all successful binary merges. Zero byte counters may indicate the feature was not enabled, not zero I/O.

`adaptiveLocalGroup` adjusts only the requested collection delay for queued local commits; uncontended direct commits bypass queue collection, and lone queued commits request no sleep. `$store->groupMetrics` adds cumulative `collection_windows`, `requested_wait_us`, `collected_requests`, `collected_bytes` (sealed request-file bytes), and `max_collected_requests`. These include attempts that later conflict/resolve, exclude direct commits from collected-request counters, and do not measure actual sleep or physical writes. Sum counters across workers but take the maximum of maxima. No guarantee of throughput improvement or latency bound. S3 and distributed operation are unaffected; see ADR-036.

## Operational APIs (local experimental)

- `LocalStore::forInspection(string $dir, ?EncryptionProvider $encryption=null): LocalStore`: existing store, read-only operations, existing locks, no repairs.
- `Operations::inspect(LocalStore $store, string $level='health', int $limit=100000): array`: `health`, `inspect`, `quick`, `verify`; reports schema 1. Use an inspection store for non-mutating semantics. `StorageBusy` indicates lock contention. `quick`/`verify` require binary engine. See operational runbook for limitations.
- `Operations::transactionStatus(LocalStore $store, string $id, int $limit=100000): array`: use a normal durable local store; may perform fsync and recovery marker repair, never resubmits; committed/not_found/unknown. It does not certify safe retry.
- `Operations::metrics(Database $db): array`, `Operations::prometheus(Database $db): string`; SQL `Connection::metrics()` and `Connection::prometheusMetrics()`: redacted process-instance telemetry. No remote operational qualification, no daemon.

## API compatibility boundary

The native PHP bootstrap, documented SQL/transaction methods and official ADOdb bridge are the reference interfaces. Internal classes, planner output, caches, queue records and maintenance implementation details are not stable extension APIs. The O1 profile with block packing is the default; do not open it using legacy profiles. Persisted compatibility is limited to the tested manifest fixtures and documented admission rules; no automatic migration or independent writer guarantee. No beta API freeze is declared by this documentation.

## SQL frontend selection

The optional trailing named argument `dialect:` to `openSql()` accepts a trusted `GrugletDB\\Sql\\SqlDialect` implementation. The default `SQLiteDialect` delegates to the existing parser without altering its AST, binding rules, or semantics. A connection selects one frontend for its lifetime; prepared statements and the per-connection cache use it consistently. `dialectName()` identifies the frontend, not a compatibility certification. The existing execution AST is the transitional internal representation, not a frozen public interchange format. Persisted catalog SQL and internal view parsing remain SQLite-compatible. Custom frontends must lower their input to that representation and produce native-readable catalog SQL; no arbitrary AST from untrusted input is supported. The restricted alternate frontend is described below; neither a complete MySQL/PostgreSQL grammar nor independent type semantics is implemented. The existing SQLite-compatible evaluator remains authoritative.

### Execution representation and native semantics

Prepared statements now hold a StatementIR v1 wrapper with checked operation and parameter metadata; the underlying execution tree is preserved exactly. This is not a complete nested AST validator or portable wire format. SemanticProfile exposes the fixed native comparison, coercion and collation rules to the evaluator and connection planner. FunctionRegistry owns the closed scalar/aggregate metadata. Alternate semantic profiles are not selectable: catalog affinity, constraints, ordered keys and all remaining execution paths must first be audited together. The underlying Values implementation and persisted bytes are unchanged.

### MySQL-inspired syntax subset

Select `new GrugletDB\Sql\MySQLDialect()` through the optional dialect argument. Its name is mysql-subset. It recognizes START TRANSACTION, backtick identifiers, positional ? bindings, doubled single quotes and the native LIMIT offset,count syntax; other accepted shared SQL retains native semantics, not MySQL type, collation, function, locking or error semantics. Reject executable comments, hints, ambiguous quoting, backslash escapes, named binds, INSERT IGNORE, REPLACE, AUTO_INCREMENT, ON DUPLICATE KEY UPDATE and selected incompatible syntax rather than approximating their semantics. The lexer guard is deliberately conservative, not a complete MySQL grammar or security boundary. Do not use this frontend as a drop-in MySQL replacement. No new persisted format or semantic profile.

### SQL-92 entry syntax subset

Select `new GrugletDB\Sql\Sql92Dialect()` through the optional dialect argument. Its name is sql92-entry. It rewrites SQL-92 spellings into the native syntax and then runs the native engine, so types, coercions, collation, NULL handling and function semantics stay native (SQLite-style dynamic typing); it is not a conforming SQL-92 implementation and carries no certification. It adds: `START TRANSACTION`, `BEGIN|COMMIT|ROLLBACK WORK`; `CHAR_LENGTH`/`CHARACTER_LENGTH`/`OCTET_LENGTH`; `SUBSTRING(x FROM a [FOR b])`; `TRIM([BOTH|LEADING|TRAILING] [c] FROM x)`; `POSITION(a IN b)`; `DATE`, `TIME` and `TIMESTAMP` literals (format checked); `= ANY|SOME (subquery)` and `<> ALL (subquery)` (rewritten to `IN`/`NOT IN`) and every other quantified comparison `<|<=|>|>=|=|<> ALL|ANY|SOME (subquery)` with exact three-valued logic (empty set: ALL true, ANY false; correlated subqueries supported); `JOIN ... USING (cols)` and `NATURAL [INNER|LEFT] JOIN` (resolved against the columns when the SELECT runs: the merged column is listed once, first, in `*`, and a bare name no longer sees the right-hand copy); `RIGHT|FULL [OUTER] JOIN ... ON` (also with `USING`/`NATURAL`: the merged column is `COALESCE` of both sides, listed first in `*`; the joined table is read once, no index probe, and a WHERE term is never pushed to the first table); `UNION|INTERSECT|EXCEPT [ALL] CORRESPONDING [BY (cols)]` (both sides cut down to the columns they share by name, or to the `BY` list, in the order of the left side; an error if there is none); `FETCH FIRST|NEXT [n] ROW|ROWS ONLY`; updatable views (`INSERT`/`UPDATE`/`DELETE` on a view that reads one table, without join, grouping, `DISTINCT`, compound, `WITH` or `LIMIT`: the statement runs on the base table, only plain columns can be written, a computed column can only be read; native statements still treat views as read-only) with `CREATE VIEW ... WITH [CASCADED|LOCAL] CHECK OPTION` (a row written through the view must satisfy its `WHERE`; refused for a view that is not updatable; stored as a flag in the view member); and `DROP TABLE|VIEW ... RESTRICT|CASCADE` (RESTRICT refuses while a view depends on the object, CASCADE drops the dependent views). `SUBSTRING` and `TRIM` follow the native `SUBSTR` and `TRIM`, so out-of-range positions differ from SQL-92. Unsupported and rejected with an error: quantified comparisons with a row on the left or a value list instead of a subquery, quantified comparisons and `NATURAL`/`USING` inside `CREATE`/`ALTER` (a stored view or constraint is re-read by the native parser), `DROP TABLE ... CASCADE` of a table that a foreign key references (still refused), `DROP` of other objects with `RESTRICT|CASCADE`, `RIGHT|FULL JOIN` inside `CREATE`/`ALTER`, `CORRESPONDING` in a recursive query, `CREATE SCHEMA|DOMAIN|ASSERTION|TEMPORARY TABLE`, `GRANT`/`REVOKE`, cursors, `SET TRANSACTION`, the user functions (`USER`, `CURRENT_USER`, ...) and bit-string literals. SQLite-only statements (`PRAGMA`, `EXPLAIN`, `ANALYZE`, `VACUUM`) and conflict clauses (`INSERT OR ...`, `ON CONFLICT`) are rejected. No new persisted format or semantic profile. `tests/sql/sql92_dialect.php` and `spec/conformance/sqldialect_cross.py --sql92` (about 20,000 statements) keep PHP and Python identical.

### Frontend qualification matrix

| Capability | SQLite frontend | mysql-subset frontend |
|---|---|---|
| Native execution semantics | Yes | Yes, same profile |
| Shared SELECT/DML/DDL subset | Yes | Yes, guarded subset |
| START TRANSACTION | No | Lowered to BEGIN |
| Backticks, positional ?, LIMIT offset,count | Yes | Yes |
| Named or numbered parameters | Yes | Rejected |
| MySQL INSERT IGNORE / AUTO_INCREMENT / ON DUPLICATE KEY UPDATE | Not MySQL semantics | Rejected |
| Vendor-specific MySQL coercion, collation, locking | No | No |
| PostgreSQL frontend | Not implemented | Not implemented |

Qualification covers lossless shared AST, transaction lowering, sequential reopening and mutation by both frontends on memory and local packed/O1 stores, savepoints, constraints, views, indexed comparisons and typed result parity. This tests the same PHP executor, not independent writers or a real MySQL server. The semantic profile remains fixed; IR is transitional, not a stable wire protocol. No storage format change.
