# GrugletDB

**A serverless embedded SQL database for PHP, with SQLite semantics.**

It began as a software-archaeology experiment; the recovered code is documented in [CODE_PROVENANCE.md](CODE_PROVENANCE.md).

*Preserving the past. Engineering the future.*

GrugletDB is an experimental embedded relational database. Applications execute SQL and transactions directly against files in a private local directory, without a dedicated database server. PHP is the reference implementation; the long-term goal is a language-independent architecture and persistent format.

![Status: Alpha](https://img.shields.io/badge/status-alpha-yellow) [![License: LGPL-3.0-only](https://img.shields.io/badge/license-LGPL--3.0--only-blue)](LICENSE) ![PHP 8.3–8.5](https://img.shields.io/badge/PHP-8.3%E2%80%938.5-777BB4) ![Architecture: Serverless](https://img.shields.io/badge/architecture-serverless-blue) ![Storage: Filesystem](https://img.shields.io/badge/storage-filesystem-blue) ![Software archaeology](https://img.shields.io/badge/software-archaeology-purple)

## Features

- Embedded SQL with typed values, prepared statements, constraints, joins, aggregates and CTEs.
- Immutable binary LSM runs, snapshots, optimistic transactions, compaction, backup and integrity checks.
- Three SQL frontends over one engine: native (SQLite semantics), an optional [SQL-92 entry dialect](docs/API.md#sql-92-entry-syntax-subset) (`Sql92Dialect`: `START TRANSACTION`, `RIGHT|FULL JOIN`, `NATURAL JOIN`, `CORRESPONDING`, quantified comparisons, updatable views) and a restricted MySQL-inspired one.
- [Time travel](docs/API.md#time-travel-reading-a-past-snapshot): `SELECT ... FROM t FOR SYSTEM_TIME AS OF TIMESTAMP|SNAPSHOT|CHECKPOINT '...'` reads an earlier commit; `history` lists the commits.
- [Export, import and salvage](docs/EXPORT_AND_SALVAGE.md): CSV export and import, and a salvage tool that recovers rows from a damaged store.
- Optional [incremental CSV journal](docs/JOURNAL.md): a readable, replayable log of every commit (best effort, not a backup).
- O1 ordered secondary indexes with block packing, including eligible ranges, sort elimination and covering access.
- Separate frontend, relational, transaction, index and storage layers.
- Shared SQL conformance and independent binary fixtures.
- Preserved historical source fragments, attribution and licenses.

## Quickstart

Use 64-bit Linux, PHP 8.3–8.5 and a trusted private local directory with appropriate locking, atomic rename and fsync semantics. Windows works too, without any guarantee across a power cut; it is part of the intended first Beta with [its own limits](docs/SUPPORT_MATRIX.md#windows). OpenSSL is required for encryption; SimpleXML is needed for ADOdb XML schema loading.

Extract the PHP or Source Edition outside a web root, then run:

```sh
php -n examples/quickstart.php
```

```php
<?php
require_once '/path/to/grugletdb/src/GrugletDB.php';

// Fresh path under an existing private parent; synthetic data only.
$db = GrugletDB\openSql(new GrugletDB\LocalStore('/private/demo-db'));
$db->execute('CREATE TABLE customers(id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
$db->execute('INSERT INTO customers VALUES(?, ?)', [1, 'Customer 1']);
print_r($db->query('SELECT * FROM customers')->rows);
```

See the [quickstart](docs/QUICKSTART.md) for native API, CLI and official ADOdb integration. The alpha is installed from Packagist with `composer require linkingtechnologies/grugletdb:0.1.0-alpha.37`; other installation methods and reproducible archives are covered in the [distribution guide](docs/DISTRIBUTION.md).

## Architecture and compatibility

| Layer | Responsibility |
|---|---|
| SQL frontend | SQLite-compatible subset; optional SQL-92 entry syntax and MySQL-inspired syntax, both with native semantics |
| Relational execution | Catalog, typed rows, constraints and indexes |
| Transactions | Snapshot visibility, optimistic conflict validation and atomic publication |
| Index and storage | Immutable sorted runs, verified objects and local publication |
| Operations | Integrity, checkpoints, backups, compaction, GC and optional encryption |

See the [implementation contract](docs/IMPLEMENTATION_CONTRACT.md), [storage format](docs/STORAGE_FORMAT.md) and [conformance guide](docs/CONFORMANCE.md).

`src/` holds the PHP implementation, which is the reference. A Python port lives in `python/` (`python/grugletdb`, see `python/README.md` in the source distribution): it reads and writes the same stores byte for byte and ports the PHP features: SQL and its dialects, time travel, encryption and key envelopes, compaction and GC, backup and restore, export/salvage, the CSV journal, group commit, the S3 client and AWS KMS/STS (checked against emulated servers, not AWS), and a `grugletdb-py` command line. It is installed separately and is not part of the Composer package. The cross tests in `spec/conformance/` check it against PHP.

GrugletDB is not SQLite file-compatible or a complete SQL implementation. Foreign keys are always enforced; window functions, triggers and TEMP objects are unsupported. The alternate frontend is not MySQL compatibility. O1 with block packing is the default SQL profile. No automatic migration is provided.

## Supported scope and safety

Use disposable synthetic data only. No production, security, cloud or cross-runtime certification.

The current release candidate targets one machine and a private local filesystem. Memory is non-durable; local Linux behavior is tested, but physical power loss and target filesystem endurance are not qualified. Optional AES-256-GCM has not received independent security review. Remote storage (S3, AWS KMS, NFS) is experimental code in `src/Remote/`, loaded only on demand. The narrower [boundary of the intended first Beta](docs/SUPPORT_MATRIX.md#first-beta-boundary) is defined, not released.

Transaction callbacks must not perform non-repeatable external side effects. Reconcile unknown commit outcomes before replaying. **Never restore mutable HEAD in place.** The library is not a sandbox and has no SQL permission system. Read the [support matrix](docs/SUPPORT_MATRIX.md), [transaction protocol](docs/TRANSACTION_PROTOCOL.md), [operations guide](docs/OPERATIONS.md) and [security policy](SECURITY.md).

## Software archaeology

The project recovers selected code, algorithms, test vectors and ideas from historical open-source systems. Original fragments and licenses are preserved separately from the active implementation.

Explore the [archaeology](docs/history/ARCHAEOLOGY.md), [genealogy](docs/history/GENEALOGY.md), [donor register](docs/history/DONORS.md) and [code provenance](CODE_PROVENANCE.md).

## Documentation

| Topic | Guide |
|---|---|
| Getting started | [Quickstart](docs/QUICKSTART.md), [PHP API](docs/API.md) (including SQL-92 entry syntax and time travel) |
| SQL and integrations | [SQL compatibility](docs/SQL_COMPATIBILITY.md) |
| Data safety | [Operations](docs/OPERATIONS.md), [export, import and salvage](docs/EXPORT_AND_SALVAGE.md), [CSV journal](docs/JOURNAL.md) |
| Architecture and portability | [Specification](docs/SPECIFICATION.md), [implementation contract](docs/IMPLEMENTATION_CONTRACT.md) |
| Format and qualification | [Storage format](docs/STORAGE_FORMAT.md), [conformance](docs/CONFORMANCE.md), [support matrix](docs/SUPPORT_MATRIX.md) |
| Administration | [Operations](docs/OPERATIONS.md), [threat model](docs/THREAT_MODEL.md) |
| All documentation | [Documentation index](docs/README.md), [changelog](CHANGELOG.md) |

## Development

[![Core](https://github.com/linkingtechnologies/grugletdb/actions/workflows/core-qualification.yml/badge.svg?branch=main)](https://github.com/linkingtechnologies/grugletdb/actions/workflows/core-qualification.yml)
[![Distribution](https://github.com/linkingtechnologies/grugletdb/actions/workflows/distribution.yml/badge.svg?branch=main)](https://github.com/linkingtechnologies/grugletdb/actions/workflows/distribution.yml)
[![SQL](https://github.com/linkingtechnologies/grugletdb/actions/workflows/sql-conformance.yml/badge.svg?branch=main)](https://github.com/linkingtechnologies/grugletdb/actions/workflows/sql-conformance.yml)
[![Application](https://github.com/linkingtechnologies/grugletdb/actions/workflows/application-conformance.yml/badge.svg?branch=main)](https://github.com/linkingtechnologies/grugletdb/actions/workflows/application-conformance.yml)
[![Storage](https://github.com/linkingtechnologies/grugletdb/actions/workflows/storage-performance.yml/badge.svg?branch=main)](https://github.com/linkingtechnologies/grugletdb/actions/workflows/storage-performance.yml)
[![Camila Framework](https://github.com/linkingtechnologies/grugletdb/actions/workflows/camila-performance.yml/badge.svg?branch=main)](https://github.com/linkingtechnologies/grugletdb/actions/workflows/camila-performance.yml)

The Source Edition contains tests, benchmarks, tooling and CI. The PHP Edition excludes developer tooling; it still ships the experimental `src/Remote/` classes. Both retain applicable provenance and notices; see [distribution](docs/DISTRIBUTION.md).

From a disposable Source Edition checkout:

```sh
python3 tools/check-baseline.py
php -n spec/conformance/check.php
sh tools/test-core.sh /path/to/ADOdb-5.22.12/adodb.inc.php
python3 tools/verify-reference.py
```

The ADOdb path is optional for base regression. Qualification includes core, distribution, SQL, application and matched storage and Camila Framework performance suites. CI evidence is commit-specific; benchmarks do not establish superiority to SQLite. See [release readiness](docs/RELEASE_READINESS.md).

## License and contributing

Original GrugletDB implementation: LGPL-3.0-only. See [LICENSE](LICENSE), [COPYING](COPYING), [third-party notices](THIRD_PARTY_NOTICES.md) and [code provenance](CODE_PROVENANCE.md). Retained donor code keeps its applicable terms. Contributions must preserve provenance and include reproducible tests; see [CONTRIBUTING.md](CONTRIBUTING.md). Use only synthetic shared data and never publish personal contact details or authentication secrets. Report vulnerabilities privately as described in [SECURITY.md](SECURITY.md).
