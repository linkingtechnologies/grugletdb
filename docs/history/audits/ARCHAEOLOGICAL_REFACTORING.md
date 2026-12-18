# Archaeological refactoring: audit and proposal

Status: items 1 to 3 are implemented (see `CHANGELOG.md`); items 4 and 5 are proposals. Audited against the working tree
of 2026-12-12, before that work.

## Sources and method

| Source | Available | Use in this audit |
|---|---|---|
| SQLite 3.40.1 (`sqlite-src-3400100.zip`) | yes | `date.c`, `printf.c`, `func.c`, `expr.c`, `select.c`, `where*.c`, `vdbe*.c` read in part |
| Posql (`Posql-master.zip`) | yes | `method.php` and `expr.php` inspected |
| SQLite 2.8.17 (`sqlite-2.8.17.tar.gz`, from `https://www.sqlite.org/`) | yes | `util.c`, `vdbe.c`, `where.c`, `select.c` read in part |

SHA-256 of the 2.8.17 archive: `3f35ebfb67867fb5b583a03e480f900206af637efe7179b32294a6a0cf806f37`.

Behaviour was probed against SQLite 3.40.1 on the areas named below; plans and timings were taken on 10,000 rows with a
local store and are indicative only.

**Licences.** SQLite (2.8.x and 3.x) is public domain. Posql is used under its MIT option. Both are compatible with
LGPL-3.0-only; each adaptation needs its entry in `CODE_PROVENANCE.md`, the original file under `reference/` and the
record in `reference/provenance.json`.

## Summary

| Priority | Work | Donor | Effort | Risk | Storage format |
|---|---|---|---|---|---|
| 1, **done** | Complete the date functions, correct their provenance | 3.40.1 `date.c` | small | low | unchanged |
| 2, **done** | `printf` conversions and `quote()` of REAL | 3.40.1 `printf.c`, `func.c` | small to medium | low | unchanged |
| 3, **done** | Use indexes for `IN`, `OR`, rowid `min`/`max` | 3.40.1 `whereexpr.c`, `select.c` | medium | medium | unchanged |
| 4 | Push conditions into subqueries, then flatten them | 3.40.1 `select.c` (2.8.17 as a smaller model) | medium, then large | medium to high | unchanged |
| 5 | Ordered index keys: ranges, prefixes, `ORDER BY` | 2.8.17 design (`MakeKey`, `IncrKey`), exact encoding written anew | large | high | **new index version** |
| later | Join reordering | 3.40.1 `where.c` | large | high | unchanged |
| not recommended | Virtual machine; rewriting the evaluator core | `vdbe.c`, `expr.c` | very large | very high | none |

## 1. `SqlDate.php` and `date.c`

**Done** (items 1 and 2): see `CHANGELOG.md`. The audit below records the state before the work. It missed the most
serious gap: the unit limits were 14 years and 176 months instead of 14713 and 176546.

**Existing.** The class already follows `date.c` function by function (`isDate`, `parseDateOrTime`, `computeJD`,
`computeYMD`, `parseModifier`, `strftimeFunc`), with the same constants and control flow. Its header says it is original
code and that `date.c` was not used: that record is wrong or at least misleading and should be corrected, whatever its
history. 400 random date expressions and the `strftime` probes gave no difference.

**Gaps found.**

| Expression | SQLite 3.40.1 | GrugletDB |
|---|---|---|
| `datetime(2460000.5,'auto')`, `datetime(0,'julianday')` | a date | `NULL` (modifiers missing) |
| `datetime(0,'+1 day','unixepoch')` | `NULL` (only allowed first) | a date |
| `datetime('2024-01-01 12:00Z','utc')` | unchanged | converted a second time |
| `datetime('2024-03-31 02:30','utc')`, `Europe/Rome` | `00:30` | `01:30` |
| `datetime('1950-06-01 12:00','localtime')` | `14:00` | `13:00` |

**To translate.** `parseModifier` cases `auto`, `julianday` and the `idx` rule; the `tzSet` flag of `parseTimezone`;
the iterative `utc` conversion; `toLocaltime` with its mapping of years outside 1970-2037.

**Note.** `localtime` uses PHP's default time zone, not the operating system's: this should be documented.

**Benefit** semantics only. **Dependencies** none. **Risk** low; time zone tests need a fixed zone.

## 2. `SqlPrintf.php`, `quote()` and `printf.c`

**Existing.** A separate implementation. Integer conversions showed no difference; 73 of 345 float and text probes did.

**Gaps.** The `!` flag ends the output instead of being read; width and precision count characters where 3.40.1 counts
bytes; `%.3c` does not repeat and `%c` of `NULL` or `''` does not give a NUL; `%.20f` and `%.20g` print digits that
SQLite, which stops at 16 significant ones, does not; `quote(0.1+0.2)` gives `0.3` where `quoteFunc` falls back to
`3.00000000000000044408e-01` to keep the value exact.

**To translate.** The flag, width, precision and conversion logic of `sqlite3_str_vappendf` with `et_GetDigit`;
`quoteFunc`.

**Limit.** 3.40.1 produces digits with C `long double`, which PHP does not have. The last digits of extreme values can
only be approximated; this must be stated, not promised away.

**Related.** `round()` relies on PHP's `round()`, whose algorithm changed in PHP 8.4. No difference was found on 8.3;
8.4 and 8.5 were not tried here. SQLite's `roundFunc` goes through `printf`, so item 2 can remove that dependency.

## 3. `Evaluator.php`, `func.c`, `expr.c`, `method.php`

**Keep.** Affinity and collation probes (24 of 24, including `likely()`, `CAST`, subqueries and `IN`) and the random
differential agree with SQLite. A recent defect (collation lost through unary `+`) is the class of bug that a line by
line review against `sqlite3ExprCollSeq` and `sqlite3CompareAffinity` would catch: do that as a review, not a rewrite.

**Missing functions.** `acosh`, `asinh`, `atanh`, `sqlite_source_id` (trivial); `soundex` (a compile option of SQLite);
and the whole JSON family (`json.c`, built into 3.40.1), which is a feature of its own and was not audited.

**Posql.** Nothing further to recover: the remaining methods of `method.php` follow PHP and MySQL behaviour, and
`expr.php` evaluates generated PHP with `eval()`, which GrugletDB excludes by design.

## 4. `AdvancedSelect.php`, `Queries.php` and `select.c`

**Existing.** Joins run in the written order; derived tables, views and CTEs are materialised, with limits of 100,000
rows and 32 MiB (`Materialization limit`). A condition outside a derived table does not reach it:
`SELECT * FROM (SELECT id, k FROM t) WHERE id = 5` scans the whole table. A view over a large table can therefore be
refused even when the answer is one row.

**Upstream functions, smallest first.**

1. `havingToWhere`, `propagateConstants`: small rewrites of the syntax tree.
2. `pushDownWhereTerms` (about 95 lines): the best benefit for its size.
3. `flattenSubquery` (about 440 lines, with a long list of restrictions that must all be kept). The 2.8.17 ancestor has
   190 lines: useful to understand it, not to copy, because 2.8 compares values differently and has fewer of the
   constructs that the restrictions guard. 2.8.17 has no push-down.

**Keep.** Compound queries, recursive CTEs, correlated subqueries, the hash join and the grouping code work and are
tested; `multiSelect` and `generateWithRecursiveQuery` emit VDBE code and have nothing to hand over without it.

**Dependencies** none on storage; less is read, so read sets shrink. **Risk** medium for push-down, high for flattening:
each restriction missed is a wrong answer. Both need a random differential on nested queries first.

## 5. `Connection.php`, query planning and index selection

**Existing.** `whereShortCut` and the `ANALYZE` statistics are already adapted. An index serves equality on a leading
prefix; only the rowid serves ranges. Observed on 10,000 rows:

| Query | Plan | Time |
|---|---|---|
| `k = 7` | index | 4 ms |
| `k IN (1,2,3)`, `k = 1 OR k = 2` | scan | 260 to 340 ms |
| `k > 995`, `name >= 'a' AND name < 'b'`, `name LIKE 'x%'` | scan | 215 to 350 ms |
| `id IN (SELECT …)` | scan | 180 ms |
| `max(id)` | scan | 150 ms |
| `u JOIN t` / `t JOIN u`, same answer | written order | 18 / 167 ms |

A scan also records the whole table as read, so any concurrent insert conflicts with the transaction. Better index use
improves concurrency as much as speed.

**5a is done** (item 3 of the summary): `IN` and `OR` collect the rowids of several lookups and read them in rowid
order, so row order does not change; `min`/`max` of the rowid stops at the first matching row. The table above and the
next paragraph are the state before that work.

**5a, without changing the format.** `exprAnalyzeOrTerm` (equalities joined by `OR` become `IN`, about 260 lines), one
probe per value of an `IN` list or subquery, the rowid case of `minMaxQuery` (`lastInRange` already exists;
`simpleMinMaxQuery` of 2.8.17 is a compact model of the whole optimisation). 2.8.17 does not treat `OR`. Care is needed to return each
row once and with the same affinity and collation rules as a scan. Without `ORDER BY` the row order can change.

**5b, with a new format.** Index keys are serialised rows in hexadecimal: equal values give equal keys, but their byte
order is not the order of the values, so no range can be read. SQLite 2.8.17 is in the same situation as GrugletDB's
key-value store, a tree that compares bytes, and solved it:

| 2.8.17 | What it does | For GrugletDB |
|---|---|---|
| `OP_MakeKey`, `OP_MakeIdxKey` (`vdbe.c`) | fields tagged `a` NULL, `b` number, `c` text, each ended by `0x00`, rowid appended | take the design; add blobs, escape `0x00`, keep collation folding |
| `sqliteRealToSortable` (`util.c`) | a double as base-64 text that sorts like the number | **do not translate** |
| `OP_IncrKey`, `OP_IdxGT`, `OP_IdxGE`, `OP_IdxLT`, range code of `where.c` | successor key for exclusive bounds, stop tests | translate the bound logic |
| `findSortingIndex` (`where.c`) | decides when an index already gives the `ORDER BY` | translate |

A transcription of `sqliteRealToSortable` to Python kept the order on 200,000 random doubles and on the integers around
zero, but distinct values can share a key: 1,499 of 1,999 neighbouring doubles near 1000 and all of 2,000 integers near
2^62. That is enough to narrow a range whose rows are then re-checked, not for uniqueness or equality. The number part
must be new code that is exact across `INTEGER` and `REAL`. 2.8 also decides between number and text by looking at the
value and the declared type, not by storage class. SQLite 3.x compares decoded records in its own B-tree and offers
nothing here.

With ordered keys, `isLikeOrGlob` and the range analysis of `whereexpr.c` apply (`LIKE` prefixes only on `NOCASE`
columns, as in SQLite; `GLOB` on binary ones), and `ORDER BY` and `min`/`max` can use an index.

**Compatibility.** New indexes would carry a version; existing ones stay readable and equality-only until rebuilt. An
older GrugletDB reading a new index would miss rows silently, so the change needs a format marker that makes older
builds refuse the database.

**Later.** `wherePathSolver` (about 730 lines) chooses the join order from a cost model tied to B-tree pages; porting
it is large and changes the row order of unordered queries. 2.8.17 joins in the written order, as GrugletDB does.

## 6. Virtual machine (`vdbe.c`, `vdbeaux.c`)

**Recommendation: do not.** `vdbe.c` is about 8,900 lines and 185 opcodes working on B-tree cursors and records. It is
useful only together with the code generator that emits its programs (`select.c`, `where*.c`, `expr.c`, `insert.c` and
more): porting it means porting SQLite's compiler, replacing almost all of the SQL layer and its tested behaviour. A
loop of opcode dispatch written in PHP is not evidently faster than walking the tree; a measurement would have to show
it first. The 2.8.17 machine is smaller (137 opcodes, stack based) but has other type semantics than 3.40.1.

## Other 2.8.17 modules

`date.c`, `printf.c`, `func.c` and `expr.c` of 2.8.17 are older forms of the 3.40.1 files with other behaviour: they
are not donors for a 3.40.1 target. `LIKE` and `GLOB` prefixes are not optimised by its `where.c`.

## Proposed order and conditions

1. Items 1 to 3: done. Checked with random differentials against SQLite (`printf_differential.py`, `timezones.py`,
   `lookups.py`) and with the statements of `date.test`, `printf.test`, `printf2.test`, `where9.test`, `in.test` and
   `minmax.test` (`upstream.py`, which lists what it skips and why).
2. Item 5a, then `pushDownWhereTerms`.
3. Write an ADR for ordered keys (encoding, versioning, rebuild of old indexes) before any code.
4. Flattening and join order only if a real workload needs them.

For every step: the existing differential, application, fuzz and concurrency suites unchanged; new cases taken from
the upstream Tcl tests of the translated function (`date.test`, `printf.test`, `where*.test`, `select*.test`); no change
to stored data except item 5b.
