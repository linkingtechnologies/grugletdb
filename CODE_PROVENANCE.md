# GrugletDB code provenance

The entries below were written milestone by milestone. Test paths were updated to the current layout; comparison and provenance scripts of the early milestones no longer exist. The preserved originals are now grouped by project under `reference/`, recorded in `reference/provenance.json` and checked by `tools/verify-reference.py`; counts of checks quoted below are those of that time.

> **License change.** The original GrugletDB code is now LGPL-3.0-only. Statements below that call new code or the combined work GPL-3.0-only (or GPLv3) record the terms in force when they were written. Donor code keeps the license named in its entry; Apache-2.0 and MIT portions stay under those licenses inside the LGPL files that contain them.

> The distributed modules (S3 store, signer, cache, queue, control, remote maintenance, AWS and related) have since moved from `src/` to `src/Remote/`, and their commands from `bin/` to `tools/remote/`. Entries below keep the paths in force when they were written. No donor code or license changed in the move.

SQLite index lookups (0.1.0-alpha.35). `reference/sqlite/src/select.c` and `whereexpr.c`, and the tests `date.test`, `printf.test`, `printf2.test`, `where9.test`, `in.test` and `minmax.test`, were added from the same pinned archive (public domain; recorded in `reference/provenance.json`). The lookups of `IN` lists, of `OR` terms and of a lone `min()`/`max()` of the rowid in `src/Sql/Connection.php` follow what SQLite does (`exprAnalyzeOrTerm` of `whereexpr.c`, the MULTI-INDEX OR of `where.c`, the min/max optimization of `select.c`) with new LGPL-3.0-only code: it collects candidate rowids and leaves the `WHERE` to be checked on every row, and no donor code was translated. `tests/sql/upstream.py` reads the SQL of the preserved test files and compares the answers of both engines; the files are not executed.

SQLite date and printf translation (0.1.0-alpha.35). `reference/sqlite/src/date.c` and `printf.c` were added from the pinned archive `sqlite-src-3400100.zip` (public domain; recorded in `reference/provenance.json`). `src/Sql/SqlDate.php` is a translation of `date.c` (parsing, `computeJD`/`computeYMD`/`computeHMS`, `parseModifier`, `toLocaltime`, `strftimeFunc`); `src/Sql/SqlPrintf.php` translates `sqlite3_str_vappendf` as an SQL function uses it (`printf.c`), `sqlite3QuoteValue` and `roundFunc` (`func.c`); `src/Sql/Extended.php` is original LGPL-3.0-only code that stands for C `long double`. This corrects the M12.8 entry below: `SqlDate.php` as first written already followed `date.c` function by function with the same constants, so it should not have been recorded as code that owes nothing to it.

M12.8 (SQL semantics for the Camila framework): original LGPL-3.0-only code. No donor file was added to `reference/` and no donor source was copied or translated for this milestone. `src/Sql/SqlDate.php` (date/time functions), `src/Sql/SqlPrintf.php` (`printf`), `src/Sql/Catalog.php` (`PRAGMA`, `sqlite_master`, `ALTER TABLE`, `CREATE TABLE AS`), `src/Sql/Queries.php` (derived tables, CTEs, recursion, compound queries, correlated subqueries), the collation support in `Values.php`/`Evaluator.php`, the shared aggregate code in `AdvancedSelect.php` and the parser extensions are written from SQLite's published documentation and from observation of SQLite 3.40.1 (Python's `sqlite3`) as a black-box oracle; SQLite's `date.c`, `printf.c`, `alter.c` and `pragma.c` are not preserved here and nothing from them was copied. Posql's `src/method.php` functions were not used for the new functions because their semantics differ from SQLite's (the preserved `coalesce`, `ifnull`, `concat` and `replace` remain as before); the rqlite/sql-derived parser keeps its donor passages and gains new productions written for this milestone. The ADOdb driver additions (`GenID`, dates, `SET NAMES`, metadata, `drivers/adodb/TypeMap.php`, `SchemaXml.php`, `datadict-grugletdb.inc.php`) are original; the data dictionary follows the public method contract of ADOdb's `ADODB_DataDict` (BSD-3-Clause / LGPL-2.1-or-later) and copies no ADOdb source; the xmlschema 0.3 element names are those of ADOdb's documented format. SQLite 3.40.1 and ADOdb 5.22.12 are used only as external test oracles/dependencies and are not distributed. Tests: `tests/m128/`.

M12.5: original GPL-3.0-only standalone recovery witness, CLI, rollback/control tests and security/DR documentation. No donor files or licenses changed.

M12.4f: original GPL-3.0-only adaptive collection, bounded local leader preference, batch metrics and loopback tests. No donor files or licenses changed.

M12.4e: original GPL-3.0-only request amplification optimization, bounded validation-local deduplication, metrics and profiling/guard tests. No donor files or licenses changed.

M12.4d: original GPL-3.0-only adaptive polling, metrics and matched loopback controls. No donor files or licenses changed.

M12.4c: original GPL-3.0-only combined pin cleanup, admission backpressure, diagnostics and loopback tests. No donor files or licenses changed.

M12.4b: original GPL-3.0-only receipt-cleanup retry, local diagnostics, bounded pin-release backoff and qualification tests. No donor files or licenses changed.

M10: public API aliases, examples, packaging and independent wire vectors are original GPL-3.0-only additions. All previous `src/` files and preserved donor files are byte-identical to M7.2. Historical names and paths in this log are intentionally retained. See [archaeology](docs/history/ARCHAEOLOGY.md) and [donor catalogue](docs/history/DONORS.md).

# GrugletDB code provenance — M5

M0–M4 were original experimental implementations informed by historical sources. M5 is the first runtime milestone with actual incorporation of donor code. Original source snapshots are in `reference/posql/`, `reference/rqlite-sql/` and `reference/sqlite/` (not loaded at runtime). SHA-256, source revisions and source paths are pinned in `reference/provenance.json`. License texts are in `licenses/` and beside the preserved references. New work is GPL-3.0-only; MIT donor notices are retained. The selected SQLite core files explicitly disclaim copyright. No GPLv2-only Gladius source is incorporated.

| Donor and pinned revision | Original file / region | Destination | Treatment |
|---|---|---|---|
| Posql `4c0961a96ec05a56d5d60d1a7e3d72571ed41abf` | `src/method.php` coalesce (163–177), ifnull (198–202), concat (674–690) | `src/Sql/PosqlFunctions.php` | Original methods copied byte-for-byte, isolated from legacy runtime; MIT alternative elected |
| Posql same | `src/method.php` replace (392–397) | `src/Sql/PosqlFunctions.php::replace` | Adaptation to preserve SQLite NULL and empty-search behavior |
| rqlite/sql `5c0832fea6e181e88826f212bff8107fa0a6947e` | `scanner.go` Scan, scanUnquotedIdent, scanQuotedIdent, scanBracketIdent, scanString, scanSingleLineComment, scanMultiLineComment, scanBind, scanBlob, scanNumber, identifier/hex helpers (25–417, 454–474) | `src/Sql/Lexer.php` | Selective Go-to-PHP port, byte strings, ASCII space rules, compact tokens, skipped comments, no JSON operators |
| rqlite/sql same | `token.go` Precedence (600–628), `parser.go` parseBinaryExpr (2897–2968) | `src/Sql/Parser.php` PREC/expr | Port of precedence table and precedence climbing including IN/BETWEEN; not the full Go parser or AST |
| rqlite/sql same | `scanner_test.go` AssertScan fixtures (line numbers in JSON) | `tests/sql/lexer-fixtures.json`, `tests/sql/lexer.php` | 85 fixture literals reused; 8 excluded (comment token output and JSON operators) |
| SQLite 3.40.1 `df5c253c0b3dd24916e4ec7cf77d3db5294cc9fd45ae7b9c5e82ad8197f38a24` | `src/build.c` sqlite3AffinityType (1654–1719) | `src/Sql/Values.php::affinity` | Adaptation of affinity rules without C column-size estimation |
| SQLite 3.40.1 same | `src/func.c` substrFunc (311–400) | `src/Sql/Evaluator.php::substring`, `int32` | Port of position and length algorithm, including signed-32-bit argument behavior of the pinned version; PHP UTF-8/byte representation |

## New code vs recovered code

`docs/history/m5-reuse-metrics.json` records physical source lines (including comments and blanks). Three original Posql method definitions totaling **37 physical lines** match their original source exactly. The fourth method is adapted. rqlite/sql and SQLite ports are explicitly marked in code but are not counted as verbatim lines: source and destination languages differ, and some logic is new. No percentage of translated source is asserted. Preserved original reference files and fixture counts do not count as runtime implementation lines. The previous 60% indicative reuse goal was not met as a verified measurement.

New GrugletDB code: statement grammar and array AST integration, relational execution/catalog, binary row codec, type/value semantics other than the marked ports, prepared API, statement undo journal, and integration with M4. No Posql parser `eval()`, legacy database format, or legacy runtime is loaded. The full Go parser and AST are retained for research only; this is a narrow SQL vertical slice, not a complete port.

## M5.1 first increment

No additional donor code was copied or translated. Existing M5 donor implementations, fixture files and license notices are preserved. The new range/reverse scan, read-range OCC validation, secondary equality index encoding, uniqueness guards, index DDL and maintenance are original GPL-3.0-only GrugletDB code. The key-range validation approach is informed by the previously audited HC-tree design; binary run lookup builds on the original M3 implementation inspired by SlateDB. The historical-source count is unchanged; do not describe these new routines as direct upstream ports.

## M5.1b second increment

Selective PHP adaptation of rqlite/sql `parser.go` at the same pinned revision 5c0832fea6e181e88826f212bff8107fa0a6947e: `parseRollbackStatement`, `parseSavepointStatement`, `parseReleaseStatement` (249–299); SELECT GROUP BY/HAVING clause sequence (2240–2269); `parseSource` and `parseJoinOperator` / `parseJoinConstraint` (2411–2440, 2462–2516). Destination: `src/Sql/Parser.php`, compact AST, named table sources only, INNER/LEFT/CROSS with ON. The original source and MIT license are already retained under `reference/rqlite-sql/` and `licenses/`. This is a restricted adaptation of parser control flow, not a full grammar or verbatim source recovery. The count of 37 verbatim Posql lines is unchanged.

New GPL-3.0-only implementation: scoped name resolution, indexed nested-loop join, bounded fallback nested loop, grouping/aggregate evaluation (`src/Sql/AdvancedSelect.php`), write-set savepoints (`src/Database.php`), connection integration and new tests. The aggregate computation adapts existing GrugletDB M5 logic. No new historical PHP methods incorporated. No claimed percentage of translated source.

## M5.2 — Encryption at rest

`src/Encryption.php` and the changes to local persistence, group commit, backup and CLI are original GrugletDB code (GPL-3.0-only). Uses OpenSSL's AES-256-GCM and PHP's HKDF/HMAC/random APIs, not a port or implementation of cryptographic primitives. No additional historical source copied or translated in this milestone. Existing recovered code and notices remain unchanged.

## M6 — backup and checkpoint recovery

| Donor and pinned revision | Original source | GrugletDB destination | Treatment |
|---|---|---|---|
| SlateDB `b44a85cc22bf225d88758d58f38b81c1eead94b6`, Apache-2.0 | `slatedb/src/manifest/store.rs` lines 604–628, `read_referenced_manifests` | `src/Checkpoints.php::readReferencedManifests` | Direct selective Rust-to-PHP adaptation: seed map with current manifest, collect referenced checkpoint manifest IDs, resolve each distinct ID once. Content IDs and injected reader replace numeric versions and async store. |
| SlateDB same revision | `slatedb/src/manifest/store.rs` lines 337–365, `new_checkpoint` | `src/Checkpoints.php::newCheckpoint` | Selective adaptation of source checkpoint vs current manifest resolution. The sidecar refers to the current already-committed manifest rather than a new manifest version. Names and manual deletion replace UUIDs and expiry. |
| SlateDB same revision | `slatedb/src/garbage_collector/manifest_gc.rs` `collect` | `src/Database.php::collect` | Design reference only: preserve active checkpoint manifests. GrugletDB additionally protects every manifest between HEAD and the oldest pin, for contiguous incremental history. |
| BoltDB `fd01fc79c553a8e99d512a07e8e0c63d4a3ccfc5`, MIT | `tx.go` `WriteTo` and `CopyFile` | `src/Backup.php` and existing `Database::backup` | Design reference only: hold a reader snapshot through copy; no translation of mmap, physical pages, meta-page rewriting or Go I/O. |

The exact upstream files, root licenses and archive/file SHA-256 values are retained in `reference/slatedb/` and `reference/bolt/` and `reference/provenance.json`. SlateDB's root Apache-2.0 license includes copyright 2024 Chris Riccomini. The Bolt MIT notice is preserved in the reference and license directory. The two adapted functions in `CheckpointRoots` are marked in code. The count of 37 verbatim historical Posql lines is unchanged; no percentage of translated lines is asserted. `BackupRepository`, timestamped manifest integration, durable encrypted checkpoint sidecar, archive retention/GC, CLI, regression harness, failure tests and benchmarks are original GPL-3.0-only integration code. No upstream Rust or Go runtime dependency.

## M7 — S3 storage backend

- **Direct recovery**: simple-s3, revision `1dcb740603510a01cce057346c14087531b688be`, MIT, copyright 2022 Matthieu Napoli. `src/Remote/SimpleS3.php::signRequest` (lines 286–339) and `sortHeadersByName` (366–370) are extracted into `src/Remote/S3Signer.php`. The namespace, constructor, visibility, deterministic timestamp and credential protection are adapted; the canonical request, HMAC key derivation and signed header logic are preserved. The sort method is unchanged. Original PHP source and MIT license are retained in `reference/simple-s3/`; hashes are in `reference/provenance.json`. No upstream cURL, DOM or XML dependency was incorporated.
- **SlateDB**: reviewed `slatedb-txn-obj/src/object_store.rs::ObjectStoreBoundaryObject::advance` (approximately lines 309–358) at the already pinned revision. Conditional create/update with version tokens and fresh-state validation on conflicts are design references, not a direct port. The M6 checkpoint ports are unchanged.
- **Flysystem**: reviewed `src/FilesystemAdapter.php`; design reference for pluggable adapters only. Its generic write contract is insufficient for atomic HEAD publication. No dependency or source copied.
- **New work**: `S3Transport`, HTTP streams transport, `S3Store`, append-only capability, remote-to-local archive integration, unknown-commit transaction ID, tests and docs are original GPL-3.0-only GrugletDB code. The mock independently verifies signatures with Python botocore (test dependency, not bundled and not required at runtime). No new direct historical code from Posql; all earlier ports preserved. No percentage of code recovery is claimed.

## M8 — ADOdb integration

- **Posql** `4c0961a96ec05a56d5d60d1a7e3d72571ed41abf`, MIT option, copyright 2010 Polygon Planet (file header). `PEAR/DB/posql.php::DB_posql::modifyLimitQuery` lines 715–719 → `drivers/adodb/PosqlPagination.php`. Two executable body lines preserved exactly; static wrapper and bounded/validated inputs are new. Upstream file preserved verbatim at `reference/posql/PEAR/DB/posql.php`, licensed with `licenses/Posql-MIT.txt`, hashes in `reference/provenance.json`. The 37 original Posql method-definition lines counted in M5 remain; two more executable body lines recovered here (different counting denominator, no arbitrary percentage).
- **ADOdb Lite 1.42** and **Gladius**: reviewed historical `gladius_driver.inc` and driver metadata/connection patterns. No code incorporated; Gladius GPLv2 compatibility remains unconfirmed. The historic ADOdb Lite driver is not the modern API contract.
- **ADOdb official** v5.22.12 `adodb.inc.php` (blob `1087acfa13bb6e460d23125c65dafc61d7b9349c`) and master driver source inspected to implement API compatibility. Upstream library not bundled or copied; optional external dependency with BSD-3-Clause/LGPL-2.1-or-later dual licensing. Runtime compatibility was pending in M8; see M8.1 below for verification. The contract double is test-only original code.
- New GrugletDB code: optional connection and recordset driver, safe binding, registration, snapshot-aware catalog introspection, ambiguous-commit behavior, tests, and docs. Earlier donor ports preserved unchanged. No new runtime dependency for native engine.

## M8.1 — official runtime validation

The user-provided ADOdb v5.22.12 archive is an unmodified optional test dependency, identified by archive SHA-256 and per-file hashes in `reference/provenance.json`. Its own `LICENSE.md` specifies BSD-3-Clause OR LGPL-2.1-or-later. No new historical or modern upstream source was copied in M8.1, and the archive is not bundled. All earlier recovered code (including Posql pagination) and notices are preserved. The driver fixes, direct-projection metadata, table-level single INTEGER PRIMARY KEY grammar, helper tests, benchmark and documentation are original GPL-3.0-only code.

## M9a — integrity and production hardening

Recovered original SQLite 3.40.1 `test/affinity2.test` (public-domain copyright disclaimer), specifically `affinity2-100` setup and nine SELECT regression cases `110,120,130,140,150,200,210,220,300`. `tests/sql/affinity.py` extracts their SQL directly from the preserved Tcl file and adapts the harness to GrugletDB/SQLite differential execution. The additional indexed/unindexed CAST probes are new tests. The original `src/pragma.c` is preserved as a design reference for the distinction between `integrity_check` and `quick_check` (around lines 1624–1648); no VDBE or B-tree integrity-check implementation has been translated. `src/Integrity.php`, `BinaryLsm::verifyState()`, the initialization marker, planner fix, test and benchmark code are new GPL-3.0-only implementation. `reference/provenance.json` records exact paths, revision and SHA-256. `tools/verify-reference.py` verifies previous preserved files and, when provided the original ZIPs, archived source/distribution hashes. This is a provenance check, not a complete license/legal audit. Existing historical implementations and notices remain unchanged; no additional donor runtime code in M9a.

## M9b — Performance and durability

- **SlateDB** revision `b44a85cc22bf225d88758d58f38b81c1eead94b6`, Apache-2.0. `slatedb/src/size_tiered_compaction.rs::build_compactable_run()` (lines 483–526) → `src/CompactionPolicy.php::candidates()`. Direct selective Rust-to-PHP adaptation of the bounded consecutive-run selection, stopping at the first run exceeding the size multiplier relative to the minimum accepted size. GrugletDB uses record counts as an approximate size, fixed ratio 4 and max 32, no distributed backpressure/conflict checker; `select()` and safe partial merge/rebase integration are new GrugletDB code. The adaptation retains its Apache-2.0 notice and is combined with the GPL-3.0-only project. The upstream file and license are preserved verbatim under `reference/slatedb/`. No other SlateDB scheduler code ported.
- **BoltDB** revision `fd01fc79c553a8e99d512a07e8e0c63d4a3ccfc5`, MIT, `db.go::DB.Batch`, `batch.trigger` and `batch.run` inspected for size/time-bounded batching. Architectural reference only: GrugletDB uses filesystem request ownership and OCC rather than Go channels/callback retries. Original source and MIT license preserved under `reference/bolt/`.
- New GrugletDB code: adaptive collection delay, directory barrier coalescing, physical partial merge retaining tombstones until the oldest run is included, policy integration, fault injection, tests and benchmark harnesses. No additional code from HC-tree or JDBM3 was copied; previously recovered components remain unchanged. Exact hashes and paths: `reference/provenance.json`. No arbitrary code-reuse percentage is claimed.

## M9c — SQL constraints and UPSERT

- **rqlite/sql**, MIT, revision `5c0832fea6e181e88826f212bff8107fa0a6947e`: selective PHP translations of `parser.go::parseCheckConstraint` (751–772), `parseForeignKeyConstraint` (887 onward: single-column form and referenced table/column, restricted NO ACTION), and `parseUpsertClause` (1823 onward: conflict target, DO NOTHING, UPDATE SET and optional update WHERE). The original Go source is already preserved verbatim at `reference/rqlite-sql/parser.go`; its SHA-256 is checked by the cumulative provenance script. GrugletDB uses compact arrays rather than the Go AST. No claim of full grammar translation.
- **SQLite 3.40.1**, public-domain source, revision `df5c253c0b3dd24916e4ec7cf77d3db5294cc9fd45ae7b9c5e82ad8197f38a24`: selected SQL from `test/check.test` check-1.x and `test/upsert1.test` upsert1-100..120 transcribed/split into individual statements; `test/fkey1.test` fkey1-2.1 SQL extracted directly, with an added parent DROP. Original Tcl files (with disclaimers) preserved in `reference/sqlite/`; exact SHA-256 in `reference/provenance.json`. Historical Tcl harness is not executed. Other test scenarios, including AUTOINCREMENT, are original GrugletDB probes.
- `src/Sql/Constraints.php` (CHECK execution, transactional foreign-key validation, unique guard lookup, update integration and ROWID sequence), integrity extensions and ADOdb foreign key introspection are new GPL-3.0-only code. No SQLite C engine code incorporated in this increment. Previous donor contributions retained. No arbitrary reuse percentage claimed.

## M9c.2 — Referential actions, ADD COLUMN, subqueries

- **rqlite/sql**, MIT, revision `5c0832fea6e181e88826f212bff8107fa0a6947e`: inspected the original `parser.go` from the supplied archive and preserved M5 donor. Selectively extended `foreignConstraint()` using `parseForeignKeyConstraint()` lines 963–1010 (ON event/action dispatch, only CASCADE, SET NULL, NO ACTION); `ALTER TABLE ... ADD [COLUMN]` uses the ADD branch of `parseAlterTableStatement()` (3726 onward). EXISTS/parenthesized SELECT/IN SELECT use the upstream parsing flow in `parseOperand`, `parseExists`, `parseInExpr` and `parseExprList` as a reference, with a factored GrugletDB `selectBody()` and its original array AST. These are restricted control-flow adaptations, not wholesale Go parser ports. No new standalone upstream file bundled for rqlite; original source and MIT notice already present at `reference/rqlite-sql/`.
- **SQLite 3.40.1**, public-domain disclaimer, revision `df5c253c0b3dd24916e4ec7cf77d3db5294cc9fd45ae7b9c5e82ad8197f38a24`: `alter.test` alter-8.1/8.2 (SQL retained, ORDER BY added for reproducibility); `fkey2.test` fkey2-4.1/4.2 (adapted to declared INTEGER PRIMARY KEY, omit triggers and unrelated t2, tree/deletion/rollback); `select1.test` select1-15.1/15.3 (setup and IN SELECT query, omit external connection and DROP INDEX). The three original Tcl files are preserved verbatim in `reference/sqlite/`; selected/adapted SQL in `tests/sql/frozen/alter.cases.json`. Original Tcl harness not executed. Exact paths/hashes in `reference/provenance.json`.
- Incremental FK dependency collection, safe indexed child lookup, recursive actions and final statement checks, row rewrite for ADD COLUMN, subquery materialization and affinity-aware evaluation, tests and benchmark harnesses are original GrugletDB GPL-3.0-only implementation. No SQLite C engine code imported. Prior contributions retained. No arbitrary percentage of recovery; 51 cumulative hash checks passed, not a legal audit.

## M9c.3 — Shared immutable metadata

- **SlateDB** revision `b44a85cc22bf225d88758d58f38b81c1eead94b6`, Apache-2.0: `slatedb/src/manifest/mod.rs::LsmTreeState::sst_views` (76–80) and `ManifestCore::all_sst_views` (559–561). Small selective adaptation of nested reference traversal into `ManifestMetadata::objects()`, enumerating block objects and their owning run descriptors. This is a limited algorithmic adaptation, not a verbatim translation of the Rust implementation or a port of its manifest format. `schemas/manifest.fbs` is preserved as a design reference for versioned manifests; no FlatBuffers code is incorporated. Original files and license are preserved under `reference/slatedb/`. Hashes in `reference/provenance.json`.
- The content-addressed format v2, cache, migration, mixed-history archive/GC integration, independent integrity checks, tests and benchmarks are original GPL-3.0-only GrugletDB code. No new code from HC-tree, JDBM3 or BoltDB was incorporated. Previous donor contributions retained; no recovery percentage asserted.

## M9d

No new donor implementation or fixture incorporated. KeyEnvelope, administrative CLI and parser resource bounds are original GrugletDB code; existing Aes256Gcm/OpenSSL provider reused. The previous donor porting and attribution remain unchanged. Mechanical audit: 55/55 historical provenance checks and 13/13 license-text/header checks. Run `python3 tools/audit-licenses.py <archives dir>` to repeat it; this is not a legal certification.

## M9d.2 — Cryptographic lifecycle

No additional historical source copied or translated. `DomainMigration.php`, `GcmBudget.php`, changes to `KeyEnvelope.php`, CLI and tests are original GPL-3.0-only code. Existing M6 checkpoint/snapshot protection and M9c.3 run-descriptor representation are reused, including earlier attributed SlateDB adaptations. OpenSSL remains the primitive provider; no historical cryptographic implementations imported. Rechecked the preserved sources and original archives with `tools/verify-reference.py --archives DIR`: 55/55 SHA-256 checks passed. This checks identity, not legal compatibility or security.

## M9e.1 — Packed storage and offset seeking

- **SlateDB**, revision `b44a85cc22bf225d88758d58f38b81c1eead94b6`, Apache-2.0 (copyright 2024 Chris Riccomini). `slatedb/src/format/sst.rs::block_byte_range()` lines 1049–1060 → `src/BinaryEngine.php::extractBlock()`: small selective adaptation of the explicit encoded-length branch (offset..offset+length), with bounds validation and extraction only after complete pack authentication. The old implicit-length branch, compression, transformer and actual remote range implementation are not ported. `slatedb/src/format/block.rs::BlockBuilderV1::add()` (offset capture, line ~150) and `Block::encode()` (offset array, lines 15–24) → `BinaryLsm::offsets()` selectively adapts offset accumulation and binary representation; GrugletDB uses a transient network-endian uint32 table rather than the persisted upstream u16 array and uses its own record decoder/binary search. No wholesale SSTable format or byte-for-byte Rust code reused. Original files and license preserved under `reference/slatedb/`; exact archive and file hashes in `reference/provenance.json`.
- **BoltDB** `tx.go::Tx.write` (474–530, sorted pages and one fdatasync) inspected from original supplied archive; single-file in-place page protocol is not directly compatible with immutable-object persistence. Design reference only, source already preserved for M6. **JDBM3** `DBCacheMRU.java::cacheGet/cachePut` (Apache-2.0 file header, 2010 Cees De Groot, Alex Boisvert, Jan Kotek) inspected for LRU touch/eviction; no direct port, no additional source distributed. **HC-tree** `src/hctree.c` transaction validation around lines 1870–1955 inspected for prepublication validation; no copied code. Existing GrugletDB OCC remains unchanged.
- GDP1 pack container, manifest v3 bounded inlining, snapshot cache, pack-aware integrity, CLI repack, reservation protocol and tests are new GPL-3.0-only code. No arbitrary reuse percentage claimed. 59/59 cumulative SHA-256 checks against supplied artifacts. No additional crypto implementation copied.

## M9e.2 — Authenticated range reads and optimistic validation

- **SlateDB**, revision `b44a85cc22bf225d88758d58f38b81c1eead94b6`, Apache-2.0 (copyright 2024 Chris Riccomini): `slatedb/src/sst_io.rs::ReadOnlyObject::read_range` → `src/Remote/S3Store.php::readRawRange()`. Limited adaptation of the bounded-range request/read-response flow; conversion of half-open intervals to inclusive HTTP byte offsets and strict Content-Range validation are GrugletDB additions. No Rust object_store client, async infrastructure or upstream validation retry was imported. Earlier block-offset adaptations are retained. The complete upstream source and license are preserved in `reference/slatedb/`.
- **HC-tree**, archive `hctree.zip` (SHA-256 recorded; no revision in ZIP comment): preserved `test/hct_conflict1.test` with the original 2021 June 1 public-domain disclaimer. `tests/storage/occ_scenarios.php` adapts the `1.integer.1.0–1.8` stale update/delete and atomic rollback scenarios, retaining the original SQL operations and expected logical rows with prepared setup and explicit ordering. Tcl harness and HC-tree runtime are not imported. The test uses GrugletDB's Conflict exception, not SQLite BUSY. No claim of HC-tree engine porting.
- The GDR1 physical envelope, independent AEAD frames, block digest/pack size descriptors, mode marker, cache integration, range fast path and group point-value memoization are original GPL-3.0-only GrugletDB code. No new BoltDB or JDBM3 code imported. No arbitrary reuse percentage. `reference/provenance.json` records exact source/archive hashes and revision when available; `tools/verify-reference.py --archives DIR` verifies all accumulated donor hashes. Hash verification is not a legal audit.

## M7.1a — Distributed storage optimization

- **simple-s3**, MIT, copyright 2022 Matthieu Napoli, revision `1dcb740603510a01cce057346c14087531b688be`: `src/Remote/SimpleS3.php::fromEnvironmentVariables()` from the exact already preserved M7 source is adapted into `src/Remote/S3Signer.php::fromEnvironmentVariables()`. Original three environment credential inputs and factory construction retained; changed from `$_SERVER` to `getenv`, explicit missing-key validation, optional session token, and GrugletDB signer constructor. Prior direct signature methods and notice retained. No curl/DOM/SDK dependency or upstream credential refresh code imported. See `reference/provenance.json`.
- **SlateDB**, Apache-2.0, copyright 2024 Chris Riccomini, revision `b44a85cc22bf225d88758d58f38b81c1eead94b6`: `slatedb/src/db_cache/foyer_hybrid.rs` and `slatedb/src/block_cache_policy.rs` inspected and preserved verbatim with full LICENSE in `reference/slatedb/`. Design references for bounded on-disk caching and selective cache policy only. The new cache implementation is original PHP, not a Foyer port. No external crate used. See `reference/provenance.json` for exact SHA-256 and sizes.
- `S3ObjectCache`, freshness scopes, conditional ETag receipt reuse, `RefreshingS3Signer` and integration runner are new GrugletDB code. Prior donor contributions preserved; no arbitrary reuse percentage claimed. `tools/verify-reference.py --archives DIR` verifies all accumulated donor sources and archive identities: 68/68 checks passed. Not an independent license or security certification.

## M7.1b — SlateDB epoch fencing

Selective adaptation: `slatedb-txn-obj/src/lib.rs`, `FenceableTransactionalObject::init` (307–325) and `check_epoch` (416–425) in `src/Remote/S3Store.php` and `src/DistributedControl.php`. Upstream copyright 2024 Chris Riccomini; Apache-2.0. Checked increment and reject stale/future epoch (error rather than panic); add explicit owner-token check, atomic S3 ETag guard. No WAL/async code imported. Reuse M6 `CheckpointRoots`. Preserved original and license in `reference/slatedb`, hashes and revision in `reference/provenance.json`.

## M7.1c — Bounded distributed queue

- **SlateDB**, Apache-2.0, copyright 2024 Chris Riccomini, revision `b44a85cc22bf225d88758d58f38b81c1eead94b6`: small selective Rust-to-PHP adaptation of `ResourceLimiterInner::can_allocate()` (`slatedb/src/wal/slatedb/resource_limiter.rs`) into `DistributedQueue::fits()`. Checked-add and limit comparison translated to a subtraction guard for PHP integers. No forced allocations, guards, Rust runtime or upstream WAL machinery imported. Original file and LICENSE retained.
- **BoltDB**, MIT, copyright 2013 Ben Johnson, revision `fd01fc79c553a8e99d512a07e8e0c63d4a3ccfc5`: `db.go::DB.Batch` / `batch.run` preserved and studied as a design reference for collection window and frozen batch. No direct Go-to-PHP port in this increment.
- `DistributedQueue`, v4 record, atomic receipts, explicit reader roots and inventory are original GrugletDB code, reusing M7.1b fencing and previous group planner. Exact hashes and revision in `reference/provenance.json`. 77/77 cumulative SHA-256 checks passed with original archives. No percentage of code reuse claimed.

## M7.1d — Distributed maintenance

- SlateDB, Apache-2.0, copyright 2024 Chris Riccomini, revision `b44a85cc22bf225d88758d58f38b81c1eead94b6`: `slatedb/src/garbage_collector/compacted_gc.rs::collect_active_ssts` and `rfcs/0026-garbage-collector-boundary.md` inspected as design references for the union of active references and conservative GC boundaries. Original files and LICENSE preserved under `reference/slatedb/`. No direct translation of GC deletion or boundary algorithm; evacuation uses existing GrugletDB manifest/object traversal and new PHP code. Earlier actual fencing/queue/checkpoint adaptations retained. Exact source and archive hashes in `reference/provenance.json`; 81/81 cumulative SHA-256 checks against supplied archives. No arbitrary reuse percentage claimed.

## M9f — Reliability scenarios

- **SQLite 3.40.1**, revision as in earlier `reference/provenance.json`, public-domain declarations retained: exact `test/trans.test` (selected trans-6.1–6.6, DROP/recreate table and rollback) and `test/savepoint.test` (selected savepoint-1.4.1–1.6, nested release/rollback semantics). Adapted selected SQL and observations into `tests/storage/history_differential.py` using live compiled SQLite oracle; no Tcl harness or SQLite engine imported. Explicitly adapted catalog/autocommit observations to observable row values, not full original test execution. Random sequence generator is original.
- **HC-tree**, archive `hctree.zip`, revision not supplied, public-domain disclaimer: exact `test/hct_conflict2.test` preserved; selective scenarios 2.0–2.3, 3.0–3.3, 5.0–5.1, 6.0–6.4 and 6.5–6.8 adapted in `tests/storage/conflict_scenarios.php`. Use full composite rather than upstream partial index, deterministic ORDER BY, and GrugletDB Conflict rather than SQLite BUSY. No HC-tree runtime translation.
- The ledger history verifier, crash harness, real ENOSPC harness and local GC CLI fix are original GPL-3.0-only code. No arbitrary reuse percentages. Exact hashes and paths in `reference/provenance.json`; cumulative `tools/verify-reference.py --archives DIR` 86/86 checks passed.

## M9f.2 — Qualification tooling

Original GPL-3.0-only test harnesses extend the M9f independent replay and historical test adaptations already recorded. Rebuilt pinned SQLite 3.40.1 solely as a development oracle; no new donor source or runtime code imported. No arbitrary reuse percentage. The 86/86 cumulative SHA-256 checks were repeated against original archives. `src/`, `bin/`, and `drivers/` are byte-identical to M9f.

## M7.2 — AWS integration and snapshot rebuild

- Existing MIT-derived `S3Signer::signRequest` from preserved simple-s3 revision `1dcb740603510a01cce057346c14087531b688be`, `src/Remote/SimpleS3.php`: generalized the existing service scope and HMAC derivation from hard-coded S3 to explicit `s3`, `sts`, `kms`. No additional original donor file imported; prior copyright and MIT notice retained.
- `AwsCloud.php`, KMS envelope-file extension, CLI and test harnesses are original GrugletDB code; the rebuild reuses existing BinaryLsm sorted-run builder and previous fencing/checkpoint machinery. AWS API reference documentation used for wire contracts (see ADR-028), no AWS SDK source copied. Python botocore is an external development-test dependency, not distributed runtime code. No new historical source ported and no reuse percentage claimed.
- Cumulative `tools/verify-reference.py --archives DIR` repeated: 86/86 SHA-256 checks passed against original archives.

## M11.1 — Local I/O qualification

- **SQLite 3.40.1**, revision `df5c253c0b3dd24916e4ec7cf77d3db5294cc9fd45ae7b9c5e82ad8197f38a24`, public-domain disclaimers: preserve `test/ioerr.test` and `test/ioerr2.test` verbatim. Adapt the fault-sweep strategy of `ioerr-1`/`ioerr-2` and the transient/persistent ordinal iteration plus post-failure reopen/integrity verification in `ioerr2-3`/`ioerr2-4` into `tests/storage/io_faults.py`. Workload and POSIX interposition are original; no Tcl harness, pager, VFS or SQLite runtime copied. `reference/provenance.json` records original archive/member paths, byte counts and hashes. `tools/verify-reference.py --archives DIR` verifies the earlier 86 checks and three additional SHA-256 checks, plus exact original-member equality.
- Changes to `src/Storage.php` and `src/Database.php` are original GPL-3.0-only recovery-barrier code. No new donor runtime code or mandatory runtime dependency. The test-only C shim is not a production component.

## M11.2 — SQL and binary input hardening

- **SQLite 3.40.1**, revision `df5c253c0b3dd24916e4ec7cf77d3db5294cc9fd45ae7b9c5e82ad8197f38a24`, public-domain disclaimers: preserve `test/fuzz.test` (seeded semi-random SQL parse trees; selected regressions fuzz-1.1 and fuzz-1.10) and `test/limit.test` (limit-12.1–12.4) byte-for-byte. The fuzz-1.1 case is deliberately adapted to GrugletDB's existing invalid UTF-8 rejection policy, not claimed as SQLite parity. Limit-12 cases use local fixture names. `tests/security/sql_fuzz.php` is an original generator/mutator with seeded grammar, not a port of SQLite's Tcl generator, VDBE or parser. `tests/security/malicious_input.php` contains the six selected scenario adaptations and original negative tests.
- All hardening changes are original GPL-3.0-only code, preserving earlier Posql, rqlite/sql, SlateDB and other adaptations and their notices. No new donor runtime code or external production dependency. `reference/provenance.json` records exact archive/member hashes and bytes; `tools/verify-reference.py --archives DIR` verifies 92 cumulative hashes against the supplied archives.

## M11.3 — Selective query planning

- **SQLite 3.40.1**, revision `df5c253c0b3dd24916e4ec7cf77d3db5294cc9fd45ae7b9c5e82ad8197f38a24`, public-domain copyright disclaimer: `src/where.c::whereShortCut()` (lines 5178–5267, specifically 5207–5246: test ROWID equality first, then loop over unique indexes and require equality on every key column before declaring a one-row indexed path). Selective algorithm adaptation C → PHP in `src/Sql/Connection.php::access`; uses GrugletDB's already-existing non-NULL unique guard and existing equality-term extraction. Does not import SQLite's LogEst, cost estimates, B-tree search, VDBE or complete optimizer. Source preserved verbatim.
- `test/eqp.test` cases 1.3, 1.4 and 2.4.1: adapted diagnostic tests in `tests/sql/planner.php`. The ordered case uses INTEGER PRIMARY KEY order rather than SQLite's order-preserving secondary index, since GrugletDB's secondary tuple encoding does not preserve SQL order. Diagnostic text is different.
- Reverse transaction-overlay merge, sort elimination, first-source predicate narrowing, compound equality join probing, EXPLAIN implementation, independent randomized differential tests and benchmark harness are original GPL-3.0-only work using prior binary engine capabilities. No mandatory dependency, persistent format change, or arbitrary reuse percentage.
- `reference/provenance.json` records exact archive/member hashes and sizes; `tools/verify-reference.py --archives DIR` verifies 95 cumulative SHA-256 checks and exact source-member equality.

## M11.3b — Cardinality statistics and bounded sorting

- **SQLite 3.40.1**, revision `df5c253c0b3dd24916e4ec7cf77d3db5294cc9fd45ae7b9c5e82ad8197f38a24`, public-domain copyright disclaimer: `src/analyze.c::statPush()` (701–740, change-position / distinct-prefix accumulation), `statGet()` (813 onward, specifically 866–868, rounded mean with near-one correction). Selectively translated to `src/Sql/PlannerStatistics.php::analyzeTable`; initial row counts and empty-index behavior are adapted for the GrugletDB index encoding. No SQLite VM, STAT4 sampling, LogEst, full cost model or sqlite_stat1 table imported. Original file preserved verbatim.
- `test/analyze.test` cases analyze-3.1 and analyze-3.2 adapted to read the advisory schema statistics instead of sqlite_stat1. Original source preserved. `reference/provenance.json` records exact archive/member paths, SHA-256 and sizes; cumulative 98 checks with original archives.
- Cost score, catalog integration, TopN heap, regression harness and benchmarks are original GPL-3.0-only code. No new BoltDB, HC-tree, JDBM3 or SlateDB runtime code imported; existing portings preserved. No new mandatory dependency or reuse percentage.

## M11.3c — Bounded authenticated slice cache and local commit path

- **JDBM3** archive revision `f50c92afe8ffe80b6925d36a717da3118468b8ba` (ZIP comment; not independently authenticated). `src/main/java/org/apache/jdbm/DBCacheMRU.java`, copyright 2010 Cees De Groot, Alex Boisvert, Jan Kotek, Apache-2.0: selective Java-to-PHP adaptation of `cacheGet`, `cachePut`, `purgeEntry` recency/eviction flow into `src/BinaryEngine.php::cached/remember`. The earlier pack LRU already implemented a similar policy; this increment refactors it to share the same bounded budget with verified hot block slices, rather than importing a new page manager. JDBM3 mutable/dirty records, writeback and Java synchronization are not ported. Original source preserved.
- `DBCacheMRUTest.java::testCacheMaxSize()` adapted in `tests/storage/direct_commit.php` to exceed the entry limit and verify eviction and touch order, with a byte ceiling. The original test has no separate header; archive license and POM declare Apache 2. Original test, POM and license preserved; no Java source is loaded by the runtime.
- **BoltDB** `db.go::DB.Batch`, `batch.run` inspected again from the exact MIT archive (preserved in earlier donor directories). Design reference for single/batched work, no new code translation; the direct local path is original GrugletDB and is not Bolt's retry-callback algorithm. Existing SlateDB transient-offset adaptation reused for lower-bound scans. No new HC-tree source imported.
- `reference/provenance.json` records exact archive/member hashes and sizes. 103 cumulative checks with supplied originals. The shared cache, range integration, direct publication and new fault/benchmark harness are GPL-3.0-only combined work with retained upstream notices. No arbitrary code-reuse percentage.


## M11.3d — Local consolidation fallback and multi-key advisory locks

- **SlateDB**, Apache-2.0, copyright 2024 Chris Riccomini, revision `b44a85cc22bf225d88758d58f38b81c1eead94b6`, `slatedb/src/size_tiered_compaction.rs::pick_next_compaction()` (consolidation branch, lines 415–432) -> `src/CompactionPolicy.php::selectAdaptive()`. Selective Rust-to-PHP adaptation of `min(max_compaction_sources, projected_count - threshold + 1)` and newest-first consecutive selection without size filtering when ordinary tiering finds no candidate. GrugletDB chooses a local low watermark of half the trigger threshold (new policy), has no active distributed compactions in the selector, preserves existing rebase/lock protocol, and caps fallback to 32 sources by default. Existing `candidates()` adaptation retained. `test_consolidation_source_limit_keeps_newest_sources` (lines 888–921) -> adapted source-limit checks in `tests/storage/compaction_policy.php` (positive sizes, local low watermark; zero/one source-limit cases are intentionally invalid). The exact original source, LICENSE and archive/member SHA-256 are already preserved in `reference/slatedb/` and `reference/provenance.json`. No duplicate donor file or new source archive is necessary. No SlateDB distributed scheduler imported.
- Multi-key striped locking extends GrugletDB's existing single-key lock protocol; sorted lock-set acquisition, duplicate removal and process-level nesting guard are original PHP. HC-tree and BoltDB remain design/test references in this increment, not new runtime ports. No percentage of reused code claimed. No new runtime dependency.


## M11.3e — Byte-aware compaction and adaptive collection windows

- Original GPL-3.0-only local policy extensions and measurement harness. `CompactionPolicy.php` retains the earlier Apache-2.0 SlateDB adaptation and its notice; `selectBytes` is original local policy using the earlier ratio and source-cap concepts, not a new upstream translation. `LocalBatchPolicy` and local file-size accounting are original code. No new donor archive or imported donor implementation. Existing pinned source copies and notices unchanged. The rolling, fault and ledger harnesses extend prior GrugletDB tests; no new upstream claims or reuse percentage.

## M11.4 — Operability and observability

Original GPL-3.0-only implementation in `src/Operations.php`, `bin/operations.php`, `tests/ops/`, and `tools/test-operations.sh`; new inspection mode, counters and facade wiring in existing files. Existing integrity and recovery mechanisms are invoked rather than copied. No additional donor sources, adaptations, licensing changes or persistent-format changes.

## M11.5

Original GPL-3.0-only changes to `src/Storage.php`, `src/GroupCommit.php`, `tests/remote/nfs_*` and `tests/remote/nfs_preflight.py`. Reuses existing GrugletDB M11.3e transfer worker and M9f independent replay. Linux man-pages and AWS documentation are technical references, not copied donor code. Preserved historical source snapshots unchanged.

## M11.6

Original GPL-3.0-only HTTP response validation and qualification harness; reuses GrugletDB signed loopback, existing S3 transport and earlier donor adaptations unchanged. AWS API documentation is a technical reference, not copied source. No new donor imports.

## M11.7b

Original GPL-3.0-only generation copy, boundary marker, reconciliation and test harness. SlateDB RFC 0026 (already preserved) is a design reference only; no donor code imported or adapted in this milestone. Historical source copies and upstream notices unchanged.

## M11.7c — Writer admission and persistent GC barriers

New writer registration, control-v3 schema, scope guards, barrier management, CLI and tests are original GPL-3.0-only GrugletDB code. The earlier SlateDB fencing adaptation remains attributed in DistributedControl. No new donor code copied or translated; archived source, laboratory and license files are unchanged.

## M11.7d — Recoverable orphan GC and stale deletion exclusion

Original GPL-3.0-only control-v4, permanent retirement experiment, guarded publication, persistent intent, CLI and loopback tests. Prior SlateDB-derived fencing and manifest traversal remain attributed. No new donor source imported or translated. Preserved historical source archives and notices unchanged.

## M11.7e — Generation-aware physical object addressing

Original GPL-3.0-only v8 physical identity, generation high-water mark, control-v5 validation, atomic intent rotation, copy guards, CLI and extended loopback/admission tests. Existing GrugletDB v7 and v6 test harnesses adapted; no new upstream source imports or translations. Prior attributed SlateDB and other adaptations, donor sources and notices preserved.

## M11.8 — Portable backup

Original GPL-3.0-only typed reference remapping, archive catalog, isolated replica publication, CLI and loopback tests. Existing GrugletDB snapshot, integrity and writer admission code reused. No new upstream code imported or translated.

## M11.9 — Distributed recovery and lifecycle operations

Original GPL-3.0-only recovery planning, reconciliation, metrics, CLI and loopback tests. Existing GrugletDB CAS, queue and GC mechanisms reused. No new upstream code imported or adapted; preserved sources and notices unchanged.

### M11.10 qualification-only changes

Original GPL-3.0-only maintenance code: derive the ADOdb version from the existing package VERSION file, fix the NFS harness test-key forwarding, add a local qualification runner and manual CI workflow. No new donor code. Existing reference and license files are byte-identical to alpha.20.

### M12.1

Original GPL-3.0-only distribution builder, consumer smoke and CI integration. No donor code or runtime source changes. The full source edition preserves all reference/license files; the PHP edition retains all donor reference files and notices but excludes developer-only laboratory, test, benchmark and tooling directories.

### M12.6 — public alpha preparation

New original GPL-3.0-only quickstart, local preflight and documentation; no new donor source. Existing runtime and historical corpus unchanged.
