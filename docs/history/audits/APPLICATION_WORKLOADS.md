# QA0.4 — Application workload coverage

Source inspection (2026-12-12), pinned revisions:

- Camila PHP Framework: [8b3f4d8](https://github.com/linkingtechnologies/camila-php-framework/tree/8b3f4d8cc52b0395ec28fd29db1522dddcb4acf2), camila/datagrid/db_table.class.php, db_form.class.php, camila/api/cf_handlers.inc.php.
- WorkTable plugin: [72db137](https://github.com/linkingtechnologies/camila-php-framework-app-plugin-worktable/tree/72db137abfb800787e05fd66b44ddbdcfbc4aef5), api/handlers.inc.php and dashboard-worktable-explorer.inc.php (these delegate work; not an exhaustive SQL inventory).
- Segreteria Campo plugin: [c1f6322](https://github.com/linkingtechnologies/camila-php-framework-app-plugin-segreteria-campo/tree/c1f63228ffa6223e4481e2c1a9003b053cdb09b8), api/handlers.inc.php (organization code and metadata queries, message deduplication), resource_mover.inc.php (movement insert, group counts, filtered lists).

| Area | Existing evidence | QA0.4 addition / limitation |
|---|---|---|
| Camila forms, datagrid, user lookup | filtering, workflows, metadata, camilareal.sql | Case-insensitive bound username lookup and writes |
| WorkTable | tests/adodb/worktable.php, metadata, bulk_writes | Synthetic UUID lookup, soft delete and modification counter |
| Segreteria Campo | workflows, recursive_dates, aggregation, joins, pivot, compound_reports | Derived-table organization-code expression (reduced formula), message deduplication and edit by chat/message |
| PHP-CRUD-API | metadata domain | Reflection SQL only; actual HTTP/API and driver integration not qualified |
| ADOdb | official 5.22.12 tests in Alpha CI | Reuse existing suite; not replaced |
| Persistence | application runner memory/local/reopened/durable/encrypted modes | Dedicated quick report for memory and reopened; other modes and concurrency remain separate |

All fixtures use synthetic data and original reduced SQL patterns, not production records or credentials. This is a targeted source review, not exhaustive application compatibility, security review, or actual application execution.

Run with SQLite 3.40.1 using the same pinned reference as QA0:
```sh
python3 tests/sql/application.py --quick --seed 1 --report /tmp/application.json --commit "$(git rev-parse HEAD)"
```

The report counts comparisons per mode (including final-state reads), not unique SQL statements. Connection counters are intentionally omitted for reopened comparisons as in the original runner. A future language-neutral adapter should reuse the generated domain scripts and outcome contract; current local/reopen runner remains PHP-specific. Further work: full-mode multi-seed evidence, actual PHP-CRUD-API integration feasibility, application concurrency reporting and cross-language replay.

## QA0.4a observed baseline

Commit `20feeff87c4f9f4ac18203d23f872a35e7b8e297`, [CI run 49013830475](https://github.com/linkingtechnologies/grugletdb/actions/runs/49013830475): 4091 application comparisons, zero differences, twelve domains, seed 1, memory and reopened. All three CI workflows passed. Counts include repeated comparisons across profiles and final-state reads.

## QA0.4b multi-seed and multi-profile gate

A separate workflow runs seeds 1, 17 and 2026 on PHP 8.4 with pinned SQLite 3.40.1, five mandatory profiles (memory, local, reopened, durable, encrypted with reopen), all twelve domains. On push, manual dispatch and nightly schedule. The full gate checks report identity, regenerated workload hashes, domain/profile completeness, exact comparison accounting, and zero differences. OpenSSL is mandatory for this workflow; missing encryption fails instead of skipping. Only connection-local counters remain intentionally excluded in reopened profiles. This is functional application evidence, not physical power-loss qualification. The existing quick workflow remains unchanged apart from validating its report. Full-mode results are pending CI.
