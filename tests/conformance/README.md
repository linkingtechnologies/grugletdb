# Shared conformance

The JSON adapter protocol is implemented by tests/sql/runner.php: a JSON list of SQL statements on stdin, one JSON outcome per statement on stdout, fresh memory database per invocation.

Run sql_corpus.py with --report PATH for the existing SQL corpus. Repeat --adapter NAME=COMMAND to compare additional implementations.

Run sqllogictest.py with --report PATH for the upstream select1.test file (default); use --suite select2 through --suite select5 for the extended corpus. Both require SQLite 3.40.1, built by tools/ci-sqlite-reference.sh in CI.

Upstream: https://sqlite.org/sqllogictest/ ; mirror https://github.com/gregrahn/sqllogictest/tree/c93ac416f05635ff5cc490009add936d9753d01d .
Copyright notice: https://github.com/gregrahn/sqllogictest/blob/c93ac416f05635ff5cc490009add936d9753d01d/COPYRIGHT.md (D. Richard Hipp, 2008; offers GPL, BSD, MIT or CC0 terms). Downloaded test data is not bundled. Revision and Git blob identity are pinned; local copies can be supplied with --corpus.

Scope: all records of select1.test through select5.test, integer and text queries with nosort, rowsort (lexicographic comparison of rendered values by row) or valuesort (lexicographic comparison of flattened values), explicit values or MD5 result hashes, statement ok, hash-threshold and repeated query labels. Label equivalence is checked independently for SQLite and the adapter. Unsupported directives fail rather than being silently skipped. SQLite and the adapter are both checked against upstream expected answers. This is not a full SQLLogicTest implementation; additional types, directives and files require separate work. No exclusions or expected failures are configured. Neither a pass nor a failure qualifies storage durability.

GitHub Actions publishes JSON reports. A failed comparison fails the job. No claim is made until the run completes.

## Diagnostics

SQLLogicTest uses the optional persistent JSON-lines protocol (runner.php --stream): send one JSON SQL statement per line, receive one outcome per line, retaining the same memory database throughout the suite. The batch protocol used by sql_corpus.py and older tests is unchanged. Custom SQLLogicTest adapters must implement this streaming contract.

Default deadlines: 15 seconds per record, 300 seconds per suite; override with --query-timeout and --suite-timeout. A timeout terminates the adapter and stops that suite because its database state cannot safely be reused. Remaining records are NOT RUN, never counted as failures or passes. Reports include completed counts, offending SQL, top 20 completed statement latencies (round-trip), and periodic atomic checkpoints. SQLite oracle validation is independent and runs before the adapter. A timeout or incomplete run fails CI.

## Result rendering

The T directive is a rendering instruction, not a SQL storage-class assertion: upstream SQLite adapter uses sqlite3_column_text(). Integer values in T columns are therefore rendered as decimal text before sorting/hashing; UTF-8 bytes outside printable ASCII are replaced with @, and empty text is rendered as (empty). The supported subset is integer/text/NULL; real and blob rendering and general I coercion are outside this runner's current scope. Strict SQL type comparisons remain in sql_corpus.py. Source: https://github.com/gregrahn/sqllogictest/blob/c93ac416f05635ff5cc490009add936d9753d01d/src/slt_sqlite.c . Regression: python3 tests/conformance/test_sqllogictest.py.

## Isolated join regressions

Run python3 tests/conformance/join_regressions.py --report /tmp/join-regressions.json. Optional repeated --case selects select4-2056, select5-729, or select5-741. The exact upstream query and all preceding CREATE TABLE, INSERT and CREATE INDEX statements are extracted from the pinned corpus, retaining insertion order and indexes; only intervening read-only queries are omitted. Each case starts a fresh adapter and SQLite database. These cases isolate observed timeouts, including both select5 variants, without replaying the expensive query prefix. It is not a minimal synthetic fixture and does not reproduce any warm-cache effects. SQLite must match the upstream answer before the adapter is measured. Setup and target timing are separate. A timeout, mismatch or fixture/adapter error fails CI; all cases are attempted independently. Reports are checkpointed after each case. The default query deadline remains 15 seconds. No engine change or expected-failure exemption is included.

## Comma join optimization

The PHP engine distinguishes comma joins from explicit CROSS JOIN. For non-aggregate, unbounded comma-only SELECTs with simple deterministic AND predicates, the greedy planner prefers local primary-key filters and connected equality edges; it passes newly available predicates into existing indexed/hash joins, filters local candidates before materialization, and retains the complete WHERE. Explicit joins, outer joins, complex WHERE clauses, aggregate and limited queries keep the previous path. This path is subject to the wide-join limits described below. The differential fixture tests/sql/cases/implicit_joins.sql covers permutations, disconnected local filters, NULLs, duplicates and fallback paths. Full corpus and isolated timing remain CI gates.

## Wide comma joins

The optimized comma-only path now permits up to 64 sources, with a shared work cap of 10 million left inputs and candidate pairs in addition to existing per-stage and materialization limits. Explicit/mixed joins and nonoptimized queries retain the nine-source limit. The wide_join.sql differential fixture exercises 9, 10, 32 and 64 sources and reversed source order. The full pinned select5 corpus remains the acceptance gate; no expected failures are added.

## Boolean predicate pushdown

The optimized comma-join path recognizes deterministic AND/OR/NOT trees of supported simple predicates (including IS and IS NOT). An OR/NOT subtree is moved only as an entire expression when all referenced columns are available; the full WHERE remains the final check. No distribution or extraction of disjunctive branches is performed. Expressions outside the existing safe subset still retain the previous execution path. Explicit and outer joins are unchanged. Added pinned isolated case select4-2064 (join5), plus differential Boolean/NULL and outer-join regression cases. All existing budgets and wide-join restrictions remain.

## Qualification gate

The consolidated gate checks commit identity, SQLite version, exact pinned upstream record counts and blob IDs, zero failures/timeouts/not-run, a project corpus floor of 1630 records, and all four isolated join cases. Missing or malformed reports fail closed. Run python3 tests/conformance/qualify_sql.py --directory REPORT_DIR --commit COMMIT. It emits qualification.json. The runner and safety steps remain independent CI gates. Historical results: ../../docs/history/audits/SQL_BASELINE.md. This report is specific to the original PHP adapter, not a language interoperability claim.

## Application workload evidence

The existing tests/sql/application.py runner now supports --report PATH --commit SHA and records seed, domain script hashes, per-profile comparison counts, intentional reopened-connection counter skips, discrepancies and timings. Reports remain INCOMPLETE until all selected work finishes. CI runs all twelve domains with --quick (memory and reopened local store), seed 1; the Core qualification workflow continues its own application and ADOdb tests. The new application_edges domain is synthetic and source-informed, not an end-to-end plugin execution. See ../../docs/history/audits/APPLICATION_WORKLOADS.md.

## Multi-seed application qualification

The dedicated application-conformance workflow runs all domains with seeds 1, 17, 2026 across five mandatory profiles. The gate tests/conformance/qualify_application.py regenerates fixture hashes and checks exact accounting, reports and profile completeness. The --quick gate validates the existing seed-1 report in SQL CI. Encrypted profile availability is mandatory in full application CI (--require-encrypted). Reports are retained as artifacts. No claim of crash durability follows from these functional checks.

## Camila Framework CRUD API qualification

Camila Framework's api.include.php and api_adodb.inc.php at pinned revision 4be43f46febaf4c606c0ea452e0f0923329a481a are the authoritative application target. The existing ADOdb bridge supersedes the proposed new PDO adapter. The seeded camila_api domain adds UUID lookup, visibility/count/page, DISTINCT, exact reflection labels and batch state. This is SQL evidence, not actual REST execution. See ../../docs/history/audits/CAMILA_FRAMEWORK_CRUD_API.md.

## Adapter admission contract v1

Adapters may implement the existing batch and persistent JSON-lines protocols independently of language. Each request is a SQL string or a two-element [SQL string, positional parameters array]. Batch accepts one JSON array of requests and returns one array of outcomes in order; stream accepts one request per UTF-8 line and flushes exactly one JSON outcome per line. Each invocation starts a fresh memory database and retains session/transaction state within that invocation. Stdout is protocol-only; diagnostics go to stderr. Success carries columns (ordered strings) and rows (arrays with matching arity); affected and seconds are optional metadata. Cells in the admission subset are JSON null, signed integer, real, text or an object with a lowercase even-length hexadecimal blob member. SQL rejection is a nonempty error string; internal=true is a defect and never an acceptable SQL rejection. No silent skipping, coercion of integer/real, or session reuse across invocations. The existing runner also represents nonfinite reals with a special member; this admission subset does not certify those values.

Run python3 tests/conformance/adapter_contract.py --commit SHA --report REPORT --adapter NAME --batch 'COMMAND' --stream 'COMMAND'. Defaults exercise php-original. The fixed oracle checks parameter binding, typed output, labels, rollback, commit, uniqueness, ordinary SQL error recovery and fresh session isolation in both protocols. Run test_adapter_contract.py for negative validator regression. A PASS is adapter admission only; full shared SQL, application, binary and durability suites remain separate. No other runtime is claimed qualified by the PHP baseline. Haxe sources are not changed.
