# GrugletDB 0.1.0-alpha.35 — proposed first public alpha

This alpha is scoped to the local profile. The S3 and AWS KMS code moved to `experimental/` in the Source Edition: it is no longer loaded by `src/GrugletDB.php` and is not part of the PHP Edition; the object-storage items below describe that separate research.

alpha.35 follows the semantics of SQLite 3.40.1 (not its file format) for the SQL used by the Camila PHP framework: views, `FILTER`, row values, `UPDATE OR …`, `sqlite_sequence`, `PRAGMA` metadata, text and composite primary keys and more; see [SQL compatibility](SQL_COMPATIBILITY.md). It also retries conflicting statements and `transaction()` callbacks, garbage-collects SQL databases automatically, and its ADOdb driver provides a data dictionary, `GenID()` and `SQLDate()`. Crash testing of the automatic collection has not been done. Many single-row commits are slow; see [the cost of small commits](API.md). See the [changelog](../CHANGELOG.md).

alpha.33 fixes a test that could not run on PHP 8.3 and makes local storage usable on Windows for development only (reduced durability, no group-commit batching, no key envelopes or GCM budget ledger). The local regression, including ADOdb 5.22.12, passes on PHP 8.3.31/Linux (WSL2). I/O fault injection, direct-commit crash tests, PHP 8.4/8.5, Composer and CI were not run for alpha.33. Other evidence below comes from alpha.32 or earlier.

GrugletDB is an experimental serverless relational database built through software archaeology. It embeds the engine into application processes and uses a storage abstraction instead of requiring a dedicated database server. PHP is the first reference implementation; the longer-term architecture is intended to be language-independent.

This prerelease candidate includes the current experimental implementation: native SQL and ADOdb integration, local and experimental object-storage persistence, optimistic transactions, packed storage, local key envelopes, backup/restore, experimental distributed group commit, recoverable garbage collection with online sweep, portable backup and an offline recovery witness. Original archaeology material and notices are retained.

**Experimental only. Use synthetic, disposable data.** PHP 8.4.24 and 8.3.31 on Linux and official ADOdb 5.22.12 have local test evidence; CI has checked the packages and a Composer install on PHP 8.3, 8.4 and 8.5, not yet the whole regression (see the readiness gates). S3/MinIO and NFS/EFS real-service qualification, power loss, sustained endurance and independent security audit are open. SQL is a subset, not a SQLite clone. Authentic HEAD replay is possible even with encryption; never restore control in place. The recovery witness is not online rollback prevention. No production guarantee, supported beta or cloud certification.

Two archives are prepared: the complete Source Edition and a smaller PHP Edition. Verify the checksums through a trusted channel. See the [README](../README.md), [quickstart](QUICKSTART.md), [security policy](../SECURITY.md), [readiness gates](RELEASE_READINESS.md) and [third-party notices](../THIRD_PARTY_NOTICES.md). LGPL-3.0-only implementation with retained third-party terms.

**Draft, not a published release.** Owner approval, name review, private disclosure, secret/provenance review and trusted release distribution are outstanding.
