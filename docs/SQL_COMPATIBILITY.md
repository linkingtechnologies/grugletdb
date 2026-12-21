# SQL compatibility with SQLite

GrugletDB follows SQLite's **semantics**, not its file format. Results, NULL handling, type affinity, collations,
error cases and persistence are compared statement by statement with SQLite 3.40.1 by `tests/sql/differential.py`
(about 4,100 comparisons per run, each repeated on a memory store, a local store and a local store reopened between
statements). The harness also compares result column names, upper and lower case included: aliases and columns keep
the spelling they were written or declared with, and so do the names of tables, views, indexes and referenced columns
in `sqlite_master`, `sqlite_sequence`, the `PRAGMA` listings and the ADOdb metadata methods. Matching ignores case.
Constraint violations are reported with SQLite's message, naming tables and columns as declared; other error messages still name them in lower case. Objects created by earlier builds keep showing lower case
names until they are created again (a table, also until it is renamed). `tests/sql/fuzz.py` adds seeded random schemas and
read-only queries (arithmetic, comparisons, `CASE`, `IN`, `LIKE`, `CAST`, correlated subqueries, aggregates, compound
queries, CTEs, collations) and compares every result with SQLite; about 250,000 random statements ran without a difference
before this release.

`tests/sql/application.py` runs workloads shaped like a Camila Framework application on synthetic data, one module per domain in
`tests/sql/domains/`: recursive calendars, pivot queries, anti-joins, outer joins, reports, `UNION` counters, text and
type semantics, filtered pages, bulk writes and upserts, multi-statement workflows and metadata queries. It also
compares the affected rows of writes, constraint messages and the persisted tables with their rowids, on memory, local,
reopened, durable and encrypted stores. `tests/sql/application_concurrency.py` runs the workflows from several processes.
`benchmarks/application.py` measures them at growing sizes; see `benchmarks/application_results.txt`.

The schema, data and queries of real applications of the Camila Framework were replayed as well: four SQLite
snapshots of one application (42 to 44 tables, up to 10,000 rows; about 53,000 comparisons), every table and column
queried the way Camila Framework's data grids do, the statements found in the Camila Framework source, and the framework's own schema
installer (`create_table()` over `adoSchema`) through the ADOdb driver against ADOdb's `sqlite3` driver. They found the
differences listed under "Found by real applications" below, all fixed.

Besides this native dialect there are two optional frontends that rewrite onto the same engine and keep its semantics: the restricted MySQL one and the SQL-92 entry one (`Sql92Dialect`, see [SQL-92 entry syntax](API.md#sql-92-entry-syntax-subset); not a conformance claim). `FOR SYSTEM_TIME AS OF` ([time travel](API.md#time-travel-reading-a-past-snapshot)) is a native-dialect extension.

## What is supported

| Area | Support |
|---|---|
| Keys | `INTEGER PRIMARY KEY` (rowid alias, `AUTOINCREMENT`), `TEXT`/`REAL`/any single-column primary key, composite primary keys, `UNIQUE`, `WITHOUT ROWID` (accepted; the table keeps a hidden rowid, and its key columns become `NOT NULL`) |
| Expressions | `CASE`, `IS [NOT] DISTINCT FROM`, `LIKE`/`GLOB` with `ESCAPE`, `COLLATE`, `CAST`, `BETWEEN`, `IN` lists and subqueries, scalar subqueries, `EXISTS`, `ISNULL`/`NOTNULL` |
| Subqueries | Scalar, `IN`, `EXISTS`, **correlated** at any depth, in `SELECT`, `WHERE`, `HAVING`, `ORDER BY`, `UPDATE`, `DELETE`, `INSERT … VALUES`; derived tables in `FROM`; `VALUES` as a table |
| Compound queries | `UNION`, `UNION ALL`, `INTERSECT`, `EXCEPT` with SQLite's left-to-right precedence, ordering and tie rules |
| `WITH` | Non-recursive and `WITH RECURSIVE`, also before `INSERT`, `UPDATE`, `DELETE`; recursion is materialised in memory and stops at 100,000 rows |
| DML | `INSERT … SELECT`, `INSERT OR IGNORE/REPLACE/ABORT`, `REPLACE`, `UPDATE OR IGNORE/REPLACE/ABORT`, `ON CONFLICT … DO NOTHING/UPDATE`, `UPDATE`/`DELETE` with `IN (SELECT …)` and correlated conditions. `OR IGNORE` also skips rows that break `NOT NULL`/`CHECK`; `OR REPLACE` gives a `NOT NULL` column its default |
| Views | `CREATE VIEW [IF NOT EXISTS] v [(columns)] AS …`, `DROP VIEW [IF EXISTS]`; read anywhere a table is read (joins, subqueries, other views, compound queries, `CREATE TABLE … AS`), listed in `sqlite_master` (rootpage 0), `PRAGMA table_info`; `ALTER TABLE … RENAME TO` rewrites the views that read the table |
| Row values | `(a, b) = (…)`, `<>`, `<`, `<=`, `>`, `>=`, `IS [NOT]`, `BETWEEN`, `IN ((…), (…))` and `IN (SELECT x, y …)` / `IN (VALUES …)`, with SQLite's NULL logic |
| DDL | `CREATE TABLE … AS SELECT`, `ALTER TABLE … RENAME TO`, `RENAME COLUMN`, `ADD COLUMN`, `DROP COLUMN` (refused for key, unique, indexed, checked or referenced columns, as in SQLite) |
| Aggregates | `FILTER (WHERE …)` on any aggregate, `count(DISTINCT x)`, `group_concat([DISTINCT] x [, sep])`, `total`, bare columns in aggregate queries with SQLite's rule (the row of a single `min()`/`max()`, otherwise the first row) |
| Dates | `date`, `time`, `datetime`, `julianday`, `unixepoch`, `strftime` (`%d %f %H %j %J %m %M %s %S %w %W %Y %%`), `CURRENT_DATE/TIME/TIMESTAMP`, and the modifiers `±N unit`, `start of …`, `weekday N`, `unixepoch`, `julianday`, `auto`, `localtime`, `utc`, time shifts |
| Functions | the SQLite core set (`abs`, `coalesce`, `ifnull`, `nullif`, `length`, `lower`, `upper`, `ltrim`, `rtrim`, `trim`, `replace`, `round`, `substr`/`substring`, `hex`, `typeof`, `like`, `glob`, `likelihood`, `max`, `min`), `concat` (an extension: not in SQLite 3.40.1; as in 3.44 and later, `NULL` arguments count as empty text), `instr`, `printf`/`format`, `iif`, `quote`, `char`, `unicode`, `zeroblob`, `random`, `randomblob`, `last_insert_rowid`, `changes`, `total_changes`, `sqlite_version`, `likely`/`unlikely`, multi-argument `min`/`max`, and the math functions (`sign ceil floor trunc sqrt exp ln log log10 log2 pow mod pi sin cos tan asin acos atan atan2 sinh cosh tanh degrees radians`) |
| Collations | `BINARY`, `NOCASE`, `RTRIM` on columns, expressions, `ORDER BY`, `GROUP BY`, `DISTINCT`, compound queries, `UNIQUE` constraints and indexes (an index is used only when its collation matches the comparison) |
| Introspection | `sqlite_sequence` (readable, and set by `INSERT`/`UPDATE`/`DELETE` as a SQLite dump does; one row per `AUTOINCREMENT` table, listed in `sqlite_master` from the first such table on), `sqlite_master`/`sqlite_schema` (creation order, `sql` text kept in SQLite's form, rootpage numbering), `PRAGMA table_info/table_xinfo/index_list/index_info/index_xinfo/foreign_key_list/table_list/database_list/collation_list/user_version/schema_version`, and the `pragma_…()` table-valued forms |

## Intentional differences

- **Time travel is an extension.** `SELECT … FROM t FOR SYSTEM_TIME AS OF TIMESTAMP|SNAPSHOT|CHECKPOINT '…'` reads a past snapshot (SQL:2011-style spelling, not SQLite syntax; other dialects refuse it), and `grugletdb_history(n)` lists the snapshots. v1 limits: the whole statement must use one snapshot (no mixing with current tables), read-only, collected history is gone. See [API](API.md#time-travel-reading-a-past-snapshot).
- **Foreign keys are always enforced.** SQLite needs `PRAGMA foreign_keys=ON`; `PRAGMA foreign_keys` here reports 1 and cannot be turned off.
- **Window functions, `TRIGGER`, `ATTACH`, virtual tables and `TEMP` objects are not supported.** `INSERT`/`UPDATE OR FAIL` and `OR ROLLBACK` are refused (a failed statement always leaves no partial change). Referring to a select-list alias in `WHERE` is not supported either (it works in `HAVING` and `ORDER BY`), nor is `(a, b) = (SELECT …)` or `UPDATE … SET (a, b) = …`. `NATURAL` joins and `JOIN … USING` are not supported: write the condition with `ON`.
- **Views are read-only in native SQL (the sql92-entry dialect can write through simple single-table views) and materialised once per statement** (like a common table expression), so a view over a large table is read in full even when the outer query filters it. `ALTER TABLE … RENAME COLUMN` is refused while a view reads the table; `DROP COLUMN` does not check the views.
- **Digits of reals** (`round(x, n)`, `printf`, `quote(x)`, text of a real) are those of SQLite 3.40.1 on x86-64, which computes them in `long double`. SQLite built for another processor, and SQLite 3.43 or later, can print other digits past the sixteenth.
- **Literals far from 1.** SQLite 3.40.1 can read a literal with an exponent beyond ±100 as a neighbour of the nearest double (about one in 500); GrugletDB reads the nearest one.
- **`printf` limits.** Width and the precision of numbers are capped at 100,000 (`%g` without `#` takes any precision,
  as the zeros it adds are dropped again) and the result at 16 MiB. Past SQLite's own limit of 1,000,000,000 bytes the
  result is `NULL`, as there.
- **No random rowid fallback.** When the largest rowid is reached, `INSERT` fails with "Automatic ROWID exhausted"; SQLite then picks random free rowids.
- **`localtime` and `utc`** use PHP's default time zone (`date.timezone`), not the `TZ` of the operating system.
- **Sums and averages of floats** can differ in the last digits when SQLite reads rows in index order. `group_concat` without `ORDER BY` follows the storage order, which SQLite does not promise either.
- **`pragma_…()` functions** take constant arguments; a column of another table in the argument (`JOIN pragma_table_info(m.name)`) is not supported.
- **Order of rows without `ORDER BY`** is that of the storage keys, except for `UNION`/`INTERSECT`/`EXCEPT`, which return the sorted order of SQLite's temporary index.
- **Limits.** Query results are built in memory (see the README), recursive CTEs are capped at 100,000 rows.
- **Which conditions use an index.** Legacy secondary indexes support leading-column equality; primary-key access supports equality and ranges. Eligible IN and OR predicates can use indexed access within bounded lookup budgets. The default lsm-o1 profile supports ordered secondary-key access, including eligible ranges and sort elimination where the planner can prove ordering, and optional covering payloads. Unsupported predicates, incompatible collations or unproven ordering retain the normal scan/sort fallback. See [storage format](STORAGE_FORMAT.md) and [conformance](CONFORMANCE.md). Between several usable indexes, `lsm-o1` counts a bounded sample of each to choose (see [API](API.md)); no `ANALYZE` is needed. EXPLAIN QUERY PLAN reports the chosen path. O1 uses block packing and does not provide automatic format migration.
- **Joins.** An equality on an indexed column or on the primary key of the joined table reads one row at a time and has
  no size limit. Any other join reads the joined table once, keeping only the columns the statement reads, and hashes
  it on the equality terms of `ON`, which may be expressions (`a.x || ' ' || a.y = b.z`). Without an equality term
  (`a.d BETWEEN b.da AND b.a`) every pair is compared, up to 10 million pairs (`JOIN work limit`).
- **Wide joins (experimental).** Up to 64 sources for optimized, unbounded, non-aggregate comma-only joins with simple deterministic predicates (including intact Boolean AND/OR/NOT subtrees). Other joins retain the nine-source limit. Wide joins additionally share a 10 million step budget across join inputs and candidate pairs. This is not yet a full SQLite compatibility claim.
- **Join and grouping budgets.** The joined tables of one statement share an estimated 48 MiB and each may keep 100,000
  rows (`JOIN materialization limit`): about 19,000 rows of a whole Camila Framework worktable (`SELECT *`, 28 columns), and more
  when fewer columns are read. The groups of `GROUP BY` have a budget of 32 MiB (`GROUP BY memory budget`) and the
  result of a query with joins or groups another 32 MiB (`Advanced SELECT result budget`): a pivot with 30 columns
  reaches about 20,000 groups. With `ORDER BY` and a `LIMIT` of at most 10,000 rows only the rows of the page are kept,
  so the result budget does not apply to the rest. SQLite has none of these limits.
- **A join where SQLite 3.40.1 differs.** Joining two `COLLATE RTRIM` columns, 3.40.1 loses rows when it builds an
  automatic index (later releases do not). GrugletDB returns all the matching rows.
- **`sqlite_sequence` holds one row per table.** SQLite can hold several rows for one table after a hand-made `INSERT`; here the last one wins. `rootpage` numbers of `sqlite_master` do not reuse the pages of dropped tables.
- **Data created by earlier development builds** is refused rather than migrated; see `CHANGELOG.md`.

## Found by real applications

Replaying real Camila Framework databases and code (see the top of this page) found, and the code now handles: the declared type of a
column in `PRAGMA table_info` is upper-cased when it is one of the standard one-word types (`integer` is reported as
`INTEGER`, as SQLite does); `sqlite_sequence` (listed, readable and settable, which `.dump` output needs); and, in the
ADOdb driver, the dictionary that `adoSchema` and Camila Framework's `create_table()` use (the driver now reports the data provider
`sqlite`, as ADOdb's own `sqlite3` driver, so the `INTEGER`, `DATETIME` and `TEXT` types and `AUTOINCREMENT` of the real
SQLite DDL are produced instead of the generic `DECIMAL(10)` and `DATE`), `SQLDate()`, the key convention of
`MetaColumns()` and the order of `ServerInfo()`.

## Provenance of the implementation

The date functions (`src/Sql/SqlDate.php`) and `printf`, `quote` and `round` (`src/Sql/SqlPrintf.php`) are PHP translations of SQLite 3.40.1's `date.c`, `printf.c` and parts of `func.c`, preserved under `reference/sqlite/src/`. The rest is original GrugletDB PHP code written from SQLite's documented behaviour and checked against SQLite 3.40.1 as a black-box oracle: no C code from `alter.c` or `pragma.c` was copied or translated. The grammar and AST follow the existing rqlite/sql-derived parser. See [code provenance](../CODE_PROVENANCE.md).

## Notes on HC-tree

SQLite's experimental [HC-tree](https://sqlite.org/hctree) backend validates optimistic transactions by the keys and key ranges they read, not by pages. GrugletDB already works that way: a transaction records the point reads and ranges it used and a commit that overlaps a concurrent write fails with `Conflict` (see `docs/TRANSACTION_PROTOCOL.md`). Only the public description of HC-tree was read; no code or format was taken from it, and the key and index layout is unchanged by this milestone (rows `sql:r:`, index entries `sql:x:`, unique guards `sql:u:`). Key-range validation is also what lets a rename or a write to other keys merge cleanly, while `DROP COLUMN`, which rewrites every row, conflicts with a concurrent insert (`tests/sql/isolation.php`).
