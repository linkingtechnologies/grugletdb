# GrugletDB 0.1.0-alpha.36 — proposed public alpha

New since 0.1.0-alpha.35: the ADOdb driver has `GenIDBlock($name, $count, $startID = 1)`, which reserves consecutive sequence numbers in one commit for bulk loads.

GrugletDB is an experimental serverless relational database built through software archaeology. It embeds the engine into application processes and uses a storage abstraction instead of requiring a dedicated database server. PHP is the reference implementation; a Python port in `python/` reads and writes the same stores byte for byte. The longer-term architecture is intended to be language-independent.

The alpha is scoped to the local profile: native SQL (SQLite 3.40.1 semantics for the SQL used by the Camila PHP framework, see [SQL compatibility](SQL_COMPATIBILITY.md)), ADOdb integration, optimistic transactions, packed storage, local key envelopes, backup and restore, group commit, garbage collection. The S3, AWS KMS and NFS code in `src/Remote/` is experimental and loaded only on first use. Many single-row commits are slow; see [the cost of small commits](API.md). See the [changelog](../CHANGELOG.md).

**Experimental only. Use synthetic, disposable data.** PHP 8.3 and 8.4 on Linux and Windows, Python 3.10 to 3.14, and official ADOdb 5.22.12 have local test evidence; CI is not yet recorded (see the readiness gates). S3/MinIO and NFS/EFS real-service qualification, power loss, sustained endurance and independent security audit are open. SQL is a subset, not a SQLite clone. Authentic HEAD replay is possible even with encryption; never restore control in place. The recovery witness is not online rollback prevention. No production guarantee, supported beta or cloud certification.

Two archives are prepared: the complete Source Edition and a smaller PHP Edition. Verify the checksums through a trusted channel. See the [README](../README.md), [quickstart](QUICKSTART.md), [security policy](../SECURITY.md), [readiness gates](RELEASE_READINESS.md) and [third-party notices](../THIRD_PARTY_NOTICES.md). LGPL-3.0-only implementation with retained third-party terms.

**Draft, not a published release.** Owner approval, name review, private disclosure, secret/provenance review and trusted release distribution are outstanding.
