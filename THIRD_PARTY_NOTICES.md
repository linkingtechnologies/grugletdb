# GrugletDB third-party notices

> **License change.** The original GrugletDB code is now LGPL-3.0-only. Statements below that call new code or the combined work GPL-3.0-only (or GPLv3) record the terms in force when they were written. Donor code keeps the license named in its entry; Apache-2.0 and MIT portions stay under those licenses inside the LGPL files that contain them.

> The distributed modules (S3 store, signer, cache, queue, control, remote maintenance, AWS and related) have since moved from `src/` to `experimental/src/`, and their commands from `bin/` to `experimental/bin/`. Entries below keep the paths in force when they were written. No donor code or license changed in the move.

M10 adds no third-party source. All historical attributions below remain applicable. The new implementation is LGPL-3.0-only; original preserved donor files retain their own notices.

# Third-party notices — preliminary
M0 (superseded by the later entries): No upstream source is incorporated in this workbench. See docs/history/milestones/M0-acquisition.md and reference/manifest.json for provenance and license findings. Posql MIT path is proposed; Gladius is research-only; full file-level review is pending. Preserve original notices if code is incorporated later.

M1: `src/`, `tests/`, and `benchmarks/` contain original experimental code, not copied or translated upstream implementation code. Design references: JDBM3 (Apache 2.0), BoltDB (MIT), SlateDB (Apache 2.0), HC-tree (SQLite public-domain core, verify files), YetiSQL (MIT). Their acquisition manifests are retained for attribution and later file-level review. The previous legal/provenance findings remain preliminary.

M2: compaction rebase, local maintenance leases, GC and tests are original experimental GPLv3 code. No upstream source incorporated.

M3: binary block format, Bloom filter, cache, streaming merge, tests and benchmark harness are original experimental GPLv3 code. Design references SlateDB and other manifest entries are not incorporated or translated.

M4: cooperative group commit, ephemeral local request transport, conflict validation, key-lock stripes, instrumentation and tests are original experimental GPLv3 code. No upstream implementation has been copied or translated; HC-tree and SlateDB remain design references only.

M5: The preceding statements of no source incorporation apply to M0–M4 only. The SQL module contains three verbatim methods and one adapted method from Posql (MIT license option, copyright 2008–2019 Polygon Planet); selective translation of rqlite/sql scanner and precedence parser (MIT, copyright 2020 Ben Johnson); and ports/adaptations of SQLite 3.40.1 affinity and substring algorithms from public-domain core files. Selected scanner test literals are also recovered from rqlite/sql. The original source snapshots and licenses are preserved separately in `reference/posql/`, `reference/rqlite-sql/` and `reference/sqlite/` and `licenses/`. See `CODE_PROVENANCE.md` for exact sources, revisions and treatment. New implementation remains GPL-3.0-only. No other donor runtime code incorporated; broader license audits remain pending before future reuse.

M5.1b: additional restricted adaptations of rqlite/sql JOIN, GROUP BY/HAVING and SAVEPOINT parser control flow, same MIT revision and notices as M5. See CODE_PROVENANCE.md. Relational execution and savepoint storage are original GPL-3.0-only work.

M5.2 optionally calls the PHP OpenSSL extension for authenticated encryption. No OpenSSL implementation is copied or bundled; no additional historical source is incorporated in M5.2. The unencrypted runtime does not require OpenSSL.

M6: `src/Checkpoints.php` contains two selective Rust-to-PHP adaptations of SlateDB's `slatedb/src/manifest/store.rs` (`read_referenced_manifests` and `new_checkpoint`) at revision `b44a85cc22bf225d88758d58f38b81c1eead94b6`. Upstream Apache License 2.0, copyright 2024 Chris Riccomini; see `licenses/SlateDB-Apache-2.0.txt`. The adaptations are marked, changed for content-addressed IDs, PHP callbacks and manual checkpoint management, and distributed in the GPL-3.0-only combined work. BoltDB `fd01fc79c553a8e99d512a07e8e0c63d4a3ccfc5` (MIT, copyright 2013 Ben Johnson) is a design reference, not a port. Upstream originals and their licenses are preserved separately in `reference/slatedb/` and `reference/bolt/`. See `CODE_PROVENANCE.md` and `reference/provenance.json`. All archive, CLI and integration code not marked as adapted is new GrugletDB code.

M7: `src/S3Signer.php` directly incorporates the signing and header sorting methods from simple-s3 (`1dcb740603510a01cce057346c14087531b688be`, MIT, copyright 2022 Matthieu Napoli). The preserved upstream PHP source and MIT license are under `reference/simple-s3/` and `licenses/simple-s3-MIT.txt`. The signer retains MIT; the combined GrugletDB project uses GPL-3.0-only for new code. SlateDB conditional object updates and Flysystem adapter contracts are design references, not ports. Python botocore is optional for tests and is not bundled. See `CODE_PROVENANCE.md`.

M8: `drivers/adodb/PosqlPagination.php` incorporates the original method body from Posql `PEAR/DB/posql.php::modifyLimitQuery()` (Copyright (c) 2010 polygon planet; MIT license election, see `licenses/Posql-MIT.txt`). The original driver file is retained unmodified in `reference/posql/`. Modern ADOdb is an optional independently installed library dual-licensed BSD-3-Clause/LGPL-2.1-or-later; no distribution or upstream modern code bundled. Gladius and ADOdb Lite are research-only. The original test double is not ADOdb and must not be used in production.

M8.1: unmodified ADOdb 5.22.12 official user-provided distribution was used as an external test dependency. See `reference/provenance.json`. No new donor source is incorporated and the ADOdb distribution is not bundled. Prior notices and licenses remain applicable.

M9a: SQLite 3.40.1 `test/affinity2.test` and `src/pragma.c` are preserved under `reference/sqlite/`, with original public-domain copyright disclaimers. The setup and nine SQL regression queries from `affinity2.test` are directly recovered by `tests/sql/affinity.py`; `pragma.c` is a design reference only. See `licenses/SQLite-public-domain.txt`, `CODE_PROVENANCE.md`, and `reference/provenance.json`. No additional upstream runtime code was copied or translated. Earlier notices remain applicable.

M9b: `src/CompactionPolicy.php::candidates()` is a selective translation of SlateDB's `slatedb/src/size_tiered_compaction.rs::build_compactable_run()` at revision `b44a85cc22bf225d88758d58f38b81c1eead94b6` (Apache-2.0). Changes include record-count sizing, bounded local selection and removal of the distributed checker. Original source and full license are preserved under `reference/slatedb/` and `licenses/SlateDB-Apache-2.0.txt`. BoltDB `db.go` (MIT, copyright 2013 Ben Johnson) is preserved as a batching design reference only, with license under `reference/bolt/`. No direct BoltDB code was ported in M9b. See CODE_PROVENANCE.md. New integration code is GPL-3.0-only; the Apache-2.0 adaptation retains the upstream license notice.

M9c: `src/Sql/Parser.php` contains additional selective Go-to-PHP adaptations of rqlite/sql `parseCheckConstraint`, `parseForeignKeyConstraint` and `parseUpsertClause` (MIT, copyright Ben Johnson, revision `5c0832fea6e181e88826f212bff8107fa0a6947e`). The original parser and license remain under `reference/rqlite-sql/`. Original public-domain SQLite 3.40.1 Tcl tests `check.test`, `upsert1.test`, `fkey1.test` are preserved under `reference/sqlite/`; selected SQL is used in the differential suite. See `CODE_PROVENANCE.md` and `reference/provenance.json`. Constraint execution, AUTOINCREMENT, adapter changes and additional tests are original GPL-3.0-only work.

M9c.2: further restricted parser control-flow adaptations from the same MIT-licensed rqlite/sql revision (foreign actions, ADD COLUMN, nested SELECT parsing flow). SQLite 3.40.1 public-domain test files `alter.test`, `fkey2.test`, `select1.test` preserved verbatim with their notices in `reference/sqlite/`, with selected/adapted SQL exercised by the differential suite. See `CODE_PROVENANCE.md` and `reference/provenance.json`. Execution and transactional integration are original GPL-3.0-only code. Existing notices remain applicable.

M9c.3: small nested-reference traversal adaptation from SlateDB `LsmTreeState::sst_views` / `ManifestCore::all_sst_views` in `ManifestMetadata::objects()`, same pinned Apache-2.0 revision, copyright 2024 Chris Riccomini. Original `manifest/mod.rs`, `schemas/manifest.fbs` (design reference only) and full license preserved under `reference/slatedb/`; see `licenses/SlateDB-Apache-2.0.txt` and `CODE_PROVENANCE.md`. The new content-addressed format and integration are original GPL-3.0-only code. No FlatBuffers dependency.

M9d: No new third-party source incorporated. Key envelope wraps the existing master with the existing OpenSSL-based provider; no cryptographic implementation bundled. Composer and ADOdb remain external tooling/optional dependency. Five preserved upstream license texts were compared byte-for-byte to original archives; eight selected SQLite file headers were checked for public-domain notices. The earlier file-level attributions remain applicable. Run `python3 tools/audit-licenses.py <archives dir>` to repeat it.

M9e.1: `src/BinaryEngine.php` contains small selective adaptations from SlateDB `slatedb/src/format/sst.rs::block_byte_range` and `slatedb/src/format/block.rs::BlockBuilderV1::add`/`Block::encode`, same Apache-2.0 revision `b44a85cc22bf225d88758d58f38b81c1eead94b6`, copyright 2024 Chris Riccomini. Changed to authenticated whole-object slicing, transient PHP uint32 offsets, and GrugletDB's GDB3/GDP1 format. Full upstream files and Apache license preserved in `reference/slatedb/`, see `licenses/SlateDB-Apache-2.0.txt`. Combined work GPL-3.0-only; upstream notices retained. BoltDB, HC-tree and JDBM3 inspected only; no new code from them included. See CODE_PROVENANCE.md.

### M9e.2 additions

SlateDB `slatedb/src/sst_io.rs` (Apache-2.0; copyright 2024 Chris Riccomini): limited adaptation of bounded-range I/O flow in `src/S3Store.php`. Full upstream source and license preserved under `reference/slatedb/`; see `licenses/SlateDB-Apache-2.0.txt`. HC-tree `test/hct_conflict1.test` includes its original public-domain disclaimer, preserved under `reference/hctree/`; selected SQL regression scenarios adapted in `tests/storage/occ_scenarios.php`. No HC-tree runtime code copied. See CODE_PROVENANCE.md and reference/provenance.json.

### M7.1a additions

`S3Signer::fromEnvironmentVariables()` is adapted from simple-s3 `SimpleS3::fromEnvironmentVariables()` at the already preserved MIT revision `1dcb740603510a01cce057346c14087531b688be` (copyright 2022 Matthieu Napoli). Original source and MIT license retained (`reference/simple-s3/`, `licenses/simple-s3-MIT.txt`). SlateDB `foyer_hybrid.rs` and `block_cache_policy.rs` preserved as Apache-2.0 design references only in `reference/slatedb/` with LICENSE. No Foyer runtime code imported. New cache and lifecycle integration are original GPL-3.0-only code. See CODE_PROVENANCE.md and reference/provenance.json.

## M7.1b additional SlateDB adaptation

SlateDB, copyright 2024 Chris Riccomini, Apache-2.0. Checked epoch increment and epoch validation adapted from `slatedb-txn-obj/src/lib.rs` into PHP. Source and original license preserved under `reference/slatedb/`. See CODE_PROVENANCE and reference/provenance.json.

M7.1c: `src/DistributedQueue.php::fits` selectively adapts the admission predicate of SlateDB `slatedb/src/wal/slatedb/resource_limiter.rs` (Apache-2.0, copyright 2024 Chris Riccomini). Original file and full license in `reference/slatedb/`. BoltDB `db.go` is a design reference only (MIT, copyright 2013 Ben Johnson); original file and license in `reference/bolt/`. See CODE_PROVENANCE.md and reference/provenance.json.

M7.1d: SlateDB `slatedb/src/garbage_collector/compacted_gc.rs` and `rfcs/0026-garbage-collector-boundary.md` (Apache-2.0, copyright 2024 Chris Riccomini) preserved as design references only under `reference/slatedb/` with original LICENSE. No GC source ported. See CODE_PROVENANCE.md and reference/provenance.json.

### M9f additional test donors

SQLite 3.40.1 `test/trans.test` and `test/savepoint.test`, and HC-tree `test/hct_conflict2.test`, each carry an original public-domain copyright disclaimer. Complete original files are preserved under `reference/sqlite/` and `reference/hctree/`, with exact archive/path/hash in `reference/provenance.json`. Selected test scenario adaptations only; no additional upstream runtime code or external production dependency. Prior notices remain applicable.

### M7.2

The already MIT-derived simple-s3 SigV4 function is further adapted by parameterizing the service scope and HMAC service key for STS/KMS. Existing original copyright, source and license remain applicable. No additional third-party runtime library or donor source incorporated. New cloud adapters and offline rebuild are original GPL-3.0-only code. Botocore is used externally in development tests only.

### M11.1 SQLite I/O test donors

The original SQLite 3.40.1 `test/ioerr.test` and `test/ioerr2.test` are preserved with their public-domain copyright disclaimers under `reference/sqlite/test/`. Fault-sweep and post-error verification patterns are selectively adapted; no upstream production code is imported. See `CODE_PROVENANCE.md` and `reference/provenance.json`.

### M11.2 SQLite fuzz and limits test donors

SQLite 3.40.1 `test/fuzz.test` and `test/limit.test` carry public-domain copyright disclaimers, preserved verbatim under `reference/sqlite/test/`. Selected test scenarios and the seeded generation strategy are adapted; no upstream runtime or Tcl harness is imported. See `CODE_PROVENANCE.md` and `reference/provenance.json`.

### M11.3 SQLite query optimizer

SQLite 3.40.1 `src/where.c` and `test/eqp.test` carry public-domain copyright disclaimers, preserved verbatim in `reference/sqlite/`. The one-row path selection of `whereShortCut()` and selected diagnostic scenarios are adapted; no complete SQLite planner or VDBE is imported. See `CODE_PROVENANCE.md` and `reference/provenance.json`.

### M11.3b SQLite statistics

SQLite 3.40.1 `src/analyze.c` and `test/analyze.test` carry original public-domain notices, preserved verbatim under `reference/sqlite/`. Selective translation of prefix-change counting and mean cardinality in `PlannerStatistics.php`, and adapted test scenarios analyze-3.1 and analyze-3.2. See `CODE_PROVENANCE.md` and `reference/provenance.json`.

M11.3c: `src/BinaryEngine.php` contains selective adaptations of JDBM3 `DBCacheMRU.java::cacheGet/cachePut/purgeEntry`, copyright 2010 Cees De Groot, Alex Boisvert, Jan Kotek (Apache License 2.0), archive revision `f50c92afe8ffe80b6925d36a717da3118468b8ba`. Adapted Java mutable record-cache recency/eviction to verified immutable PHP byte slices, shared entry/byte budget. A cache-size test was adapted from `DBCacheMRUTest.java::testCacheMaxSize` (project Apache 2 declaration in POM and archive license; test lacks separate header). Original files and POM in `reference/jdbm3/`, complete original license in `licenses/JDBM3-Apache-2.0.html`. Combined implementation GPL-3.0-only; upstream notices and license retained. BoltDB remains a design reference for this increment. See CODE_PROVENANCE.md.


M11.3d: `src/CompactionPolicy.php::selectAdaptive()` extends the attributed SlateDB size-tiered adaptation with the bounded consolidation branch of `SizeTieredCompactionScheduler::pick_next_compaction()` and adapted source-limit test from `test_consolidation_source_limit_keeps_newest_sources`. Same Apache-2.0 revision and copyright as M9b. Changed to a local half-threshold watermark and existing serialized maintenance/rebase protocol. Original file and LICENSE remain in `reference/slatedb/`; no new third-party file or runtime dependency. Lock-set implementation is original GPL-3.0-only code. See CODE_PROVENANCE.md.

M12.8: no third-party source is incorporated. SQLite 3.40.1 (public domain) is used as a black-box test oracle by `tests/sql/differential.py` and ADOdb 5.22.12 (BSD-3-Clause or LGPL-2.1-or-later, user-provided) as an external test dependency; neither is distributed. See CODE_PROVENANCE.md.
