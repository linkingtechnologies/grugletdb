# Release checklist — 0.1.0-alpha.37 candidate

Re-evaluate against the exact release commit. A pass is not an approval of a subsequent tree.

## Local software qualification

- [ ] Core regression green on PHP 8.3, 8.4 and 8.5, including SQL, storage, encryption, crash, concurrency, backup, GC, scale and frontend tests.
- [ ] Shared SQL and application conformance green; official ADOdb tests pass.
- [ ] Python workflow green (`python.yml`: static checks, cross tests on Linux and Windows, the Python engine in `sql-conformance.yml`).
- [ ] Reproducible source/PHP archives, checksums, Composer path/ZIP installation and consumer smoke tests.
- [ ] Mechanical provenance and license verification; full manifest integrity.
- [ ] Comparable performance evidence with correctness and durability retained.

## Public experimental alpha approval

- [ ] Owner review of source, notices, historical evidence, secrets and privacy.
- [ ] Name and trademark clearance; private disclosure channel tested.
- [ ] Trusted distribution and signing approach approved.
- [ ] Explicit owner authorization for tag, release and optional Packagist submission.

## BETA-QA

For the [first Beta boundary](SUPPORT_MATRIX.md#first-beta-boundary). Note the commit and environment with each result; a skipped or inconclusive run is not a pass. Use synthetic data.

- [ ] `tools/test-storage.sh` runs in CI.
- [ ] Process-kill and I/O-error tests on `lsm-o1` with secondary indexes, covering commit, group commit, compaction, automatic collection, backup and restore: no acknowledged commit lost, no partial transaction, integrity check passes.
- [ ] A 24-hour soak on `lsm-o1` (`tests/storage/soak.py --engine lsm-o1`) on an ext4 filesystem, and one on NTFS.
- [ ] On Windows, the ADOdb driver under nginx or Apache with PHP FastCGI: concurrent requests, then an integrity check.
- [ ] A restore from a full and an incremental backup, actually performed and verified.
- [ ] CI green on the release commit, including the local software qualification above.

## Beta approval

- [ ] Explicit owner approval of the release, with the [declared limits](SUPPORT_MATRIX.md#declared-limits) in its notes. If it is published, review the source for secrets and enable private vulnerability reporting first.

## Before a production claim

Not required for the first Beta.

- [ ] Physical durability with the [power-loss protocol](POWER_LOSS_TEST.md) and real power interruption; measured RPO/RTO.
- [ ] Longer endurance (up to 72 h) with a growing dataset, coverage-guided fuzzing and stated resource bounds.
- [ ] Independent security/crypto and provenance review; signing, name and trademark clearance; protected witness/archive custody.
- [ ] Defined migration and interoperability boundaries; independently qualified writers if claimed.
- [ ] Real-service NFS/EFS and S3/MinIO/KMS/STS qualification if claimed, including independent clients, partition/reclaim, service faults, policy isolation, conditional DELETE, generation lifecycle, cleanup under contention and recovery. Consult experimental guides.
- [ ] Explicit production approval.

See [release readiness](RELEASE_READINESS.md). Distributed storage and independent writers are excluded from the local candidate. O1 with block packing is the default. The local candidate gate never authorizes publication.
