# Changelog

## Unreleased — first public alpha (0.1.0-alpha.35)

First entry of the changelog: the earlier development history was dropped when the repository was prepared for publication. This is the state being published.

- Joins made only of `INNER JOIN ... ON` now use the same greedy join order as comma joins (a selective WHERE filter or a primary-key equality can start the join); a two-table filtered join in the benchmark is about 7 times faster. Results are unchanged, only the order of unsorted rows can differ. A join probe on the joined table's primary key is now a point read, and a planned join starts from the foreign-key side.
- The `sql92-entry` dialect also accepts `RIGHT|FULL [OUTER] JOIN ... ON` and `UNION|INTERSECT|EXCEPT [ALL] CORRESPONDING [BY (...)]` (PHP and Python, same results as SQLite 3.50 for the joins). The dialect now caches compiled statements, which removes most of its per-statement cost.
- Added `CREATE TABLE ... STRICT` (SQLite 3.37 semantics, PHP and Python): column types limited to INT/INTEGER/REAL/TEXT/BLOB/ANY, values coerced by affinity and rejected when they do not fit, on INSERT and UPDATE. An optional `strict` schema member only; the row format is unchanged.
- Added the `sql92-entry` dialect (`Sql92Dialect`, PHP and Python): SQL-92 entry-level spellings rewritten onto the native engine, native semantics, not a conformance claim. It also accepts `> ALL/ANY/SOME (subquery)` with exact three-valued logic, `JOIN ... USING` and `NATURAL JOIN` (resolved by the engine at run time), and `DROP TABLE|VIEW ... RESTRICT|CASCADE` for dependent views. See `docs/API.md`.

- **Engine (PHP, reference):** embedded relational database on an LSM engine (`lsm-o1`, packed binary storage with Bloom filters and tiered compaction), optimistic transactions, group commit, checkpoints, garbage collection, backup and restore, integrity check, optional AES-256-GCM encryption with key envelopes.
- **SQL:** native SQL following SQLite 3.40.1 semantics (not its file format) for the SQL used by the Camila PHP framework; see `docs/SQL_COMPATIBILITY.md`. A restricted MySQL-inspired frontend and an ADOdb driver (`drivers/adodb`) sit on the same engine.
- **Python port (`python/`):** a second implementation that reads and writes the same stores byte for byte: reader and writer, SQL, encryption, compaction (on by default), GC, integrity check, portable backup and recovery witness. PHP and Python commit to one store concurrently; cross tests are in `spec/conformance/`. Not part of the Composer package.
- **Remote backends (experimental):** S3 (protocol v9), AWS KMS/STS and NFS support in `src/Remote/`, loaded on first use; PHP and Python clients share a prefix, including group commit, online GC and recovery witness. Qualified only against loopback simulators, moto and RustFS; no AWS, MinIO or EFS run. See `docs/remote/README.md`.
- **Tests and CI:** PHP regression, SQL corpus, SQLLogicTest, differential tests against SQLite 3.40.1, application workloads, ADOdb tests, cross-language tests, distribution and preflight checks. The workflows in `.github/workflows/` (including `python.yml`) have not yet run on GitHub.
- **Platforms:** Linux and Windows. On Windows local storage is for development only (reduced durability, no group commit batching, no key envelopes or GCM budget ledger).
- **Status:** experimental alpha. No production guarantee, independent security review, physical power-loss qualification or real cloud qualification; see `docs/SUPPORT_MATRIX.md` and `docs/RELEASE_READINESS.md`.
