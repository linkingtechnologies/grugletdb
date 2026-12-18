# QA0.4c.1 — PHP-CRUD-API integration and performance audit

Upstream: [mevdschee/php-crud-api](https://github.com/mevdschee/php-crud-api/tree/c0fad42351cf34f4629f979d52fdceaadf8b7938), pinned commit c0fad42351cf34f4629f979d52fdceaadf8b7938, MIT. Inspected Composer requirements and Database/{LazyPdo,GenericDB,GenericReflection,ColumnsBuilder,ConditionsBuilder}, Record/{RecordService,RelationJoiner}, Column/ReflectionService under src/Tqdev/PhpCrudApi. No upstream code bundled. Fixtures are original synthetic SQL shapes.

## Integration blocker

GenericDB constructs LazyPdo, which constructs native PDO internally. GenericDB::query requires PDOStatement; reflection/definition take LazyPdo. GrugletDB has native Connection/Result and ADOdb, not PDO. A DSN alone cannot work. First experiment: bounded userland PDO/PDOStatement-compatible bridge with explicit injection/factory seam in pinned upstream test harness, retaining SQLite SQL generation. Do not claim registered PDO driver. Test PHP 8.3–8.5 signatures, binding/string affinity, fetch modes, row counts, SQLSTATE/PDOException, transaction state, PRAGMA foreign_keys=on, last_insert_rowid and error propagation. Fail on unsupported methods. Keep bridge optional, outside core. Native extension or upstream abstraction may be necessary. No end-to-end integration claimed.

## Static planner findings

| Source | SQL shape | Current observation |
|---|---|---|
| GenericDB selectSingle | PK = bound string | direct access |
| selectMultiple / RelationJoiner | PK IN, FK IN, OR, junction IN | equality-list probes and union; bounded probe count can cause fallback |
| RecordService _list | COUNT then SELECT page | separate executions; count scans candidates without result materialization |
| ColumnsBuilder | ORDER BY LIMIT/OFFSET | rowid order; TopN when limit+offset <=1024 in simple select; otherwise sort |
| ConditionsBuilder | eq, ranges, IN, NULL, Boolean | composite equality prefixes and rowid ranges; secondary range path not identified |
| ConditionsBuilder related | correlated EXISTS, junction JOIN | measure scaling |
| ConditionsBuilder LIKE | escaped starts/contains/ends | no dedicated prefix index path identified |
| GenericReflection | sqlite_master, table-valued PRAGMAs | existing metadata domain |
| ReflectionService | compressed cached schema | measure cold and warm cache separately |
| GenericDB writes | INSERT + LAST_INSERT_ROWID, UPDATE, DELETE, increment | measure open/commit and file growth |

Secondary tuple encoding is not SQL-order-preserving (Connection::select). Do not implement ordered secondary scans/range seeks without proving encoding/collation invariants or versioning the format. Preserve existing budgets.

## Measurement plan

Native query shapes first, then actual REST. Same PHP runtime, PDO SQLite reference, durable local store vs SQLite WAL synchronous FULL for writes. Separate warm connection and fresh process measurements (not OS cold cache). Report p50/p95/p99, sample counts, correctness, plans, memory, disk growth and sync metrics. Scale 1k/10k/100k; concurrency 1/4/16 later. Measure count+page together and related IN batches. No fixed latency thresholds before representative baseline. Static audit is not measured performance.

QA0.4b historical baseline: commit f0c878c9bd0ea213a20605fd96555c6410e5d421, [run 49014582523](https://github.com/linkingtechnologies/grugletdb/actions/runs/49014582523), 30726 comparisons, zero differences, three seeds, five profiles, twelve domains. QA0.4c.1 registers thirteenth domain crud_api (118 SQL statements plus final-state reads). Existing application gates automatically include it. QA0.4c.2 bridge feasibility, .3 REST tests, .4 measured baseline, .5 optimization, .6 permanent performance regression remain open.

## QA0.4c.1a — Foreign key oracle alignment

The first run at 01dd57287a5e2fb52ffd9cda593a4ec18ba78339 ([application run 49015769143](https://github.com/linkingtechnologies/grugletdb/actions/runs/49015769143)) completed 32,580 comparisons, with 15 differences: the same invalid foreign key insertion accepted by SQLite (foreign_keys off) and rejected by GrugletDB across all seeds and profiles. All other comparisons matched. The application oracle now enables and verifies PRAGMA foreign_keys=ON before each domain, matching Camila's SQLite initialization and GrugletDB enforcement. Reports record the policy and the application gate requires it. Negative constraint tests, error comparison and rollback remain intact. No engine change or expected-failure exemption. Full CI revalidation pending.

## QA0.4c.1b — Authoritative Camila API audit (supersedes upstream integration recommendation)

The application target is [Camila PHP Framework](https://github.com/linkingtechnologies/camila-php-framework/tree/4be43f46febaf4c606c0ea452e0f0923329a481a), pinned revision 4be43f46febaf4c606c0ea452e0f0923329a481a. Sources: camila/api.include.php (GenericDB, lines 2594–3149; visibility handling 8989–8999; config 10065), camila/api_adodb.inc.php, camila/specs/api/adodb.md, camila/api/cf_api_controller.inc.php and camila/database.inc.php. The upstream audit above is historical only; its proposed PDO bridge is NOT a prerequisite.

Existing path: CAMILA_API_DB_ADODB=true -> CamilaApiAdodbPdo / CamilaApiAdodbStatement -> existing application ADOdb connection when databaseType=grugletdb -> GrugletDB ADOdb driver. The controller uses SQLite SQL generation. The adapter rejects drivers without _bindInputArray, calls Execute with parameter arrays, reads associative recordsets, restores fetch mode, translates errors into PDOException and delegates transactions to ADOdb for GrugletDB. PDO extension remains required by Camila, not by GrugletDB core. External authentication is outside this path. No new adapter is needed. No Camila source is bundled; original synthetic fixtures only.

Camila's own notes report successful API tests on a locally alias-patched GrugletDB, and two open issues: quoted uppercase aliases and missing driver registration before NewADOConnection. These are historical observations, not proof of failure on current main. Existing metadata domain already compares exact column label spelling for SQLite reflection; that domain passed QA0.4c.1a. Next verify associative keys through ADOdb and the actual adapter, then registration/bootstrap separately. Do not patch Camila from this repository.

| Camila behavior | Evidence / qualification |
|---|---|
| UUID lookup and IN lists (getLookupColumn, selectMultiple) | new camila_api domain, valid UUIDs, numeric IDs bound as strings, unique-index candidates |
| Visibility / authorization / tenancy predicates | synthetic compound filters, count/page and denied write predicates; not HTTP authorization certification |
| DISTINCT ordering | new domain; projection/order combinations, including NULL |
| WorkTable audit fields and increments | explicit timestamp/actor binds, affected counts and final state |
| Sequence/batch | synthetic sequence updates in transaction, rejected duplicate and rollback/commit; actual GenID remains ADOdb test, not the SQLite savepoint route |
| Reflection | exact metadata SQL reused, case-sensitive aliases, existing metadata coverage |
| Adapter overhead | buffers recordset into associative rows, then fetchAll slices array; measure peak memory and latency end-to-end |
| _replica and _sys | admin-only application behavior; test real routes in QA0.4c.3 |
| WorkTable create/update column construction | audit generated SQL/parameter count using real code in QA0.4c.3; static inspection alone cannot establish correctness |

The new camila_api domain is seeded, runs on all five profiles, and adds exact alias spelling, UUID reads/writes, filtered count/page, distinct, reflection, batch rollback and final state. No engine changes.

QA0.4c.1a evidence: commit 6f0bc8ba668d860dfd808cce327754d25743c568, [run 49016475855](https://github.com/linkingtechnologies/grugletdb/actions/runs/49016475855), 32580 comparisons, zero differences, all four workflows passed.

Revised roadmap: QA0.4c.2 ADOdb associative labels, binding, GenID, transaction and adapter compatibility; .3 actual pinned Camila REST end-to-end; .4 benchmark native vs adapter vs HTTP (same runtime, cold connection vs warm, UUID IN, count/page, DISTINCT, sequence, writes and memory); .5 optimize measured bottlenecks; .6 permanent performance regression. No new PDO adapter in scope.

## QA0.4c.2a — ADOdb contract regression

QA0.4c.1b at 7f13aac1f4ab3c7a62ed07b1dbfa5a1b4bf62c8b passed all four workflows and 33,810 comparisons ([run 49017189331](https://github.com/linkingtechnologies/grugletdb/actions/runs/49017189331)). The new tests/adodb/camila_api.php exercises the same Execute/SetFetchMode/MoveNext/Close/Affected_Rows/GenID and transaction calls as Camila's adapter, on official ADOdb 5.22.12, PHP 8.3–8.5, memory/local/encrypted. It checks case-sensitive associative aliases, reflection, binding, affected rows, error text/reset, batch commit/rollback and sequence persistence. GrugletDB GenID uses a separate connection and intentionally consumes IDs on rollback; Camila's SQLite savepoint branch differs. No requirement of gapless IDs. This is a driver-level contract, not execution of Camila's GPL adapter or HTTP routes. Actual Camila revision uses ADOdb dev-master#51e7797; qualify that exact dependency and the real adapter next. No engine change; CI results pending.

## QA0.4c.2b — Actual Camila adapter

QA0.4c.2a at 30ebeb2411015c47e61df32c0124fa3aba1a58fd passed Alpha and Distribution, 113 checks per PHP 8.3/8.4/8.5 (339 total), [run 49017970343](https://github.com/linkingtechnologies/grugletdb/actions/runs/49017970343). Associative alias spelling passed all profiles on ADOdb 5.22.12.

CI fetches the two unmodified Camila files at the authoritative revision, verifies their Git blob IDs, fetches the exact ADOdb commit 51e7797ab0a1040ecca15c6bd08f7f4927f0af9a (Camila composer.lock 51e7797), and installs pinned PSR interfaces in temporary directories. No external code is bundled in GrugletDB. The existing contract is also rerun against the pinned ADOdb. New tests/adodb/camila_adapter.php instantiates real GenericDB with its ADOdb switch and an injected application connection, then exercises the actual CamilaApiAdodbPdo/Statement and table reflection: aliases, metadata, parameter binding, fetch cursor, affected rows, last ID, errors, GenID, transactions and reopen on memory/local/encrypted. This is not full HTTP or Camila bootstrap, and does not qualify WorkTable route authorization or its generated audit SQL. PHP 8.3–8.5 matrix; results pending. No engine or Camila source changes.

## QA0.4c.2b.1 — Reflection fixture alignment

At 1ac1fee9a40df968d7634b824f4223a3d6320791 ([run 49018488864](https://github.com/linkingtechnologies/grugletdb/actions/runs/49018488864)), dependency retrieval, the pinned ADOdb contract (113 checks per PHP version) and actual adapter alias checks passed; the actual adapter test stopped at table reflection on all three PHP versions. Camila GenericReflection::getTables filters both the configured allowlist (['all'] or explicit names) and CAMILA_TABLE_WORKP prefix. The fixture incorrectly supplied an empty allowlist, unprefixed tables and no prefix constant. The corrected fixture defines a synthetic WorkTable prefix, creates two matching tables plus a nonmatching private table, selects ['all'], asserts exact logical/physical names and types, explicit and empty allowlists, and calls actual column/PK/FK reflection. All previous adapter assertions remain. No production code changes. CI revalidation pending.

## QA0.4c.3a — REST request differential

QA0.4c.2b.1 at 9f223af6d277486b0b7a419f413bba0c0cccfe3c passed [Alpha run 49020553252](https://github.com/linkingtechnologies/grugletdb/actions/runs/49020553252) and Distribution: 597 actual adapter checks and 678 driver contract checks across two ADOdb versions and three PHP versions.

New camila_rest.php exercises original Camila Api::handle, router, RecordController, RecordService, reflection and actual adapter with PSR-7 HTTP request/response objects. Each request creates a fresh Api object; separate processes run SQLite/native PDO, GrugletDB local and encrypted. Synthetic WorkTable includes audit fields; UUID generation disabled for deterministic IDs. Tests include read/list/filter/page/distinct, missing table/record, create/update/increment/delete, batch commit and duplicate rollback, HTTP error codes, final persisted rows. Compare all decoded response bodies and statuses without exemptions; final state excludes wall-clock timestamp fields and the sequence counter (documented different rollback semantics). No HTTP socket, production middleware, auth, plugin, OpenAPI/describe or full Camila bootstrap certification yet. No source changes to either engine or Camila. CI pending.

## QA0.4c.3b — Loopback HTTP integration

QA0.4c.3a at e355d0537be2a22b8942927cd4647a8ecf8c56c2 passed Alpha and Distribution ([run 49021309246](https://github.com/linkingtechnologies/grugletdb/actions/runs/49021309246)): 108 response comparisons and six final state comparisons, zero differences.

The new camila_http.py launches a PHP built-in server on 127.0.0.1 only, with an isolated temporary database for each SQLite/local/encrypted profile. The original Camila RequestFactory::fromGlobals, Api::handle and ResponseUtils::output handle real HTTP requests; every request opens/closes the database. The fixture is seeded once via CLI, not by requests. The same 18 requests are compared against the successful PSR-7 corpus generated earlier in the same CI job, including status and typed JSON. A server stop/restart and final GET check persistence. Bounded startup/request timeouts and process cleanup, failure logs on stderr. No full Camila production bootstrap, authentication, UUID generation, permissions, plugins or concurrent HTTP clients in this milestone; test-only router is explicitly guarded and unauthenticated. No production code change. PHP 8.3–8.5 matrix, pinned Nyholm server request dependency. CI pending.

## QA0.4c.4a/b — Native and ADOdb performance baseline

HTTP qualification at 0b9977fb14947319acc89e8248161a0476b372af passed 162 responses and nine restart checks. New benchmark uses same PHP runtime, SQLite WAL/FULL and default durable lsm-group LocalStore, fixed synthetic data, native and ADOdb layers, 1k/10k default CI and optional 100k. Measures warm query groups, durable individual writes and reopen+read, raw samples, p50/p95/p99, throughput estimate, peak process memory, final file bytes and available Gruglet sync counters. Results compared exactly per layer; no latency gate before evidence. Reopen is not cold OS cache. SQLite sync counters unavailable. CI report checkpoints and fails on mismatch. HTTP timing, batch/GenID, concurrency and optimization remain pending; no performance claim until measured.

## QA0.4c.4c/d — HTTP and concurrent baseline

Native/ADOdb run 49022365019 passed 3120 samples with matching results. At 10k rows ADOdb p95 GrugletDB vs SQLite (ms): PK .307/.014; UUID .351/.013; count/page 11.774/.043; sort/limit 66.507/.026; distinct 5.408/.020. First priority is scalable query execution, not speculative driver tuning. Single runner, 30 samples, not a statistically robust release gate.

New benchmarks/camila_http.py reuses the actual Camila loopback test router with opt-in larger synthetic data. PHP built-in multi-worker server, fresh request connections, 1/4/16 concurrent clients, 1k/10k rows, SQLite and default durable local GrugletDB. Reads: PK, count/page, sort/page, distinct. Concurrent PATCH on disjoint rows: exact affected counts and final quantities; no retries or error suppression. Reports client-observed latencies and aggregate wall-clock throughput, raw samples, partial checkpoints. SQLite WAL persistent, FULL default on fresh PDO; ADOdb setup also sets FULL/busy_timeout. No production bootstrap/auth, no mixed workload, no concurrent GenID or same-row update qualification here. CI results pending. No engine changes. 100k is optional, not part of initial CI.

## QA0.4c.4d.1 — SQLite concurrent fixture alignment

Run 49022846212 failed on SQLite 1000 rows / 4 clients during a read: bootstrap runSql reported database is locked. Both single-client configurations completed. WAL was being reconfigured for every request before installing the busy handler. Set busy_timeout=10000 first, set persistent WAL only during CLI seeding, retain synchronous=FULL on each ADOdb connection, and configure Camila's independent SQLite PDO connection via its original GenericDB command option (busy_timeout). HTTP failures now include backend, dataset, concurrency, method, path, status and response body; the partial report records failed configuration. No application retries, no reduced concurrency, no engine changes. CI pending.
