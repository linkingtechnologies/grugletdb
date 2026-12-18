# M0 — source acquisition and preliminary audit

Six supplied archives verified by CRC and recorded with SHA-256 in reference/manifest.json. Git commit identifiers are archive comments, not independently authenticated. Original ZIPs remain separate, unchanged. No historical source redistributed in this workbench.

## Findings
- Posql: README and src/posql.php explicitly offer MIT or GPLv2. Elect MIT for future incorporation, subject to file-level review. PHP 8.4.24 `php -n` smoke test opens database, creates table, inserts, selects. Deprecations observed in utf8.php:138, expr.php:673, core.php:1702/472 and parser.php:2316. `SELECT *` exposes rowid, ctime, utime; integer id is string. src/expr.php:226,243,342,361 uses eval. src/scan.php:78,138 scans tables. src/file.php:146,305 modifies file lines. src/posql.php:2026,2040,2054 exposes transaction methods; crash durability not established.
- Gladius 0.8.1: README specifies GPL version 2 without later-version permission; research only. adodb_sql_drivers/gladius/gladius_transaction_module.inc explicitly says transactions unsupported, BeginTrans/RollbackTrans return false. Do not copy code into GPLv3 core.
- ADOdb Lite: documentation/license.txt is LGPL 2.1; separate gladius driver carries GPL notice; audit per file before reuse.
- YetiSQL: composer.json requires PHP >=8.3 only at runtime; MIT LICENSE. Engine/Pager.php:616–665,819–839 does not check all fwrite/fflush/fsync return values. This is a durability risk, not proof of actual corruption. Tests directory absent in uploaded archive. Independent stress tests needed. No code incorporated.
- LDBA: MIT; composer.json requires simplito/pson-php ~1.0.0, so not dependency-free as distributed. Research only.
- SQLite 3.40.1: LICENSE.md disclaims copyright; review individual bundled extensions separately. Reference only.

## Decision
Keep Posql as historical base; no eval in new runtime. Build compatibility harness and profile before deciding which parser/execution components survive. Storage must explicitly handle partial writes, flush failures and recovery. No claims of ACID or performance yet. M0 remains open for file-level license audit and source map. M1 smoke probes begun. Existing SQLite oracle results use its recorded version, not yet pinned to 3.40.1.

Run smoke probes with `php -n laboratory/adapters/smoke.php posql /path/to/Posql-master` or `php -n laboratory/adapters/smoke.php yeti /path/to/YetiSQL-main`. Run only trusted fixed SQL against historical engine.
