# Support matrix

This matrix describes the experimental PHP reference implementation and the evidence required for each claim. It is not a production or independent-runtime certification. A green run qualifies only the exact tested commit, platform and configuration.

## First Beta boundary

`0.1.0-beta.1` is intended, not released. It would cover the embedded PHP relational engine with PHP 8.3–8.5 on Linux x86-64 and on Windows x64: one machine, one GrugletDB version, a private directory on a local ext4 (Linux) or NTFS (Windows) volume, and databases in the default `lsm-o1` profile used through `openSql`, the ADOdb 5.22.12 driver or the CLI. It is conditional on [BETA-QA](RELEASE_CHECKLIST.md#beta-qa), **which has not been run**. Beta does not mean production-ready.

In the last column below, **Candidate** is part of the intended claim, **Experimental** is present without a claim and may change incompatibly, and **Outside** is not part of it. Regressions of experimental components stay in the release gates.

### Windows

Windows is in the boundary with less than Linux offers:

- **No guarantee across a power cut or a system crash.** PHP cannot flush a directory on Windows. The last acknowledged commits may be lost, and the state of the database afterwards has not been studied.
- The database folder takes its permissions from the folder around it, because PHP on Windows ignores the `0700` GrugletDB asks for: see [installing on Windows](QUICKSTART.md#on-windows).
- Tried on Windows Server (CI) and Windows 11, not on Windows 10.
- A database must not be in a synchronised or network folder. A program that holds its files open (antivirus, backup, indexer) delays a commit for up to about two seconds; after that the commit is refused with `StorageBusy` and nothing is published.
- No key files, key envelopes or GCM budget ledger: they rely on POSIX file permissions.
- No local group commit: concurrent writers publish one at a time, and no rate is claimed. See [writing many rows](QUICKSTART.md#writing-many-rows).
- I/O faults are injected on Linux only. Windows runs process kills, a full volume, a bounded soak and held files.

### Declared limits

The Beta would state that it:

- has had no independent security, cryptographic or provenance review;
- has never been tested with a real power cut, and has no measured RPO or RTO;
- treats encryption as experimental;
- promises no automatic migration and no format compatibility with later versions;
- is unsigned: checksums detect corruption, not origin;
- has no capacity or latency promise.

Failpoints, `SIGKILL` and injected I/O errors are software tests: the kernel and its page cache keep running, so none of them stands for a power cut.

## Capabilities

| Capability | Current scope | Boundary | First Beta |
|---|---|---|---|
| PHP runtime | 8.3, 8.4 and 8.5 Linux and Windows CI | Windows has [fewer guarantees](#windows); no physical durability claim anywhere | Candidate on Linux x86-64 and Windows x64 |
| Local store | Functional, concurrency, fault-injection and process-kill tests | Target persistent filesystems and physical power loss not qualified; most kill and I/O-fault tests use `lsm-packed`, not the default `lsm-o1` | Candidate |
| Memory store | Functional SQL/storage tests | Non-durable | Outside |
| Native SQL | SQLite-compatible subset, pinned SQLite 3.40.1 comparisons | Not complete SQLite syntax or SQLite file compatibility | Candidate, declared subset only |
| Application integration | Native PHP, official ADOdb 5.22.12, Camila Framework workload evidence | Not certification of all applications; web server SAPIs other than the PHP built-in server not tested | Candidate: ADOdb driver |
| Native key-value API | `openDatabase` and its profiles | Lower level than SQL; no separate compatibility promise | Outside |
| Ordered secondary indexes | Default lsm-o1, bounded range/order and covering paths | Native collation restrictions; fallback when ordering cannot be proven | Candidate |
| Packed binary storage | Immutable binary LSM runs with 256 KiB block packing | Other write profiles serve fixtures and the experimental backends | Candidate (`lsm-o1`) |
| Binary manifests | Legacy v1–v3 fixtures and default O1 v4 | No automatic conversion, downgrade or independent writer guarantee | Candidate for v4; v1–v3 outside |
| Planner statistics | Default lsm-o1 samples indexes while planning; explicit `ANALYZE table` | No histograms, no join ordering, no promise of the best plan | Candidate, no performance promise |
| Transactions | OCC, savepoints, group commit, conflict and recovery tests | Cross-runtime concurrent writers not qualified | Candidate |
| Write batching and compaction | Default lsm-o1: local group commit with a bounded adaptive collection window, byte-aware compaction with an 8 MiB soft input budget | Policies, not persisted format; not on Windows | Candidate |
| Backup and maintenance | Local snapshot, integrity, restore, GC and compaction regressions | Target-volume recovery and RPO/RTO open | Candidate |
| Encryption | Local AES-256-GCM and key-management tests | Independent crypto/security review open | Experimental |
| Distribution | Reproducible source and PHP archives; Composer consumer tests | Publication and trusted signing require separate approval | Candidate archives; Packagist separate |
| Scale and performance | Bounded tests and matched benchmark campaigns, including [storage profiles against SQLite](../benchmarks/profiles_results.md) | No universal capacity or latency promise | Outside |
| Alternate frontend | mysql-subset, shared native semantics | Not MySQL compatibility; no PostgreSQL frontend | Experimental |
| Distributed storage | Experimental code in `src/Remote/`, simulator/loopback evidence only | Real NFS/EFS, S3 and multi-host qualification open | Experimental |
| Independent runtime and interoperability | Shared adapter protocol, independent binary fixtures, Python port in `python/` (same files, SQL, encryption, compaction, GC) with cross tests against PHP | No independent security or interoperability certification; the Python port is not a Composer/PHP-Edition artifact | Experimental |

The ADOdb driver stores plaintext unless encryption is configured explicitly.

For SQL exclusions, see [SQL compatibility](SQL_COMPATIBILITY.md) and [API](API.md). For filesystem assumptions and unsupported platforms, see [local qualification](LOCAL_QUALIFICATION.md). For security and lifecycle limitations, see [threat model](THREAT_MODEL.md). For the evidence behind each component, see [release readiness](RELEASE_READINESS.md). For the path to a separate implementation, see [implementation contract](IMPLEMENTATION_CONTRACT.md).
