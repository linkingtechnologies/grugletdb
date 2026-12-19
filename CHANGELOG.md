## Unreleased

- **Fixed (Python, S3):** a direct commit that finds the writer fence held by a group-commit leader gave up after 100 short retries (about 1.5 s), so under load on a slower endpoint (moto) it could fail with CAS retry budget exhausted while the other writers were healthy. It now keeps retrying until both 100 attempts and 60 s have passed (publish(build, max_retries=100, max_wait=60.0)). s3_cross.py --moto now passes.

- **Changed (layout):** the xperimental/ folder is gone. The S3, AWS KMS and NFS code is now src/Remote/ (still marked EXPERIMENTAL in each file, in docs/remote/README.md and in the support matrix) and is autoloaded on first use by src/GrugletDB.php; src/Remote/Remote.php replaces xperimental/distributed.php as the eager loader. Tests moved to 	ests/remote/, the operator commands and lab files to 	ools/remote/, the guides to docs/remote/, the examples to xamples/. The PHP Edition and the Composer package now include src/Remote/.

- **Added (CI):** `.github/workflows/python.yml` (fast static checks on every push: `composer validate`, release manifest, baseline, byte-compile; and the Python-against-PHP cross tests on Linux and Windows with Python 3.10, 3.12 and 3.14, plus the S3 loopback cross test on Linux) and a `python-engine` job in `sql-conformance.yml` that runs the SQL corpus, the SQLite 3.40.1 differentials, the PHP-OpenSSL worker scripts, `sql_corpus.py` and SQLLogicTest select1–5 on the Python engine. All third-party actions are now pinned to commit hashes (tag kept as a comment). Not yet executed on GitHub.

- **Added (tests):** the whole PHP-driven SQL corpus can run on the Python engine: `tests/sql/runner.py` and `case_runner.py` mirror the PHP runners' JSON interface, and `tools/run-sql-on-python.py` runs every `tests/sql/*.py` script with them (via `tests/sql/python_engine/sitecustomize.py`). Passing on Windows: frozen SQLite 3.40.1 reference (core, indexes, joins, plain and encrypted), differential, ordered-scan, planner, statistics, fuzz, index count/distinct, alter/constraints, application (per-statement reopen) and the stdlib-SQLite subset. Scripts that need SQLite 3.40 (printf, upstream, lookups, timezones, the corpus and SQLLogicTest) were run in a Debian bookworm container (Python 3.12, SQLite 3.40.1) with the same shim: `printf_differential` (4000 statements), `upstream` (2305), `lookups` (3416) and `timezones` (11550 values) show 0 differences; `tests/conformance/sql_corpus.py` passes 1659 of 1659 and SQLLogicTest select1–5 passes 9706 of 9706, all with `--adapter "python tests/sql/runner.py"`. The shim forwards `-d date.timezone=` to the Python engine. Only the PHP-OpenSSL worker scripts remain unrun on the Python engine.

- **Changed (Python):** automatic tiered compaction is now on by default, like PHP: `open_database(..., compact_threshold=32)` (0 disables; values below 8 do nothing). It runs after a write commit with PHP's `CompactionPolicy` (`select`/`selectAdaptive`, ported and cross-checked on random run lists by `spec/conformance/compaction_cross.py`, which also has PHP `Integrity::check` accept the compacted store); errors only set `maintenance_error`. `tools/bench.py --compact N` sets it. The portable-backup restore target keeps it off. Fewer file opens per write commit (16 to 10 in a local store): freshly written objects are cached instead of re-read, HEAD is opened once, and the compaction check reuses the committed head.

- **Performance (Python):** an LRU cache of block and pack bytes (16 MiB, `BinaryLsm(cache_bytes=...)`), a cache of the last 8 snapshot states, a cache of decoded blocks (128) and of decoded Bloom filters, a faster `decode_block` and an early stop of range reads. On 20,000 rows indexed point reads went from 17/s to about 540/s and reads by primary key from 510/s to 850/s. Formats are unchanged.

- **Added (Python):** `grugletdb.sql.integrity.check`, a port of `Integrity::check` (cross-checked against PHP, with injected faults, by `spec/conformance/integrity_cross.py`); portable backup verification now uses it. The Python S3 `get` refuses objects scheduled for online GC, like PHP. New `examples/s3.py`. New `BinaryLsm.verify_state` (physical check of runs, blocks, Bloom filters and packs, as PHP `verifyState`).

- **Removed (experimental, PHP):** all S3 protocol versions except v9 (`GrugletDB-s3-v9`, `grugletdb-control-v6`). The constructor flags `coordination`, `queue`, `automaticReaderPins`, `retainedHistory`, `writerAdmission`, `recoverableGc`, `generationAware` and `onlineGc` are gone (always on), as are the raw object cache, fence-based rebuild/evacuation, the v1-v8 tools (`s3-barrier`, `s3-retention`, old `s3-gc`) and their tests; `s3-gc-v9` is now `s3-gc`. Older stores are rejected, with no migration.
- **Fixed (experimental):** `S3Store::lifecycleTransactionStatus` rejected real manifests (accepted formats 1-3 instead of 4).

- **Added:** `ANALYZE table` in the Python implementation (`plannerstatistics.py`); the statistics it stores are byte-identical to PHP's (new case `tests/sql/cases/analyze.sql`, checked by `sqlengine_cross.py` including the final store). As in PHP, any later change to the table's schema drops them.
- **Added:** `spec/conformance/mixed_writers.py`: PHP and Python processes commit SQL transactions to the same store at the same time (shared and per-worker counters, unique log rows, retry on `Conflict`, PHP automatic compaction and GC included). No update is lost, `Integrity::check` accepts the store and both runtimes read the same data (up to 3+3 workers and 1,280 transactions), also with workers killed mid-run (`--kill`). This covers the plain `lsm-o1` engine with Python committing directly; on Linux (Ubuntu 22.04, PHP 8.4) the PHP workers use local group commit, so PHP group-commit writers are verified to coexist with Python writers. Python does not join the group queue.
- **Added:** `MySQLDialect` in the Python implementation (restricted MySQL-inspired frontend, same accepted subset and error messages as PHP). `spec/conformance/sqldialect_cross.py` compares ASTs and errors on about 20,000 statements and replays `tests/sql/mysql_dialect.php` over a Python store.
- **Removed:** dead pre-v9 code from the PHP S3 store and from `DistributedControl` (control formats v1-v5, legacy HEAD path, retirement lists, replica publication, stalled-fence recovery); `DistributedControl::initial()`/`decode()` now handle only control-v6. Also removed: `RemoteMaintenance` (`rebuildCurrent`), `Database::evacuateRemoteHistory`, `Database::commitFencedBatch`, `RemoteGarbageCollector::apply`, and the `revoke`, `recover-observed`, `evacuate` and `rebuild-current` commands of `s3-queue.php` (all unreachable on v9).
- **Added (experimental):** Python S3 v9 client (`grugletdb.storage.s3`, optional framed range packs): writer admission, reader pins, checkpoints, physical object generations; spec/conformance/s3_cross.py checks it against PHP (also `--moto`, and `--port` for RustFS). It replaces the earlier Python S3 v1/v3 support, which is removed. The explicit GC cycle (`gc_plan`, `acquire_gc_barrier`, `begin_gc_intent`, `sweep_gc_target`, `finish_gc_intent`, conditional DELETE) is ported with a plan byte-identical to PHP's; lifecycle recovery (status, inventory, transaction status, Prometheus gauges, recovery plan, apply, reconcile) is ported too, with reports and plan identical to PHP's; the portable backup (`grugletdb.storage.portable`: capture, verify, restore, reconcile, recovery witness) is ported with archives and witnesses identical to PHP's and cross-restored; the group-commit queue is ported too (opt-in `group_commit=True`): byte-identical requests, receipts and batch manifests (`txs`), PHP and Python leaders drain each other's requests, `Database.committed` returns None while a request is pending. s3_cross.py also covers Python commits followed by a full PHP GC cycle (object generation 2), Python keep committing afterwards (also from a handle opened before the GC); the loopback mock now supports conditional DELETE.
- **Added (experimental):** S3 backend in the Python implementation (grugletdb.storage.s3, uncoordinated storage mode only). spec/conformance/s3_cross.py checks PHP and Python on one prefix against the loopback mock, including concurrent writers, SQL and encryption.
- **Added:** spec/conformance/explain_cross.py compares `EXPLAIN QUERY PLAN` output (plan strings and errors) between PHP and Python; identical on 50 statements.
- **Added:** spec/conformance/ast_grammar.py; docs/STORAGE_FORMAT.md now contains the full SQL AST grammar (expression nodes and select objects) and the checker verifies the corpus against it.
- **Added:** AES-256-GCM encryption in the Python implementation (grugletdb.storage.encryption, open_database(..., encryption=...), optional extra cryptography, POSIX GcmBudget). spec/conformance/encryption_cross.py checks that PHP and Python open each other's encrypted stores and envelopes.
- **Added:** garbage collection in the Python implementation (`Database.collect`, `LocalStore.collect`, automatic GC with `collect_every`, checkpoint pins respected, stray temporary and group-queue files removed). `spec/conformance/gc_cross.py` checks that Python and PHP delete the same objects on the same store; the mixed writers test now runs Python workers with automatic GC.
- **Changed:** the Python `LocalStore` keeps a bounded cache (4 MiB) of identity-checked objects, as the PHP engine does for blocks; contended transactions were about ten times slower without it.

- **Removed: one storage format.** Manifest formats 1-3 (`runs`, v2 `run_refs`, `run_entries`), the non-O1 index layout (`sql:x:`), `Database::upgradeManifest` and the `upgrade_manifest` CLI command are gone; the engine names `lsm-binary`, `lsm-group`, `lsm-packed` and `lsm-o1` are aliases of the same format-4 / O1 engine, now also usable on S3. Older databases cannot be opened; there is no migration.
- **Added:** building blocks for a second implementation: `Bytes`, `CanonicalJson`, `RunDescriptor`, `Clock` (`SystemClock` / `DeterministicClock`), and `Transaction`/`RemoteHistory` split out of `Database`; an independent Python reader (`python/grugletdb/storage/reader.py`) with a PHP-to-Python cross-test (`spec/conformance/cross_read.py`); the Python reader now also reads SQL (catalog, rows, views, O1 index rebuild: `python/grugletdb/storage/sqlreader.py`, `cross_sql_read.py`), and a Python canonical JSON encoder is cross-checked against PHP (`canonical_json.py`, `canonical_cross.py`); a Python key/value writer (`python/grugletdb/storage/writer.py`: put, commit with optimistic concurrency, full and slice compaction, local store with commit lock and compare-and-swap of HEAD) produces byte-identical stores to PHP under a deterministic clock and the two continue each other's stores (`cross_write.py`, `lock_interop.py`).

- **Added:** the SQL core of the Python implementation in `python/grugletdb/sql/` (values and conversions, `printf`, lexer, parser, date functions, expression evaluator), each cross-checked against PHP (`sqlcore_cross.py`, `sqlparse_cross.py`, `sqldate_cross.py`, `sqleval_cross.py` in `spec/conformance/`, run by `tools/test-core.sh`). The storage-bound SQL layer is ported too (`connection`, `queries`, `advancedselect`, `catalog`, `constraints`, `views`, ...): `sqlengine_cross.py` runs every script of `tests/sql/cases` in PHP and in Python and compares results, errors and the final key/value content of the store byte for byte (33/33 scripts), and `sqlengine_read_cross.py` has Python read databases written by PHP (1025 read statements). Plan strings, `ANALYZE`, the MySQL frontend, encryption and S3 are not ported.
- **Changed:** views are stored with the canonical JSON encoder, so `/` is no longer escaped as `\/` in a view body; views written by earlier alphas still read.
- **Windows:** part of the intended first Beta, without any power-loss guarantee. A commit now waits up to about two seconds for a file that another program holds open, then fails with `StorageBusy`, having published nothing; before, it reported an unknown outcome. Garbage collection leaves a held file for the next time. New test `tests/storage/held_files.py`; the soak runs on Windows and takes `--engine`; the Windows workflow runs on every push and fills a small volume of its own. Linux behaviour is unchanged.
- **Added:** a manual workflow, "Windows check", and `tools/test-windows.py`, which runs every test on Windows and states which ones, or which parts, cannot run there: key files and the GCM budget ledger (POSIX permissions), the local group queue (there is none), Linux fault injection, and the comparisons that accept only SQLite 3.40.1. Windows remains for development only.
- **Fixed in the tests:** `tests/sql/savepoints.php` and `transactions.php`, which no script runs, failed since `lsm-o1` became the default; process tests no longer use calls that only Unix has; one date statement that newer SQLite releases round differently is compared with the reference release only.
- **Documentation:** the support boundary of the intended first Beta, `0.1.0-beta.1` (not released), with its declared limits, the existing evidence and a short BETA-QA checklist. Encryption, the alternate frontend, distributed storage and interoperability stay experimental.
- **Indexes are chosen from the data, without `ANALYZE` (`lsm-o1`).** When more than one index, or an index and a rowid range, can answer a `WHERE`, the planner counts a bounded sample of each and leaves the first choice only for one that reads at most half as much. Nothing is stored or written, and the counts are not reads of the transaction. A query whose first declared index matched most of the table, run for each row of another, went from about 9 s to under 0.1 s in a 3,000-row test.
- **Removed:** the prototype engines `cow-tree`, `lsm-runs` and `lsm-prepared`, which no default, tool or SQL path used, with their fallback without reverse reads; `tools/test-alpha.sh` (use `tools/test-core.sh`). Databases written with those engines can no longer be opened. Their regression coverage now runs on the binary engine.
- **Group commit under concurrent writes.** A served writer no longer waits for the queue gate to remove its own files (the leader withdraws each request after publishing its result), and reads made on the head a group extends are not looked up again. In alternated trials on two machines, loading in batches of 100 rows was 1.4 to 1.5 times as fast, 16 inserting processes did 1.1 to 1.4 times the inserts per second, a lone writer saved 0.3 to 2.3 ms per statement, and 4 processes showed no difference.
- **Added:** `benchmarks/profiles.py`, one SQL workload on every storage profile and on SQLite WAL, which reports times only if every profile returned the same rows. It also measures concurrent inserts, and with `--baseline` alternates two revisions in the same trials; the manual workflow `profile-comparison.yml` runs that on GitHub Actions.

## 0.1.0-alpha.35 — SQLite-compatible SQL for Camila and a clean reference

- **SQL compatibility with SQLite (for the Camila PHP framework).** Semantics follow SQLite 3.40.1, not its file format; see `docs/SQL_COMPATIBILITY.md`. New: text, real and composite primary keys in every statement (already partly present); correlated subqueries and correlated `EXISTS` at any depth; subqueries in `UPDATE`/`DELETE`/`INSERT`; derived tables and `VALUES` in `FROM`; `INTERSECT`/`EXCEPT`; `WITH RECURSIVE` and `WITH` before DML; `INSERT OR IGNORE`; `CREATE TABLE … AS SELECT`; `ALTER TABLE … RENAME TO / RENAME COLUMN / DROP COLUMN`; `WITHOUT ROWID` (accepted); collations `BINARY`/`NOCASE`/`RTRIM` (columns, `COLLATE`, ordering, grouping, `DISTINCT`, unique constraints, indexes); `GLOB`, `LIKE … ESCAPE`, `IS [NOT] DISTINCT FROM`; `group_concat`, `total`, `count()`; SQLite's rule for bare columns in aggregate queries; `date`, `time`, `datetime`, `julianday`, `unixepoch`, `strftime` with modifiers; `printf`/`format`, `instr`, `iif`, `quote`, `char`, `unicode`, `zeroblob`, `randomblob`, `last_insert_rowid`, `changes`, math functions and more; `sqlite_master`/`sqlite_schema`, `PRAGMA table_info`, `index_list`, `index_info`, `foreign_key_list`, `table_list`, `user_version` and the `pragma_…()` functions. Result column names now follow SQLite (`count(*)`, `a+1`, declared case of column names).
- New code is in `src/Sql/Queries.php`, `src/Sql/Catalog.php`, `src/Sql/SqlDate.php` and `src/Sql/SqlPrintf.php`; `Lexer`, `Parser`, `Evaluator`, `AdvancedSelect` and `Connection` changed. The SQL executors share one aggregate implementation.
- Catalog counters are stored under two new key families, `sql:q` (creation order for `sqlite_master`) and `sql:v:…` (`user_version`). `Integrity` knows them and checks index tuples with the index collations. Databases written by earlier alphas open unchanged; a database that used the new key families cannot be verified by an older release.
- **Also added:** `UPDATE OR IGNORE/REPLACE/ABORT` (and `NOT NULL`/`CHECK` handling of `INSERT OR IGNORE/REPLACE`), `FILTER (WHERE …)` on aggregates, row values (`(a, b) > (?, ?)`, `IN (SELECT x, y …)`), and `CREATE VIEW` / `DROP VIEW` (`src/Sql/Views.php`; views live under the new key family `sql:w:`, which `Integrity` checks; views are read-only and materialised once per statement). `CREATE TABLE … AS` writes SQLite's `sqlite_master` text, broken over lines from 50 characters of names.
- **Intentional differences:** foreign keys are always enforced (`PRAGMA foreign_keys` reports 1); no window functions, triggers, `TEMP` objects, `OR FAIL`/`OR ROLLBACK`; no random rowid fallback; `localtime` uses PHP's default time zone; recursive CTEs stop at 100,000 rows.
- **ADOdb driver:** persistent, concurrency-safe `GenID()`/`CreateSequence()`/`DropSequence()` (a sequence table changed on a second connection, retried on conflict); `BindTimeStamp()`/`BindDate()`/`DBDate()`/`DBTimeStamp()` in SQLite's text layout; `SET NAMES`/`SET CHARACTER SET` accepted for UTF-8 only and refused for other charsets, plus `SetCharSet()`/`GetCharSet()`; `MetaColumns()` with declared case, sizes, scale and text defaults, `MetaPrimaryKeys()`, ADOdb meta types; a native data dictionary (`drivers/adodb/datadict-grugletdb.inc.php`) with real `DROP COLUMN`/`RENAME COLUMN` statements; native `ExtractSchema()`/`CreateFromSchema()` in the ADOdb xmlschema 0.3 layout. Tested with ADOdb 5.22.12, including `adoSchema`.
- Behaviour change: `MetaIndexes()` lists columns in their declared case, and `MetaColumns()` reports the base type name (`VARCHAR`) with `max_length` instead of the full declared text. Correlated subqueries are no longer rejected (`tests/sql/alter_transactions.php` expected the rejection).
- **Found by real Camila applications** (four SQLite snapshots of one application replayed in both engines, about 53,000 comparisons, the statements in the Camila source, and Camila's own `create_table()` through ADOdb): `PRAGMA table_info` upper-cases the standard one-word types as SQLite does; `sqlite_sequence` is listed in `sqlite_master`, readable and settable by `INSERT`/`UPDATE`/`DELETE` (new key `sql:g`, accepted by `Integrity`); the ADOdb driver now declares data provider `sqlite` like ADOdb's `sqlite3` driver, so `adoSchema` and `newDataDictionary()` use ADOdb's SQLite dictionary (`INTEGER`, `DATETIME`, `TEXT`, `PRIMARY KEY AUTOINCREMENT`) instead of the generic one (`DECIMAL(10)`, `DATE`); `SQLDate()` implemented over `strftime()`; `MetaColumns()` is keyed by position when the global fetch mode is `ADODB_FETCH_NUM`; `ServerInfo()` keys in ADOdb's order. Behaviour change: `$db->NewDataDictionary()` on the driver still returns the GrugletDB dictionary with real `DROP COLUMN`/`RENAME COLUMN`, but the one ADOdb itself builds for the connection is its SQLite dictionary, which returns nothing for those two.
- New SQL and ADOdb tests (now in `tests/sql/` and `tests/adodb/`): differential against SQLite 3.40.1 over 26 case files (about 4,100 comparisons on memory, local and reopened stores), a seeded random differential fuzzer (`tests/sql/fuzz.py`), snapshot isolation and conflicts, ADOdb driver features, multi-process `GenID()`; wired into `tools/test-alpha.sh`.
- **Breaking, no migration:** the names used by earlier development builds are gone from code and formats: namespace, environment variables, ADOdb driver name and command-line launcher now say GrugletDB only. Storage and S3 markers, encryption and key envelope derivation labels, the KMS context key and the archive, run and control format identifiers now say GrugletDB. Databases, archives and key envelopes written by earlier builds are rejected. Cross-version tests against those builds were removed.
- **License:** the original code is now LGPL-3.0-only instead of GPL-3.0-only. `LICENSE` holds the LGPL-3.0 text and `COPYING` the GPL-3.0 text. Donor code keeps its own license (MIT, Apache-2.0, public domain). Copies of earlier versions stay under the terms they were received with.
- **Breaking for S3 users:** the distributed backends moved to `experimental/`. `src/GrugletDB.php` (and so Composer) loads the local profile only; require `experimental/distributed.php` for S3, AWS KMS, remote maintenance and portable backup. Their commands are in `experimental/bin/`. The PHP Edition no longer contains them.
- `GROUP BY` accumulates aggregates row by row instead of keeping every row. The former limit of about 16,000 input rows is gone, as is the 100,000-row limit for grouped queries. The budget now applies to the groups kept (32 MiB estimate), and the existing result budget also applies. Many groups can use close to 90 MB of PHP memory.
- **Performance:** a correlated subquery may use an index when the outer value is compared with a column of a matching type (an `EXISTS` over 2,000 rows went from 59 s to 0.4 s); long `IN (SELECT …)` lists are looked up in a hash; the next rowid of a table no longer walks every write of a large transaction (4,000 inserts with a text key: 7.3 s to 1.3 s); `benchmarks/sql_features.py` compares about 25 typical statements with SQLite (see `benchmarks/sql_features_results.txt`).
- **Breaking: new on-disk format markers.** The four-byte magics no longer use the initials of the earlier project name: blocks `LDB3` → `GDB3`, packs `LDP1` → `GDP1`, rows `LRS1` → `GRS1`, encrypted envelopes `LDE1` → `GDE1`, key envelopes `LDK1` → `GDK1`, range envelopes `LDR1` → `GDR1`. Layouts are otherwise unchanged; block identities change with the bytes, and the conformance vectors were regenerated. Databases, key envelopes and backups written by earlier builds are rejected: export their data with the build that wrote them and load it again. Older entries below use the new markers.
- **Dates, `printf`, `quote` and `round` follow SQLite's own code.** Fixed: a modifier of 15 years or 177 months and more (`'+20 years'`, `'-100 years'`) gave `NULL`; `auto` and `julianday` were missing; `utc`, `localtime` and the first-modifier rule of `unixepoch` differed; negative years printed wrongly. `printf` now takes every flag (`!` ended the output), counts width and precision in bytes without `!`, and prints SQLite's digits; `quote()` of a real keeps its value; `round()` no longer depends on the PHP version. Translated from `date.c`, `printf.c` and `func.c`, the first two added to `reference/`.
- **`IN`, `OR` and `max(id)` use indexes.** `IN` lists and uncorrelated `IN (SELECT …)` on the primary key or an index, `OR` terms whose branches can each be looked up, and a lone `min()`/`max()` of the rowid no longer scan the table: on 10,000 rows, from 170–640 ms to 2–13 ms. The `WHERE` is still checked on every row found, and rows come in rowid order as before. Fixed along the way: `x = random()…` could look up one random key and miss rows.
- **Fixed: `IN (SELECT …)` of an outer column** lost the affinity of that column (`b IN (SELECT t.id)` with a `TEXT` `b` found fewer rows than SQLite). **Fixed: `printf`** with widths and precisions past 100,000 answers as SQLite where it can, and `format()` without arguments is `NULL`.
- **Large transactions use less memory to commit.** A local store first built a base64 and JSON copy of every write to see whether the transaction was small enough for group commit, and kept it while publishing on its own. The size is now told from the lengths. Loading 100,000 rows with four indexes runs at `memory_limit=128M` (it failed there; peak 118 MB, close to the limit), and 50,000 rows peak at 68 MB instead of 123.
- **Application workloads.** `tests/sql/application.py` compares synthetic, application-shaped workloads with SQLite (rows, types, column names, affected rows, constraint messages and persisted state), `tests/sql/application_concurrency.py` runs their workflows from several processes, `tests/adodb/worktable.php` covers the ADOdb calls on a WorkTable, and `benchmarks/application.py` measures them up to 100,000 rows and 16 clients.
- **Joins read more and run faster.** A joined table without a usable index is hashed on the equality terms of `ON`, expressions included, instead of compared row by row; it keeps only the columns the statement reads, and the budget is 48 MiB for the statement instead of 16 MiB of whole rows for each join.
- **Larger `GROUP BY` and pivot queries.** The accumulators of a group take about a tenth of the memory, and a result with joins or groups may take 32 MiB instead of 16: a pivot with 30 columns goes from about 5,000 groups to about 20,000. `ORDER BY` with `LIMIT` keeps only the rows of the page.
- **Fixed:** a unary `+` no longer drops the collating sequence of a column (`+b.name = a.name` with a `NOCASE` column); `group_concat` adds the separator after an empty first value; `sum` over a BLOB is REAL.
- **Added: `concat()`**, which SQLite has from 3.44: `NULL` arguments count as empty text.
- **Fixed, found by those workloads:** constraint violations now carry SQLite's message (`UNIQUE constraint failed: Items.Code` with the declared names; `CHECK constraint failed:` with the constraint name or the expression, for tables created from now on); `changes()` is 0 after a write stopped by a constraint and `last_insert_rowid()` keeps the last row it had inserted; `CONSTRAINT name` is accepted before a column constraint; an empty alias is accepted; a view reports declared types with their sizes (`VARCHAR(250)`, not `VARCHAR(...)`).
- **CI compares SQL with the reference release.** The workflows build SQLite 3.40.1 from the source archive recorded in `reference/manifest.json` (`tools/ci-sqlite-reference.sh`, checked by SHA-256) and preload it for the differential tests, instead of using the SQLite of the runner. `tools/build-sqlite-reference.sh` now enables the math functions and builds with a C17 compiler setting.
- **Fixed: names of tables, views, indexes and referenced columns came back in lower case** from `sqlite_master`, `sqlite_sequence`, the `PRAGMA` listings, `tableNames()`, `tableMetadata()`, `MetaTables()`, `MetaIndexes()`, `metaForeignKeys()` and the XML schema. They now have the declared spelling, so a binary comparison such as `WHERE name = 'customer'` no longer finds a table declared as `Customer`, as in SQLite. Stored catalogs gain optional `label` fields; databases of earlier builds open unchanged and keep their lower case names.
- **Fixed: result column names came back in lower case.** `SELECT 1 AS "TABLE_NAME"` now returns `TABLE_NAME`, as SQLite does. The same applies to unquoted and single quoted aliases (the latter were a syntax error), to column lists of views and common table expressions, to `ALTER TABLE ... RENAME COLUMN`, to columns read through subqueries (`SELECT s.fullname FROM (SELECT FullName ...) AS s` failed with `Unknown column` when the column was declared in mixed case) and to `rowid`, which takes the name of the `INTEGER PRIMARY KEY` column. Code that reads rows by a lower case key has to use the written spelling.
- **Fixed: fatal errors on a PHP without `mbstring` and `ctype`.** `date()`, `time()`, `datetime()`, `julianday()`, `strftime()`, `printf()`, `format()`, `instr()`, `char()` and `unicode()` called functions of extensions that `composer.json` does not require and stopped with `Call to undefined function` where they are not loaded, as with `php -n` on Ubuntu. The runtime no longer uses them, and `tests/package/extensions.php` guards against it. `char(48)` no longer returns U+FFFD. Found by the first CI run.
- **Repository cleaned for the first release.** The result files of the early milestones are gone, together with the scripts that only compared against older releases and the research probes. Tests are grouped by subject instead of by milestone (`tests/{sql,adodb,storage,backup,security,ops,package}/`, see `tests/README.md`), the tests of the distributed research moved to `experimental/tests/`, and `laboratory/` no longer exists: the case files and the SQLite 3.40.1 answers they are compared with are in `tests/sql/frozen/` (rechecked against a fresh SQLite 3.40.1 run: 499 steps of three of the five sets, no difference). The milestone runners `tools/run-m*.sh` were replaced by `tools/test-storage.sh` and `tools/test-operations.sh`. `tools/verify-reference.py` replaces the chain of provenance scripts: it checks that `reference/` holds exactly what the provenance records list and, given the original archives, that every preserved file equals its archive member and that the 15 archives of the manifests have the recorded SHA-256 and entry count. The earlier project name no longer appears in any document.
- `reference/` is grouped by project instead of by milestone: each preserved file keeps its path inside the original archive, the eleven identical duplicate copies are gone, and the per-milestone records are merged into `reference/provenance.json`. A wrong SlateDB revision hash (`…d38f…`) in one record and in the notices was corrected to the one the archive carries.
- Tests that no gate runs were brought up to date with current behaviour (`tests/sql/transactions.php`, `tests/storage/write_limit.py`, `experimental/tests/admission.py`, `experimental/tests/s3_safety.py`), and `experimental/tests/request_cost.py` was removed because nothing produces its input any more.
- Documentation reorganised: guides in `docs/`, decisions in `docs/adr/`, milestone reports in `docs/history/`, distributed guides in `experimental/docs/`.

## 0.1.0-alpha.34 — SQL coverage, conflict retries, automatic GC, readable sources

- SQL: `CASE`; column aliases without `AS`; `INSERT … SELECT`; `INSERT OR REPLACE` / `REPLACE`; `UNION [ALL]`; non-recursive `WITH`; `count`/`sum`/… `(DISTINCT x)`; aggregates inside expressions such as `count(*)+1`; table-level `UNIQUE(a,b)`; text and composite primary keys; `CONSTRAINT name`. Unsupported constructs now name what is unsupported.
- `Connection::transaction()` retries a callback on `Conflict`; single autocommit statements are retried automatically.
- Behaviour change: `openSql` and the ADOdb driver now garbage-collect local databases automatically, which prunes history older than 64 snapshots (except what checkpoints pin). `collectEvery: 0` restores the previous behaviour. `openDatabase` is unchanged.
- Runtime, CLI, driver and example sources reformatted: one statement per line, lines of at most 120 columns except long literals. The reformatting itself changed whitespace only (token streams verified identical) and was made before the changes above.
- ADOdb metadata reports text and composite primary keys. Two tests that expected `CASE` and `TEXT PRIMARY KEY` to be rejected were updated.
- `.gitattributes` disables line-ending conversion, which would break the manifest hashes and the shell scripts on Windows checkouts.
- New tests in `tests/m127/`: SQL differential against SQLite, retries and automatic GC, eight concurrent writers.
- No change to the existing object, manifest or row formats. A table created with a text or composite primary key records `primaryKey` in its schema and uses an ordinary unique index.
- Checked with PHP 8.3.31 on Linux (WSL2): `tools/test-alpha.sh` with ADOdb 5.22.12, conformance, provenance, security, fuzz, planner, differential, storage, multiprocess, `run-m114.sh`, `run-m116b.sh`; on Windows: the new tests and the core local suites. Not run: I/O fault injection and direct-commit crash tests, PHP 8.4/8.5, Composer, CI, real S3/NFS. Automatic GC has not been through crash or power-loss testing.

## 0.1.0-alpha.33 — PHP 8.3 and Windows development fixes

- Fix PHP 8.4-only syntax in `tests/m9d2_rotation.php`, which could not be parsed by PHP 8.3.
- Windows: skip directory fsync (not available there), and publish each commit directly under the commit lock instead of using the group queue, whose mandatory file locks made queued commits fail. Development use only: a power loss can lose recent commits.
- Windows: key envelopes and the GCM budget ledger now fail with an explicit unsupported-platform error.
- No persistent format or Linux code path change.
- Linux (WSL2, Debian 12, ext4) with a static PHP 8.3.31: `tools/test-alpha.sh` including ADOdb 5.22.12, conformance, provenance, security (76/76), fuzz seed 11201, planner, differential, packed storage, multiprocess group commit, `run-m114.sh`, `run-m116b.sh` and the ADOdb example and driver pass.
- Not run: `tests/m111/fault_matrix.py` and `tests/m113c/direct_crash.py` (they need `LD_PRELOAD`, which a static PHP cannot load), PHP 8.4/8.5, Composer install, CI and real S3/NFS services. The preserved donor fragment `reference/m8-donors/posql-pear-db.php` (not runtime) does not parse on PHP 8.3.
- On Windows (PHP 8.3.31), `tests/m9d_security.php`, `tests/m9d2_rotation.php`, `tests/m112/security.php` and `tests/m113c/storage.php` do not pass on Windows.

## 0.1.0-alpha.32 — M12.6

- Public experimental alpha candidate: concise README, safe disposable quickstart, support and release-gate matrix, proposed release notes and maintainer publication runbook. Private reporting guidance and issue templates. No engine, driver, storage-format or protocol changes. No remote publication or beta promotion.

## 0.1.0-alpha.31 — M12.5

- Add read-only recovery witness for exact, externally frozen v6–v9 state, CLI, targeted replay/rollback and control fuzz tests. Internal security/disaster recovery review; no online anti-rollback mechanism, persistent protocol change or beta claim.

## 0.1.0-alpha.30 — M12.4f

- Adaptive group commit collection window and bounded preferred-caller election for v6–v9. Reuse a fresh ETag for conditional election, retain all fence, OCC, GC and receipt checks. Add process-local batch metrics, matched loopback tests and absent-producer fallback coverage. No persistent format change.

## 0.1.0-alpha.29 — M12.4e

- Reuse the same fresh control observation for admission and CAS; combine PUT admission and retirement checks. In v9, verify publication against the observed intent under non-expiring writer admission and avoid repeated immutable object reads within that validation only. Keep public GET guards and all conditional writes. Add request/batch metrics, matched loopback profiling and an operator-rate cost model. No persistent format change.

## 0.1.0-alpha.28 — M12.4d

- Bounded phase-specific adaptive admission/enqueue/commit polling, busy-owner drain avoidance, queue-depth collection window and per-phase metrics for S3 v6–v9. No persistent protocol change. Short matched loopback qualification only.

## 0.1.0-alpha.27 — M12.4c

- Combine known-closed automatic reader and writer releases in one CAS, reconcile uncertain cleanup outside the publication scope, and retry same-process closed pins.
- Optional transaction reader admission limit and jitter; redacted control contention metrics.
- Short simulator qualification, matched control CAS counts and 16/32/64-client workloads; no persistent protocol change.

## 0.1.0-alpha.26 — M12.4b

- Harden distributed receipt acknowledgement with bounded jittered retries, exact process-local deferred evidence and cleanup outside admitted writer scope. Add metrics, bounded pin-release backoff, fault and contention tests. No persistent format change; high-concurrency and real infrastructure qualification remain open.

## 0.1.0-alpha.25 — M12.4

- Persistent v9 endurance, exact ACK replay, periodic portable backup and known-child crash recovery; repeated NFS campaign and deterministic negative receipt-cleanup control. Natural receipt residue reproduced in both plaintext and encrypted four-writer runs. Short local/simulator controls only; no engine change or beta claim.

## 0.1.0-alpha.24 — M12.3

- Prepare disposable S3/MinIO lab, guarded endpoint qualification of v9 GC/parallel writes, portable restore and recovery; repeated loopback passes, one initial registration-drain failure retained as open operational gate. No real S3/MinIO/KMS/STS or infrastructure qualification; engine and driver unchanged.

## 0.1.0-alpha.23 — M12.2

- Prepare disposable Terraform NFS/EFS lab and opt-in network-partition/client-reboot harness; local SIGSTOP/SIGKILL controls and static safety checks pass. No real NFS/EFS, Terraform provider or SSH qualification; engine and driver unchanged.

## 0.1.0-alpha.22 — M12.1

- Deterministic source/PHP distributions, exact member hashes, isolated consumer smoke and genuine offline Composer path/ZIP CI tests. No engine or protocol changes; no publication or real infrastructure qualification.

## 0.1.0-alpha.21 — M11.10

- Feature freeze and local release qualification. Fix ADOdb `ServerInfo()` to use `VERSION`; fix encrypted NFS qualification fixture to supply both legacy and native test-key environment variables. No engine or storage-format change. Add isolated qualification runner and manual PHP matrix workflow. Experimental alpha only.

## 0.1.0-alpha.20 — M11.9

- Experimental v8/v9 operator recovery under external quiescence: one CAS, epoch advance, preserve queue and receipts; bounded outcome lookup, redacted gauges, and explicit drain/ack. No new persistent format, TTL, automatic recovery or actual cloud qualification.

## 0.1.0-alpha.19 — M11.8

- Experimental portable archives for v8/v9 with checkpoint-aware retention, typed ID remapping, isolated-prefix atomic restore and remote read-only reconciliation. Offline capture, no new S3 protocol, no real cloud qualification.

## 0.1.0-alpha.18 — M11.7f

- Experimental opt-in S3 v9 online sweep; exclusive mark/prepare, atomic generation advance and admission reopening, detached intent, protected publication and recoverable completion CAS. Full history retained. Local and simulator tests only; no real cloud qualification.

## 0.1.0-alpha.17 — M11.7e

- Experimental opt-in S3 v8 physical object generations, reusable logical content, atomic generation advance with recoverable intent and no permanent retirement map. 128 targets per active intent; exclusive barrier, full committed history retained. Explicitly blocks unqualified legacy copy/remapping paths; old modes unchanged. Loopback and local regressions passed; no actual cloud qualification or online GC.

## 0.1.0-alpha.16 — M11.7d

- Experimental opt-in S3 v7 persistent GC intent, permanent retired IDs (bounded), guarded binary publication and resumable single-target conditional sweep under an exclusive barrier. Earlier formats unchanged. No cloud qualification or uninterrupted online GC.

## 0.1.0-alpha.15 — M11.7c

- Experimental opt-in S3 v6 writer admission, persistent exclusive barrier, fail-closed ambiguous outcomes and operator CLI. Normal write paths integrated; v6 destructive GC disabled. No migration, automatic abandoned-pin recovery or real infrastructure qualification.

## 0.1.0-alpha.14 — M11.7b (partial)

- Offline bounded-history generation copy, checkpoint remapping, explicit history boundary and v5 marker. Both fences retained; read-only publication reconciliation. No online deletion or automatic cutover.
- Local/loopback validation; real infrastructure and destructive online GC remain open.

## 0.1.0-alpha.13 — M11.7

- Offline remote orphan mark-and-sweep, full-history preservation, digest-bound plan and conditional DELETE. No automatic release, no online GC, no history pruning.
- Disposable conditional-delete probe, operator runbook and loopback fault/guard tests. No persistent format or normal publication change. Actual cloud qualification remains open.

## 0.1.0-alpha.12 — M11.6b

- Native GrugletDB namespace, canonical CLI and ADOdb driver. Legacy aliases and functions retained.
- Canonical GRUGLETDB_* settings; fallback to legacy names, contradictory values rejected.
- No change to persistent format, cryptographic domain labels or KMS context key.
- Local regression, compatibility and signed loopback passed; real infrastructure qualification remains open.

# Changelog

## M11.6 — GrugletDB 0.1.0-alpha.11 candidate (qualification preparation)

- Fail closed on ambiguous S3 HTTP response metadata.
- New concurrent conditional-write and SQL ledger qualification harness; simulated transport fault reconciliation. Real AWS S3/MinIO and distributed destructive GC remain open. No persistent-format change.

## M11.5 — GrugletDB 0.1.0-alpha.10 candidate (qualification preparation)

- Writable, non-creating owner probe for group requests; durable request fsync before rename.
- Conservative uncertain outcome after failed HEAD, checkpoint and attempted group request rename. No format change.
- Two-client NFSv4.1 qualification harness, local control, strict mount checks and syscall emulation. Real NFS/EFS, partition, reclaim and physical durability gates open.

## M11.4 — GrugletDB 0.1.0-alpha.9 candidate

- Local inspection-only open, nonblocking shared locks, redacted JSON health, inventory, quick/full verification, and bounded durable transaction reconciliation. Existing administration commands unchanged.
- Instance transaction outcomes, existing engine/store metrics, JSON and Prometheus text export through native and SQL APIs; no shared metrics daemon.
- Local operational runbook, negative and multiprocess tests. No persistent format changes or new donor code.

## M11.3e — GrugletDB 0.1.0-alpha.8 candidate

- Opt-in byte-aware local tiered selection with soft stored-file input budget, pack deduplication, encrypted sizes, and minimum-cost adjacent-pair fallback.
- Opt-in queue-pressure-dependent collection windows; existing local and remote publication protocols unchanged. New process-instance planning and queue telemetry.
- Skewed-size, rolling, fault, compatibility and paired relational benchmarks; no new dependencies, donor imports, format changes or production qualification.

## M11.3d — GrugletDB 0.1.0-alpha.7 candidate

- Selective SlateDB consolidation-source-limit adaptation: when local automatic size-tiered compaction finds no similar group, merge a bounded consecutive newest slice toward a low watermark, rather than rewriting all dissimilar runs. Explicit full compaction, remote scheduling, persistent format and publication protocol unchanged.
- Optional deterministic striped multi-key advisory locks, shared with the historical single-key API, deduplicated and acquired in one order. Reject nested lock sets in one process. OCC remains authoritative for nonparticipants; no automatic SQL locking.
- Process-local compaction input/output record counters and key-lock wait counters; verified hot-key relational throughput and end-to-end p50/p95/p99 latency, write-volume proxy, compatibility and fault tests. Not production qualification.

## M11.3c — GrugletDB 0.1.0-alpha.6 candidate

- Shared bounded MRU/LRU pack and authenticated hot-slice cache; reuse transient record offsets for bounded forward/reverse scans. Selective JDBM3 cache-policy adaptation and historical size-bound test.
- Uncontended local group commit executes the same batch planner under the same gate without volatile request/result files; no fsync barriers removed. Queued-only profile remains selectable.
- Direct-path SIGKILL and EIO fault injection, mixed old/new process compatibility and verified concurrent relational benchmarks. No persistent-format change.

## M11.3b — GrugletDB 0.1.0-alpha.5 candidate

- Table-scoped transactional ANALYZE; SQLite-derived distinct-prefix accumulation and rounded mean cardinality; advisory cost model for simple SELECT.
- Stable bounded Top-N heap for small ORDER BY/LIMIT/OFFSET, with retained-result memory checks.
- New live differential and compatibility tests, in-memory query and local durable SQL transfer benchmark. No wire-format or write protocol change. General OLTP and cost-based join optimization remain open.

## M11.3 — GrugletDB 0.1.0-alpha.4 candidate

- Adapt SQLite `whereShortCut` one-row lookup preference; full non-NULL UNIQUE equality uses an existing guard rather than a range. Residual predicates and OCC dependencies remain mandatory.
- Stream single ROWID ORDER BY ASC/DESC on binary row-key paths; preserve overlay visibility, tombstones and the complete read-range dependency.
- Narrow the first join source using eligible WHERE terms and probe compound equality indexes for compatible ON terms.
- Introduce read-only EXPLAIN QUERY PLAN for simple SELECT, native and ADOdb. No persistent-format change. Full statistics-based optimization, join reordering, general sort optimization and OLTP performance qualification remain open.

## M11.2 — GrugletDB 0.1.0-alpha.3 candidate

- Bound parser token count, SQL concatenation/replace/hex expansion, character array work, typed row bytes and simple SELECT materialization. Blob substring uses byte slicing, not per-byte PHP arrays.
- Reject malformed JSON roots, invalid schema value tags, malformed run bounds/Bloom/directory structures, unexpected file types at selected local storage paths and oversized local objects.
- Add reproducible grammar and byte mutation fuzzing, selected SQLite historical test adaptations, negative tests and documented threat model. No persistent format change or additional mandatory runtime dependencies. Security review is internal, not an independent audit.

## M11.1 — GrugletDB 0.1.0-alpha.2 candidate

- Recovery barrier before local GC and transaction reconciliation; fail closed if directory fsync fails.
- First initialization and retry synchronize canonical same-filesystem ancestor directories.
- Linux/glibc syscall fault-injection laboratory, transient and persistent EIO, historical SQLite I/O tests preserved and adapted at the test-pattern level.
- No persistent-format change. Physical power loss, long soak and broader filesystem/PHP qualification remain open.

## M10 — GrugletDB 0.1.0-alpha.1 candidate

- New public GrugletDB facade, Composer identity, CLI launcher and dual-name ADOdb factory. Internal class names and persistent protocol unchanged.
- Language-independent descriptive specifications, executable independent byte vectors and documented interoperability gates.
- Archaeology catalogue, genealogy, updated README, CI matrix and release checklist.
- Local regressions, M7.2 compatibility, official ADOdb and fresh small benchmark verified; Composer installation, remote CI, publication and production qualification remain open.

## M7.2 — AWS integration and offline snapshot rebuild (partial)

- Native regional STS AssumeRole and refreshing signer; KMS wrapped AES-256 master generation/decryption and private no-clobber envelope CLI.
- Fenced snapshot-only packed rebuild, exact live-value comparison and integrity checks before publication in a new prefix; no physical deletion.
- Extended smoke and administrative CLI; no persistent-format change or required third-party runtime dependency.
- Signed loopback tests passed; real AWS/MinIO, destructive GC and independent audits remain open.

## M9f.2 — qualification tooling (partial)

- Rolling same-database soak, independent replay evidence, PHP CLI matrix and external durability witness.
- Expanded live SQLite differential tests and fresh indexed scale runner.
- No runtime change; 24-hour/physical power loss/multiple PHP versions/cloud gates remain open.

## M9f — experimental reliability qualification

- Fix GC CLI blocking on commit-lock contention during store open/head lookup; return busy/exit 2 without deleting data.
- Add independently replayed concurrent SQL ledger histories, randomized-order SIGKILL boundary tests, actual isolated tmpfs ENOSPC including uncertain outcomes, live differential SQLite sequences and HC-tree conflict adaptations.
- Retain initial failure log and post-fix regressions; no persistent-format change.
- Qualification remains partial: no 24-hour soak, physical power-loss, multi-PHP-version or real cloud validation.

## 0.1.0-alpha.1 — candidate (M9d)

- Optional external authenticated key envelope and offline KEK rewrap; existing master and object IDs remain unchanged.
- New key administration CLI and envelope configuration for backup/maintenance.
- Bound expression tree and LIKE inputs; no full query sandbox.
- Candidate Composer manifest and operator/security documentation.
- No production claim; no full DEK rotation, KMS, independent audit or real AWS validation.

Previous experimental milestones M0–M9c.3 are preserved in docs/ and CODE_PROVENANCE.md.

## M9d.2 (alpha candidate, unreleased)
- Verified encrypted snapshot migration to a new master/identity domain, with separate destination.
- Optional persistent local AES-GCM budget and external key-provider contract.
- CLI for rekey and budget administration; tests and runbook.

## M9e.1 (experimental)

- Opt-in `lsm-packed`: GDP1 packs, bounded v3 inline metadata, transient block offset seek, last-snapshot cache. Existing GDB3 blocks and v1/v2 readers retained.
- Pack-aware verification, backup/restore/rekey/GC; explicit local repack CLI. No downgrade or mixed old runtimes.
- Durable GCM budget reservations with conservative consumption and fork detection; exact accounting default unchanged.
- New tests and benchmarks; preserved SlateDB donor source and notices. No production readiness claim.

## M9e.2 (experimental)

- Authenticated byte-range point reads for new packed descriptors: SHA-256 and pack size, strict signed HTTP 206 response verification, new encrypted S3 v2 physical GDR1 frames. Old encrypted v1 prefixes remain full-object; v2 readers reject unframed packs and old runtimes reject v2 marker. Backup/rekey/full integrity retained.
- Conservative interval validation shortcut, group base point read memoization; no change to scan dependencies. HC-tree conflict tests and SlateDB range flow provenance.
- Benchmarks with 32 writers and cold remote point traffic; no real S3 or production certification.

## M7.1a (experimental, after M9e.2)

- Optional bounded persistent S3 raw object/verified range cache with ciphertext preservation, shared local lock, best-effort eviction, per-hit verification, and authoritative-read bypass for integrity, backup, rekey and outcome reconciliation.
- Reuse exact observed HEAD ETag for conditional publication; still verify next manifest remotely, never cache HEAD or retry unknown commits blindly.
- Environment credential factory adapted from simple-s3 and refresh callback with expiration guard; native STS/KMS clients deferred.
- Explicit opt-in integration smoke runner for real endpoints; executed only on loopback. No distributed GC/group commit or cloud certification. See ADR-023.

## M7.1b (experimental, partial)

- Opt-in S3 v3 atomic control HEAD, writer fencing, explicit batch API and named pins.
- New signed HTTP concurrency/fault tests, smoke probe option and donor provenance. No automatic remote queue, GC or real cloud validation.

## M7.1c (experimental, partial)
- Opt-in S3 v4 control with durable pending requests and atomic terminal receipts; automatic cooperative batch publication for binary group engines.
- Explicit reader root registration and conservative verified reachability inventory; no remote deletes.
- Recovery CLI, v4 integration smoke probe, queued SQL/ADOdb regression and concurrent benchmarks.
- Pending transaction reconciliation returns null; no automatic takeover or cancellation.

## M7.1d (experimental, partial)
- Opt-in automatic transaction reader pins and exact-revision cooperative stalled-fence recovery.
- Reuse observed control/ETag during queue drain acquisition.
- Verified fenced full-history evacuation to an isolated v4 prefix; source remains append-only.
- CLI, fault injection, SQL pin differential and comparative drain benchmark.
- Destructive GC, cloud validation and STS/KMS remain open.
