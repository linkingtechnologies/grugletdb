# QA0.4c.5a.1 — Ordered Secondary Index Architecture Audit

Status: static architecture audit; proposal only, not a normative wire format or implementation. PHP reference at 39d09366188ea8cd7fdb25c1317ee8ffa46bf5be. No engine changes.

## Qualified baseline

Alpha, Distribution and Composer, and Camila Performance workflows passed at the reference commit. [Performance run 49023260500](https://github.com/linkingtechnologies/grugletdb/actions/runs/49023260500): 3,120 native/ADOdb and 4,200 HTTP measurements, matching results as reported in the qualification handoff. SQLite PDO WAL/FULL versus durable LocalStore lsm-group, same PHP runtime, 1k/10k rows, HTTP concurrency 1/4/16. 100k remains open. Single runner; not a rigid statistical gate.

At 10k rows, HTTP p95 in ms (1/4/16 clients): PK 11.479/21.932/113.732; count+page 155.306/509.155/2263.638; order 96.823/316.829/1197.836; distinct 46.444/167.742/1079.642; PATCH 13.025/35.047/219.694. At 16 clients, SQLite versus GrugletDB req/s: PK 1163.63/205.78; count+page 1111.60/8.36; order 1171.82/15.37; distinct 773.55/27.00; PATCH 762.48/119.09. Prioritize SQL access paths; these timings do not isolate individual engine costs.

## Existing implementation

- Connection.php:366–371 sign-biases ROWID into fixed-width hex. Database.php:420 and 816 expose bounded range iteration and reverse flags; qualify efficiency and semantics per profile.
- Connection.php:577–625 uses sql:x: secondary entries and sql:u: uniqueness guards. valueKey normalizes integral REAL where possible and returns bin2hex(Values::encodeRow([$v])) . ':'. tuple folds collation before encoding; rowid suffix breaks ties; unique guard omitted for NULL-containing tuples.
- Values.php:132–183 defines SQL comparison and folding; 243–265 GRS1 serializes type tags, signed integer/IEEE double bytes and length-prefixed text/blob. This is not a memcomparable SQL key: negative integers and doubles, interleaved numeric classes, and length-first strings disagree with SQL order (e.g. z versus aa). Hex does not repair it.
- Connection.php:691–860 uses PK equality/ranges, equality prefixes, bounded IN probes and OR unions. Secondary inequalities are not ordered range bounds. Candidates fetch base rows and recheck predicates; unions deduplicate and return ROWID order.
- Connection.php:1352–1490 eliminates sorting only for proven ROWID order; reverse ROWID optimization is limited to BinaryLsm. TopN retains at most LIMIT+OFFSET <= 1024 but consumes candidates; larger sorts materialize subject to memory budgets. DISTINCT uses a seen set; COUNT consumes qualifying rows. Sorting alone cannot solve the scan cost.

## O1 proposal — isolated ordered codec

Unsigned lexicographic byte comparison must agree with Values::compareWith and SQLite reference semantics after SQL affinity and collation decisions. Classes: NULL, numeric (INTEGER and REAL together), TEXT, BLOB. Equal numeric values must encode identically. Preserve signed int64, values beyond 2^53, INT64_MIN/MAX, subnormal doubles, infinities, signed zero, NaN normalization according to supported SQL value semantics, BINARY/NOCASE/RTRIM, empty strings, NUL, FF, composite prefixes and rowid tie-breaker.

Candidate numeric design, not frozen: ordered categories negative infinity, negative finite, zero, positive finite, positive infinity; normalized binary exponent with bias 1074 as uint16 big-endian and exact normalized 64-bit significand; complement magnitude bytes for negative finite values. Define exponent convention and tags in codec milestone. Avoid lossy int-to-double conversions. Canonicalize equivalent integers/reals and both zero signs; explicitly resolve NaN handling against PHP normalization and SQLite before claiming support. Verify boundaries and exact equality, not merely monotonicity on typical values.

TEXT/BLOB candidate: separate class tags, fold supported text collation before encoding, escape 00 as 00 FF, terminate with 00 00. Prove prefix freedom, byte order, tuple concatenation, bounds and stable signed ROWID suffix. No encoding is approved for persisted use until independent vectors pass.

## Persistent compatibility

Evaluate separate sql:o1: namespace with explicit format version; do not reinterpret sql:x: legacy entries. Keep sql:u: guards unchanged initially. An index-local marker cannot prevent an old writer from modifying a database without maintaining O1. Require a database-level compatible writer admission mechanism or proven exclusive offline migration that old writers cannot bypass; if existing versions cannot be fenced, do not enable O1 for mixed-version access. Specify fail-closed open/write behavior, rollback/downgrade policy, atomic rebuild and publication, concurrent writer conflicts, crash recovery, backup/restore, encrypted profiles and cross-language binary vectors. Validate key length limits and write amplification. No migration occurs in this milestone.

## Planner and execution

Start with conservative equality prefixes plus one range component; prove inclusive/exclusive bounds and residual predicate checks. Only remove ORDER BY when index columns, collation, affinity, direction and equality prefix prove compatible. Qualify reverse scans, reject unsupported mixed directions and retain sort fallback. LIMIT/OFFSET may stop early only after residual predicates and proven order. COUNT, DISTINCT and covering indexes are separate work: visibility, duplicates, NULL semantics and snapshot correctness must be established before bypassing base rows.

Representative tests: category equality with ORDER BY qty,id and LIMIT/OFFSET using (category,qty); qty BETWEEN bounds with ORDER BY qty,id; category equality plus qty range; matching COUNT; DISTINCT category ORDER BY category. Include descending, mismatched collation, NULL, ties, legacy indexes, residual filters, empty ranges and deep offsets. Use explicit unique tie-breakers for ordered differential tests.

## Software archaeology

Preserved SQLite where.c and whereexpr.c are candidates for planner eligibility and constraint analysis; select.c for ordering and aggregate optimizations; analyze.c for selectivity. SQLite B-tree record comparison is not itself a memcomparable LSM codec. SlateDB sorted-run/block structures (including reference/slatedb/slatedb/src/format/block.rs) are candidates for ordered iteration, not SQL type encoding. Posql is a candidate for SQL compatibility comparisons, not evidence of an ordered codec. These are provenance leads, not claims of copied or translated code. Review actual algorithms and licenses before adaptation, and update CODE_PROVENANCE.md if incorporated.

## Roadmap and gates

- QA0.4c.5a.2a: isolated O1 codec, property and boundary tests, no planner activation.
- QA0.4c.5a.2b: independent Python/PHP vectors, Haxe-compatible specification, malformed inputs and reproducibility.
- QA0.4c.5a.2c: versioning and writer compatibility, fail-closed legacy protection.
- QA0.4c.5a.2d: transactional rebuild, mutation, rollback, reopen, crash, backup/restore and encryption.
- QA0.4c.5a.3: index-ordered scan planner, differential results and plan assertions.
- QA0.4c.5b: index-only COUNT.
- QA0.4c.5c: index-only DISTINCT.
- QA0.4c.5d: covering indexes.
- QA0.4c.5e: connection opening.
- QA0.4c.5f: write amplification and commit.
- QA0.4c.6: permanent performance regression gate.
- QA0.5: storage qualification.
- DA0: multi-dialect architecture readiness.

Preserve SQLLogicTest and all application/ADOdb/Camila suites and profiles. Compare indexed/unindexed execution at 1k/10k and optional 100k; measure rows examined, p50/p95/p99, raw samples, throughput, memory, disk and sync metrics under comparable durability. Do not weaken SQL semantics or durability. No claimed performance improvement, new format qualification, or production readiness from this audit.

## QA0.4c.5a.2a — Isolated PHP candidate

New src/Sql/OrderedKey.php is explicitly loaded by tests only. No planner, catalog, persisted index, uniqueness guard, public bootstrap or Haxe changes. O1 candidate tags in hex: 10 NULL, 20 numeric, 30 TEXT, 40 BLOB. Numeric subcategories 10 negative infinity, 20 negative finite, 30 zero, 40 positive finite, 50 positive infinity. Finite magnitude is uint16 big-endian exponent + 1074 followed by an exact normalized uint64 significand (top bit set); value = significand * 2^(exponent-63). Negative finite complements all ten magnitude bytes. Integer magnitude uses bytewise two's complement, including INT64_MIN; REAL uses IEEE binary64 bits including subnormals. Equivalent numeric values and signed zero share keys. NaN normalizes to NULL via Values::normalize. TEXT/BLOB use 00 FF escaping and 00 00 termination; text uses current Values folding. Tuple concatenation permits prefix scans; rowid helper produces eight sign-biased bytes. No stable format promise, decoder, migration or storage admission is introduced.

Tests compare binary keys with the actual PHP Values comparator over boundary cases and seeded raw bit patterns, including equality, component prefix freedom, collations, tuples, rowids and a small set of explicit hex examples. Added to existing Alpha smoke without removing tests. This is not independent SQLite conformance: in particular embedded NUL under NOCASE must be separately investigated against SQLite before activation, and affinity remains caller responsibility. Independent Python vectors and SQLite differential qualification remain open in QA0.4c.5a.2b; writer protection and migration remain open. No performance claim. CI pending.

## QA0.4c.5a.2b — Independent vectors and SQLite diagnostic

QA0.4c.5a.2a passed all four workflows at 73bc727c4fb1ed390b08dfeabfc8f5349b1866dd. New independent Python oracle derives normalized significands via exact rational arithmetic and compares deterministic scalar/composite and ROWID byte vectors with PHP; invalid encoder inputs are checked. SQLite ordering and adjacent equality checks use an explicit stable row ID and restricted TEXT domain (valid UTF-8; no embedded NUL for NOCASE). The NUL/NOCASE counterexample is reported separately as an unresolved activation blocker: SQLite built-in NOCASE and current PHP folding need not agree. Do not enable O1 for such collations until full semantics are resolved. No decoder, persisted format, migration, planner or Haxe changes. CI pending.

## QA0.4c.5a.2c — Reserved compatibility epoch

Previous CI passed at da473fe8eaf43f3eeca3f7fda811ec963f590285. With no existing production users, prefer offline recreation/rebuild and one future O1 index format; no dual write or online migration. Reserve integer manifest v4, rejected by both the existing legacy manifest parser and the current build. Centralize supported format admission and explicitly reject attempts to publish a legacy descendant of an unsupported parent. Tests inject a synthetic future HEAD and check rejection, unchanged HEAD and legacy data, including an already-open transaction, group planning, compaction, backup and SQL admission on memory/plain/encrypted profiles. Existing formats and writer behavior remain unchanged for supported parents. This is the fail-closed preparation, not v4 activation: no actual O1 database can be opened or created yet. Exact v4 state schema, lifecycle, old executable concurrency tests, NOCASE/NUL semantics, maintenance/restore/rekey and remote profile qualification are activation gates. CI pending.

## QA0.4c.5a.2d — Opt-in new database profile

Introduces lsm-o1 for memory and local stores (including encrypted), no automatic migration and no dual writes. Manifest v4 requires sql_index_format O1, binary run_refs, and an explicitly selected O1 database. The legacy profile refuses v4 and O1 refuses legacy manifests. Secondary tuples are colon-delimited lowercase hex of O1 components, in sql:o1:; unique guards retain sql:u: namespace but use the same O1 tuple in this disjoint database epoch. GRS1 rows unchanged. Equality paths and ANALYZE reuse component framing. No index-ordered planner yet. Existing NOCASE semantics retained; SQLite NUL/NOCASE discrepancy remains an activation blocker for general order optimization. Tests cover new database lifecycle, integrity, local archive and snapshot copy. Full crash, concurrent writer, rekey and application qualification of the O1 profile remain open; remote profiles excluded. CI pending.

## QA0.4c.5a.3a — Conservative index-ordered scan

Previous CI passed at ded79bb612a28f97fe9b5e221ca6bb30c9a06bdf. First planner activation is opt-in lsm-o1 only, simple non-aggregate non-DISTINCT SELECT with positive LIMIT, unbounded table access and deterministic expressions. Requires exact full index tuple followed by explicit unshadowed ROWID/INTEGER PRIMARY KEY tie-break, uniform direction, BINARY collation throughout. Uses existing transaction range (full range OCC dependency even with early stop), residual WHERE, OFFSET and LIMIT pipeline. Selective paths, mixed directions, expressions, incomplete tuple/ties, NOCASE/RTRIM and unbounded output retain old sort. No claim for plain ORDER BY price without tie break yet. Tests compare against legacy sorted results and assert EXPLAIN, fallbacks and transaction overlay on memory/local/encrypted. SQLite-specific independent planner differential, selective ordered probes, relaxed tie policy and benchmarks remain open. No persisted-format changes. CI pending.

## QA0.4c.5a.3b — Generalized BINARY ordered scan

Previous CI passed at 08915986f4c4a26502a37950a56212517f620a31. Allow ORDER BY matching a leading index prefix without explicit ROWID, or full tuple plus ROWID as before. SQL ties are unspecified when no total order is requested. Permit unbounded output and reuse the exact existing single-index equality range when the same order proof applies; never discard a selective different path. Keep BINARY-only, uniform direction, deterministic simple SELECT, residual predicates and full-range OCC dependency. No new persisted format or secondary inequality range optimization. PHP regression compares complete total orders and projected ordered values; independent SQLite differential uses deterministic mixed storage classes, ties, NULL, signed int64, embedded NUL, BLOB, LIMIT/OFFSET and residual predicates. Non-BINARY collations, equality-prefix skipping and cost calibration remain open. No benchmark claim. CI pending.

## QA0.4c.5b — Index-only COUNT

Opt-in O1 simple single COUNT aggregate. Unfiltered COUNT(*) or proven non-null column uses an index range or table keys without SQL row decoding. BINARY equality conjunctions on an exact leading index prefix can count directly; nullable COUNT(column) skips NULL if the column is the next index component. No approximate statistics or persistent counters. Every range uses existing transaction visibility and OCC registration, including overlays. Residual predicates, repeated terms, NULL equality, non-BINARY comparison, expressions and DISTINCT fall back. Independent SQLite tests cover empty tables, affinity, composite prefixes, nullable counts, limits, rollback and fallback. No performance measurements or crash/concurrent writer qualification specific to this optimization yet. CI pending.

## QA0.4c.5c — Ordered DISTINCT

O1 COUNT(DISTINCT direct column) uses only index keys when the counted column is fixed by an exact BINARY equality prefix or immediately follows it. Excludes NULL and counts adjacent distinct components, without a global set or row fetch. SELECT DISTINCT direct BINARY projected index prefix without WHERE streams one representative base row per distinct tuple; this intentionally preserves original storage class and avoids decoding O1's non-injective numeric representation. Uniform matching ORDER BY or no ORDER BY, existing LIMIT/OFFSET and transaction range dependencies. No claim of fully covering SELECT DISTINCT: one base row per group remains. Unsupported predicates, expressions, collations, mixed directions fall back. SQLite differential includes empty input, NULL, composite prefixes, transaction overlays and rollback. No persistent format change. CI pending.

### QA0.4c.5c correction

CI at b1103d0 found a PHP method collision: Connection::distinctRows overrode the Queries trait's existing compound-query helper, producing TypeError in UNION reports. Rename only the O1 iterator to orderedDistinctRows; retain the compound helper and add compound SQL regressions alongside O1 DISTINCT tests. No format changes or weakened checks. CI pending.

## QA0.4c.5d — Covering O1 reads

O1 entry values now carry GRS1 indexed-column payloads; legacy entry values remain empty. Earlier O1 empty payloads retain base-row fallback. Covering proof accepts single secondary range with all required projection, residual and sort columns present (including ROWID/PK); unknown expression forms and other access paths fall back. Payloads retain original storage classes, are checked against the key on read and compared byte-for-byte against the base row during integrity checks. ANALYZE accepts typed payloads. Existing transaction ranges track payload changes, including changes with unchanged keys. No new manifest version; prior O1 executables that assume empty payloads must not be used for maintenance, and old writers may remove payloads (safe fallback in new readers). Tests cover mixed numeric classes, rollback, mixed old/new entries, compaction, integrity and memory/plain/encrypted. DISTINCT representative fetch optimization, unique guard covering, SQLite-independent covering differential and performance qualification remain open. CI pending.

### QA0.4c.5d correction

Alpha CI at 70aada2 failed on the covering plan assertion for a five-row table after ANALYZE. For a single estimated match, the existing cost formula yields 4*1+2=6 versus a scan cost of 5; the scan is therefore intentional. Preserve the planner and exact result checks, require covering before ANALYZE and the expected ROWID scan after ANALYZE for this query, and continue requiring covering on the compatible ordered queries. No engine changes. CI pending.

## QA0.4c.5e.1 — Established local open lock admission

Initialized local stores validate STORAGE_MODE, encryption identity and current HEAD under a shared commit lock. Missing mode or initialization marker retains exclusive recovery. Inspection behavior, directory fsync barriers, publication and transaction visibility unchanged. Nonblocking admission tests cover plain/encrypted stores, wrong keys, fresh HEAD after commits and exclusive recovery of missing marker. No persistent format change. Performance effect requires repeat benchmark; this is a contention reduction, not a measured latency claim. CI pending.

## M1 — Filtered covering DISTINCT

Extend ordered DISTINCT to exact BINARY literal/parameter equality conjunctions on a leading index prefix. The projected tuple must be a leading index prefix or the consecutive suffix after the fixed prefix. Keep residual SQL evaluation, reject arbitrary predicates, and use typed covering payloads for representative rows with legacy empty-payload fallback. No persisted-format change. Existing and new SQLite differential tests remain enabled. Other M1 optimization work and final benchmark remain open. CI pending.

## M1 — O1 secondary ranges and equality suffix ordering

Add BINARY secondary inequality bounds (including BETWEEN) after a fixed equality prefix, retaining residual WHERE evaluation, existing transaction range visibility and legacy fallbacks. Exact fixed-prefix scans can satisfy ORDER BY on the remaining consecutive columns. Covering proof accepts BETWEEN expression trees. No persistent format changes. Existing mixed-direction sorts remain fallback; further connection opening optimization and unique guard covering are not included. Benchmark triggered by workflow change. CI pending.

### M1 range-order regression

Alpha qualification exposed a short-index selection that lost an existing composite O1 ordering. Preserve identical component bounds when selecting a longer BINARY index with the selected index as its leading tuple. Do not change unrelated access paths or relax the existing plan assertion. Add composite lower/upper/BETWEEN and equality-suffix regressions; preserve rowid alias support. CI pending.

### M1 mixed rowid direction and unique covering

Support an otherwise uniform full index suffix followed by an opposite-direction rowid using bounded per-tuple scans. No group materialization; retain the full original range registration and base-row fallback for non-covering queries. General mixed index-column directions remain sorted fallback. Unique guards can resolve their O1 typed entry directly with the earlier empty-payload fallback. Add legacy and SQLite differential tests. No durable storage or format change. Additional connection-open fsync removal is deferred pending a crash-safe proof; the established shared-lock improvement remains enabled. CI and comparative benchmark pending.

## M1 closure — SQL performance completion

Qualified implementation: `d234da4306aa2e62683c061d68aca842a86bdde6`. All five push workflows completed successfully (Alpha, shared SQL, application conformance, distribution/Composer, Camila performance). Final benchmark run: 49037219437; pre-M1 comparison run: 49033055200.

M1 is functionally closed, not a claim of overall performance parity or production readiness. Delivered shared-lock initialized open, filtered and covering DISTINCT, BINARY secondary ranges, equality-suffix ordering, composite range ordering, BETWEEN covering, opposite ROWID direction after a uniform index suffix, and unique covering. General mixed index-column direction still uses sort fallback. No durable-format change.

Native 10,000 rows, p95 ms (pre-M1 O1 / final O1): sort_limit 51.808 / 2.981; count_page 4.886 / 5.136; distinct 1.266 / 1.355; range 1.836 / 4.436; prefix 1.201 / 1.952; insert 5.522 / 5.406; update 6.297 / 6.032; reopen_read 2.489 / 3.429. Final native delete 18.944 ms versus same-run legacy 6.358 ms. Final native O1 sort_limit 2.981 ms versus same-run legacy 118.117 ms.

HTTP 10,000 rows, 16 clients, requests/s (pre-M1 O1 / final O1): pk 224.23 / 141.85; count_page 10.60 / 68.12; sort_limit 19.43 / 34.26; distinct 60.81 / 38.12; increment 142.43 / 81.52. Final same-run legacy requests/s: pk 129.01; count_page 4.68; sort_limit 8.79; distinct 15.78; increment 77.84. Final same-run SQLite requests/s: pk 754.34; count_page 714.94; sort_limit 730.72; distinct 603.91; increment 564.19.

M2 carryover: repeat matched benchmarks, investigate range/prefix/delete/reopen and HTTP regressions or runner variability, establish regression thresholds, evaluate write amplification, compaction and commit cost, and investigate additional connection-open optimizations only with crash-safe proof. Retain all initialization fsync barriers, identity validation and fresh HEAD reads. No weakening of durability to improve benchmark scores. M1 closure accepts these explicit follow-ups; M2 is not implemented here.

## M2.A — Storage measurement baseline

Measure process-local temp bytes actually written, sealed object publication bytes/counts, content-addressed reuse, and successful file/directory fsync time. Existing barriers remain unchanged. The concurrent KV benchmark reports timed worker deltas, committed logical key+value bytes, temp-write amplification, transaction and compaction counters; max counters aggregate by maximum. These are userspace counters, not physical disk write amplification; group leader I/O is attributed to the publishing process and totals are aggregated across workers. SQLite physical amplification is not inferred. Maintenance trials rotate group/O1 threshold 0/32 and SQLite WAL FULL, with verified per-key digest and post-GC verification. Repeat three times by default. CI qualification pending; no performance conclusion yet.

### M2.B — Coordinated local object publication

Reuse the established local group object-directory batching protocol for coordinated publish callbacks (individual commit manifests and compaction publication). File fsyncs remain per object; flush the dirty objects directory before HEAD rename. Clear batching flags on all failures; unreachable immutable objects are safe and reuse re-establishes the directory barrier. Objects prepared outside the callback retain their original immediate barriers. No change to CAS, queue recovery, encryption or disk format. Regression checks cover exact barrier counts on an initialized store, ordering of failpoints, aborted builds, orphan reuse, subsequent commit and integrity in plaintext and encrypted stores. CI and benchmark pending. This is a bounded first M2.B optimization, not a claim that compaction write amplification is solved.

### M2.B — Group manifest reuse

Decode the identity-checked current head once within planGroup and reuse its raw metadata for state validation, history lookup and descendant timestamp. No cache across publication calls, no skipped history traversal, no change to acknowledgement recovery or OCC. Public manifest creation and fresh reads retain existing behavior. Add group read/reuse counters and assert one parent read, two reuses, monotonic timestamp and committed transaction lookup in the existing group test. CI pending.

### M2.B — Compaction output directory batching

Coalesce output object-directory fsyncs during local full/partial compaction while the existing shared maintenance lease prevents GC and the compaction lock excludes another merge. Do not hold commit.lock during the merge. Each file retains its own fsync; all output names become durable before returning to the existing publication/rebase protocol. Manifest publication uses its separate coordinated batch. Failed stages leave unreachable objects and reset batching state. No change to merge selection, tombstone retention, snapshot semantics or persisted format. Add multi-block plain/encrypted regression with injected before/after stage barrier errors, exact directory barrier counts, snapshot and post-GC verification. This reduces synchronization amplification, not necessarily logical bytes rewritten; benchmark and byte-budget tuning remain pending.

### M2.C — Local immutable state reuse

Extend the existing single-state packed binary cache to coordinated LocalStore binary profiles, including O1. Key by the exact snapshot ID; each transaction still obtains fresh HEAD under the existing lock and maintenance lease. No cross-process or cross-connection cache. Explicit fresh reads bypass and invalidate the matching cached state. Remote and other engine behavior remains unchanged. Add counters and tests for hits, independent writer visibility, historic snapshots, fresh reads and integrity in both plain and encrypted stores. No initialization or recovery fsync removed. This optimizes repeated transactions on an open connection, not cold reopen itself. CI and benchmark pending.

### M2.C — O1 range bounds and reopen attribution

Exclude the NULL component from ordinary O1 inequality ranges: NULL cannot satisfy the residual comparison, so its entries need not be visited. Preserve all remaining ordered types and residual evaluation. Do not treat declared columns named rowid/_rowid_/oid as implicit covering columns or physical ROWID ordering. Add upper-only, BETWEEN and contradictory-bound covering regressions. Split the existing Camila reopen benchmark into open, first read and close timings while preserving its original total and verifying every reopened result. No initialization fsync removed: safe cold-open barrier reduction remains deferred until a crash-proof protocol is available. The range improvement is bounded; no unverified selectivity heuristic or speed claim. CI and matched benchmark pending.

## M2.D — Performance qualification and regression evidence

All five workflows triggered by efa8b36 succeeded. Storage baseline M2.A run 49080722725 and latest storage run 49085715069 (745b608) each contain 60 verified trials. Four workers, 1000 keys, median of three trials, ops/s before / after: group threshold 0 disjoint 512.6 / 618.3, mixed 1944.3 / 2022.6; group threshold 32 disjoint 431.7 / 570.9, mixed 1921 / 2274.8; O1 threshold 0 disjoint 367.7 / 446.9, mixed 1852.1 / 2039.4; O1 threshold 32 disjoint 361.2 / 456.4, mixed 1683.8 / 2005.2. SQLite control also varied: disjoint 1658.4 / 2320.7, mixed 4385.7 / 4111.1. Do not infer causation or hardware-normalized gains from these separate CI runs.

Camila run 49086871126, 10000 rows, native O1 p95 ms versus M1: sort 2.981 / 2.762, count_page 5.136 / 2.242, distinct 1.355 / .531, range 4.436 / 2.878, prefix 1.952 / 1.074, insert 5.406 / 4.479, update 6.032 / 5.283, delete 18.944 / 4.589, reopen_read 3.429 / 2.178. Native O1 reopen_open_only .210 ms, first_read 2.120 ms; ADOdb open_only 2.694 ms, first_read .203 ms. Percentiles of separate components are not additive. HTTP O1 at 16 clients, M1 / M2 requests/s: pk 141.85 / 268.8, count_page 68.12 / 117.14, sort_limit 34.26 / 67.4, distinct 38.12 / 70.45, increment 81.52 / 167.81. Same-run SQLite is still substantially faster. Range/prefix/relation_in remain slower on O1 than legacy in this run.

Add a repeatable storage regression evaluator against the recorded M2.A median matrix. Fail on missing, duplicate, mismatched or unverified trials and nonpositive/nonfinite timings. Performance warnings: throughput below 75% of baseline both absolute and relative to same-run SQLite control, or p95 above twice baseline. These thresholds are provisional advisory signals on shared runners, not absolute release SLOs; a repeated controlled run is required before declaring a regression. Self-tests exercise PASS, REVIEW and invalid evidence. Existing correctness gates remain mandatory. No change to storage format or durability. Cold-opening fsync reduction and remaining O1 range/IN costs are explicit follow-ups, not solved. M2.D gate pending the new workflow.

## M2 closure — Storage performance and benchmark

Qualified implementation: 41157433763a57fc0674dde419827089f3078ef6. All three triggered workflows passed (Alpha, distribution/Composer, storage performance); preceding implementation efa8b36 passed all five triggered workflows. Final storage run 49087705751 completed 60 verified trials and returned advisory PASS with no REVIEW flags. Four-worker median ops/s, M2.A / final: group threshold 0 disjoint 512.6 / 581.0, mixed 1944.3 / 2318.1; group threshold 32 disjoint 431.7 / 561.0, mixed 1921 / 2269.7; O1 threshold 0 disjoint 367.7 / 394.2, mixed 1852.1 / 2010.9; O1 threshold 32 disjoint 361.2 / 407.6, mixed 1683.8 / 1967.7. Different shared runners preclude causal attribution. M2 is closed within its implemented scope, not a claim of SQLite parity, physical write amplification reduction or production readiness. Cold-open durability barriers, byte-budget tuning and remaining range/IN costs are retained follow-ups. No persistent format change.

## M3 — Reliability and durability entry criteria

Start from qualified M2. Audit existing local crash/failpoint, OCC, encryption, GC, backup and restore coverage before adding tests. Prioritize publication boundaries introduced by M2 (staged compaction and coordinated object batching), process termination and recovery, competing writers and compaction rebase, and backup/restore under concurrency. Distinguish process-kill tests from actual power-loss proof. Distributed filesystem/backend qualification requires explicit filesystem semantics and appropriate test environments; local CI cannot certify it. Keep all existing tests and durability barriers, update the release manifest, and require green qualification before closure. M3 implementation remains open.

### M3.A — Compaction crash qualification

Extend existing actual SIGKILL compaction tests from HEAD rename boundaries to both occurrences of before/after object batch sync (output staging and manifest publication). Retain historical checkpoint, exact logical rows, physical integrity and post-GC verification; assert exact original HEAD for every pre-publication interruption. Plain and encrypted packed local storage, twelve process-kill cases, now mandatory in Alpha qualification on PHP 8.3–8.5. This is process termination evidence, not power-loss certification. No engine or persisted-format modification. CI pending.

### M3.B — Mandatory OCC and transaction-history regression

Promote the existing low-level OCC, HC-tree stale-update and conflict scenarios, range validation and group-overlay tests, and three seeded SQLite transaction-history differential cases to the mandatory Alpha qualification matrix. Existing historical cases are retained. The M3.A compaction crash suite passed Alpha and Distribution qualification at 82a23e0 (runs 49090274918 and 49090274888). New gates await CI; concurrent compaction rebase, encrypted group crash matrix and deterministic multiprocess stress remain open. No engine or persistent-format change.

### M3.B — Concurrent publication and stress gates

Previous OCC/history gates passed at 6ba547f (Alpha 49092054297, Distribution 49092054486). Extend the existing compaction process harness with a deterministic resume gate after the staged output directory barrier: an independent writer must publish before compaction resumes. Verify the rebased run count, updated/deleted/recreated keys, exact historical checkpoint, transaction recognition, physical integrity and post-GC contents in plain and encrypted packed stores. Run the existing seven-case group commit matrix with a temporary encryption key in addition to the plaintext matrix. Reuse the existing benchmark verifier for hot, disjoint and mixed workloads on lsm-group and lsm-o1 (four workers, 24 operations each, 128 initial rows); assert exact independent dataset digest and acknowledged operation counts. All gates are mandatory in Alpha CI. No engine changes. Qualification pending; process-kill tests do not certify power loss.

### M3.C — Online backup, restore and GC qualification

M3.B passed at 0de7769 (Alpha 49093129033, Distribution 49093129000). Promote existing backup ALTER/cascade and constraints/sequence restore tests, multiprocess backup crash recovery, CLI busy-GC and maintenance lease tests to mandatory Alpha qualification. Extend the existing backup process harness: while the archive publication is paused, an independent writer and compaction must finish; source and archive maintenance exclusion must still hold. After SIGKILL, verify the expected catalog boundary, capture the complete incremental history including the compaction, and restore the initial, intermediate, writer and latest snapshots to separate destinations with exact expected keys. Both plaintext and encrypted cases; retain all previous assertions. Existing key rotation, encrypted integrity, corruption and fail-closed archive GC gates remain mandatory. No engine or format change. Qualification pending; local process termination is not power-loss proof. Extended ledger stress and filesystem qualification remain follow-ups.

### M3.D — Local reliability evidence and filesystem boundary

M3.C passed at 6b31b3e (Alpha 49094206991, Distribution 49094207032). Add mandatory local lock recovery, independent external-witness protocol rehearsal (49 durable ACKs and one interrupted intent, plaintext and encrypted), and the existing eight-worker, 80-transfer-per-worker ledger campaign with serial DAG replay, exact ACK reconciliation, concurrent backups and post-GC integrity. Persist environment, witness, scan, verdict and ledger reports per PHP matrix job. The witness rehearsal terminates a disposable local process only; no physical interruption is performed. See LOCAL_QUALIFICATION.md for filesystem scope. Qualification pending; actual target filesystem and hardware power-loss campaigns remain external prerequisites, not completed by this change. No engine or format change.

## M3 closure — Local reliability and durability

Qualified implementation 27f263b2526c82df7067acef63466e80432d05de: Alpha run 49094929305 and Distribution run 49094929371 both succeeded. Local reliability evidence artifacts for PHP 8.3, 8.4 and 8.5 are present (16668272288, 16668550460, 16667804176 respectively). M3.A–D are closed within the implemented local CI scope. No claim of physical power-loss qualification, target-device endurance, distributed filesystem safety, independent audit or production readiness. These external prerequisites remain tracked in RELEASE_READINESS.md and LOCAL_QUALIFICATION.md.

## M4 — Scalability and format stabilization

Start with reproducible bounded-memory tests and a format audit before changing the engine. M4.A extends the existing 100,000-key large transaction regression: stream every record after reopening, verify exact count and compare a SHA-256 digest against an independently generated lexically ordered dataset without allocating a second dataset. Retain the existing 96 MiB process limit and commit-overhead ceiling; this is a correctness baseline, not a throughput or maximum capacity claim. CI pending. Follow with scale tiers, compaction/GC cost and history growth, then normative format/version rules and explicit migration or rejection tests. O1 remains opt-in; no format freeze or compatibility promise yet.

### M4.A/B — Scale tiers and history reclamation

The full 100,000-key large transaction digest gate passed at 7b683a6 (Alpha 49096314424, Distribution 49096314368). Add a durable scale-history regression on packed and opt-in O1 local profiles, plain and encrypted, at 10,000 and 100,000 initial keys in 1,000-key batches. Deterministic 10% deletes and 10% updates, explicit compaction, pinned GC, exact historical digest, unpin/reclaim, reopen and exact current digest plus physical integrity. Record object bytes/counts at each phase, phase times and PHP peak allocation in per-runtime artifacts. 128 MiB memory limit; timing is observational, not a latency gate. Eight cases per PHP version. Existing 96 MiB large-transaction regression unchanged. Larger manual campaigns may use up to 1,000,000 keys with an appropriate memory limit; no maximum capacity claim. No engine or persistent-format change. CI pending.

### M4.C — Persistent format compatibility candidate

M4.A/B passed at 0462c8c (Alpha 49097413597, Distribution 49097413605). Replace the obsolete reservation-only manifest-4 text with the current binary-profile admission matrix and exact O1 scalar, numeric, byte-string, tuple and ROWID rules. Keep the existing independent rational oracle, legacy epoch rejection, and covering-payload checks. Extend O1 profile regression with invalid epoch, discriminator and state fixtures; require rejection by begin, fresh read, group planner, compaction and already-open writer, without HEAD changes, across memory/plain/encrypted. Explicitly document the unresolved embedded-NUL SQLite NOCASE difference and lack of an automated migration or independent writer guarantee. No persistent encoding or engine behavior change. CI pending. Full cross-runtime catalog/protocol qualification and any default-O1 decision remain separate.

### M4.D — Independent persisted manifest compatibility

M4.C passed at d708dd7 (Alpha 49098184299, Distribution 49098184210, Application 49098184333, Shared SQL 49098184287). Add independent Python-generated binary-profile manifest v1–v4 fixtures using the existing conformance block, bloom and descriptor oracle. Exercise exact content identities, local publication and reopen, tombstone/empty value semantics, physical integrity, incompatible profile rejection without HEAD change, supported descendant publication and reopen. All four cases mandatory on PHP 8.3–8.5. These are independently constructed wire fixtures, not databases captured from every historical release; no automatic migration or cross-runtime writer qualification. Existing packed and O1 vectors remain mandatory. No engine or format changes. CI pending.

## M4 closure — Scalability and format stabilization

Qualified implementation 07dbc52ea841b40294706451fa79057837da9796: Alpha 49100332215, Distribution 49100332273 and Shared SQL 49100332229 succeeded. M4.A–D closed in the tested scope, including independent manifest v1–v4 fixtures, 100,000-key scale tiers and O1 compatibility candidate. No format freeze, maximum capacity, automated migration or independent-writer certification.

## M5.A — Shared adapter admission

Define the existing batch and JSON-lines transport contract, add a reusable independent fixed-oracle admission runner with explicit adapter commands, and validate typed results, column labels, positional binding, commit/rollback, SQL error recovery and fresh session isolation. Add negative validator tests and mandatory PHP baseline admission evidence in Shared SQL CI. This qualifies the adapter protocol only, not another runtime or cross-runtime persistence. Existing full conformance gates unchanged. Haxe untouched. CI pending.

### M5.B/C — Bidirectional binary fixtures and portable transactions

M5.A passed at da2791f (Alpha 49101370872, Distribution 49101370850, Application 49101370854, Shared SQL 49101371001). Extend manifest fixture verification with an independent Python reader of the PHP-published descendant, checking referenced object identities, packed block slices, tombstone precedence and exact visible rows for v1–v4. Add reusable batch/stream transaction differential for three deterministic seeds against pinned SQLite, with savepoint rollback, commit, constraints and typed results. Mandatory Shared SQL report; existing full SQL and storage gates unchanged. This is PHP/Python fixture interoperability and PHP adapter qualification, not a second database engine or cross-runtime writer certification. Haxe untouched. CI pending.

### M5.D — Runtime capability evidence and M6 entry

M5.B/C passed at 8d840f0 (Alpha 49102399356, Distribution 49102399437, Application 49102399389, Shared SQL 49102399379). Consolidate PHP adapter, portable transaction and full shared SQL evidence into a fail-closed, commit-bound capability report. Recompute the SQL gate rather than trust a PASS label; verify exact admission and transaction counts and hash input reports. Negative tests cover missing reports, stale commit, wrong adapter, incomplete cases and altered SQL summary. The matrix explicitly leaves independent runtime writers and cross-runtime concurrency unqualified. M6 begins with the documented beta blockers; no version bump, tag, release or beta approval. CI pending. Haxe untouched.

## M5 closure

All four workflows passed at 8b000445dc4fe09fa7d41ccb6acbdb424b84e61c: Alpha 49103065889, Distribution 49103065873, Application 49103065870 and Shared SQL 49103065879. M5 is closed for the PHP adapter and independent Python fixtures; independent database runtimes are not qualified.

## M6.A/B/C/D — Local candidate evidence and support boundary

Bind structural distribution preflight, actual archive digests, mechanical provenance report and consumer-test log to the current checkout in a mandatory distribution CI gate. Preserve the reports for each PHP version. The gate runs only after successful consumer tests; it does not independently replay them or attest original donor archives. Explicitly retain external beta blockers and clarify API stability boundaries. No new release, version bump, signing, independent audit or beta authorization. CI pending.

## M6 closure and DA0 entry

Alpha 49103855497 and Distribution 49103855442 passed at 434c2891e257e88b67920d60865c25ebfda73a57; local roadmap M1–M6 complete, external beta gates remain open. DA0 introduces an explicit trusted SQL frontend interface at the connection/prepare boundary, with unchanged SQLite default and existing execution AST as transitional IR. Catalog/view parsing remains native. Regression covers exact AST parity, injected frontend, binding, transaction rollback, cache isolation, persisted views and native reopening. No claim of alternative vendor semantics, portable IR freeze or Haxe implementation. CI pending.

### DA1/DA2 — Transitional IR and native semantic boundary

DA0 passed at f54d189 (Alpha 49105334345, Distribution 49105334353, Application 49105334414, Shared SQL 49105334341, Camila performance 49105334319). Prepared statements use a lossless IR wrapper with operation/binding-header validation. Extract closed function metadata and route selected evaluator and connection planner operations through the same fixed native semantic profile. Test malformed headers, lossless AST, native coercion parity and index/scan agreement on legacy and O1. No selectable alternate semantics, full canonical AST, catalog changes or independent runtime qualification. CI pending. Haxe untouched.

### DA3 — Restricted alternate frontend

DA1/DA2 passed at 600716e (Alpha 49111348368, Distribution 49111348421, Application 49111348401, Shared SQL 49111348396). Introduce opt-in mysql-subset frontend with lexical admission checks, token-aware START TRANSACTION lowering, shared positional binding and native LIMIT comma syntax. Explicitly reject selected ambiguous or incompatible constructs, preserve quoted literal contents, verify commit/rollback and native reader on memory/local stores. This is a syntax proof of concept, not full MySQL semantics or a differential certification against MySQL. CI pending. Haxe untouched.

### DA4 — Frontend qualification

DA3 passed at 718a644 (Alpha 49112417560, Distribution 49112417506, Application 49112417563, Shared SQL 49112417523). Add mandatory frontend equivalence regression: identical shared AST, START TRANSACTION lowering, typed results and sequential cross-frontend persistence/mutation with views, indexed predicates, savepoints and rejected duplicate writes on packed/O1 memory and local stores. Document capability matrix and explicit exclusions. CI pending. No alternate semantics, full MySQL compatibility, stable IR or Haxe changes.
