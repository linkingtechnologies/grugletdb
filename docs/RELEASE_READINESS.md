# Release readiness — 0.1.0-alpha.35

The PHP reference implementation is an experimental public-alpha candidate, not an authorized beta or production release. At `54e476c` the Core and Distribution gates passed. SQL conformance, application conformance and storage performance last ran, and passed, at `19a701c`; the only later commit changes documentation and benchmark results. Camila Framework performance last ran, and passed, at `679dedb`. The manual experimental release qualification has no recorded run. Earlier passes are in [qualification checkpoints](history/DEVELOPMENT_TIMELINE.md). A pass applies only to the tested commit, configuration and fault model. Requalify each release candidate.

## First Beta: evidence and open qualification

The intended `0.1.0-beta.1` is narrower than the source: see the [boundary](SUPPORT_MATRIX.md#first-beta-boundary). All evidence is this project's own testing. Test paths are relative to `tests/`; the tests run in the Core, SQL, application and distribution workflows unless marked manual.

| Area | Main evidence | Open for Beta |
|---|---|---|
| SQL and ADOdb | `sql/` differential and fuzz tests, SQLLogicTest, application workloads, `adodb/` with ADOdb 5.22.12 | Nothing beyond green CI |
| Indexes and packed storage | Ordered-index tests, independent key and manifest vectors, `storage/scale_history.php` up to 100,000 rows | Kill and I/O-error tests on `lsm-o1` |
| Transactions and group commit | `storage/occ*.php`, `ledger.py`, `locks.py`, `group_multiprocess.py` (kills on `lsm-o1`), SQL concurrency tests | 24-hour soak |
| Compaction and GC | `storage/compaction_crash.py`, `maintenance_multiprocess.py`, `retry_and_gc.php`; policy tests are manual (`tools/test-storage.sh`) | `test-storage.sh` in CI; kill during automatic collection |
| Backup, recovery and corruption | `backup/`, `storage/integrity.php`, `security/malicious_input.php`, process-kill witness rehearsal | Restore performed on ext4 |
| Encryption (experimental) | `security/` encryption and key rotation tests | No independent review; outside the claim |

## Release gates

| Gate | Public experimental alpha | First Beta | Production |
|---|---|---|---|
| Package manifest, checksums, two reproducible builds, consumer smoke | Required | Required | Required |
| Local SQL, ADOdb, local security regressions | Required | Required | Required, independently repeatable |
| Provenance and notices | Mechanical review required; owner reviews all redistribution before upload | As alpha | Independent review |
| Secret scanning / privacy review of full source and historical logs | Owner review required | As alpha | Repeatable independent audit |
| Repository ownership, package name and trademark review | Owner confirmation required | Not a Beta gate | Required |
| Working private disclosure channel | Required before public launch | Required if published | Required |
| Actual CI PHP 8.3/8.4/8.5 and Composer install | Disclose missing; required before registry submission | Required | Required |
| Release authenticity and signing | Owner approves trusted signing/distribution approach | Checksums; declare unsigned | Required |
| Real NFS/EFS and S3/MinIO multi-host, provider and partition semantics | Clearly mark unqualified | Clearly mark unqualified | Required for each claimed backend |
| 24–72 h sustained load, physical durability, RPO/RTO | Clearly mark unqualified | 24 h soak; declare the rest unqualified | Required for each claimed durability profile |
| Authentic HEAD replay / monotonic generation / stale DELETE | Document known risk; experimental remote only | As alpha | Live prevention or narrowly constrained independently qualified profile |
| Distributed AES-GCM usage budget, key custody, independent crypto review | Document limitations | Document limitations | Required where encrypted distributed storage is claimed |
| Stable interoperability and migration | No promise | No promise, declared | Defined and tested for each supported path |

## Release decision

Beta entry is blocked until [BETA-QA](RELEASE_CHECKLIST.md#beta-qa) passes and the owner approves. Independent review, physical power-loss tests, RPO/RTO, signing and trademark clearance are not Beta requirements: they appear as [declared limits](SUPPORT_MATRIX.md#declared-limits) and remain required before a production claim. Do not infer publication authorization from green CI. Packagist submission is separate. See [maintainer runbook](MAINTAINER_RELEASE.md).

The distribution matrix runs `tools/release-readiness.py` after reproducible archive and consumer tests and mechanical reference verification. The report binds checkout, version and evidence hashes but never grants beta authorization. Original donor archives are not supplied in that CI step. No independent review is implied.
