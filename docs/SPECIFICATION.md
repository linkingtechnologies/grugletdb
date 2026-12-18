# GrugletDB architecture — draft 0.1

Status: descriptive draft of the current PHP reference implementation; not yet a complete normative standard. "MUST" below describes required invariants for proposed interoperable implementations. All storage labels and binary magic values are independent of the public product name. See STORAGE_FORMAT.md and TRANSACTION_PROTOCOL.md.

## Layering

1. Application API: SQL statements, bound typed values, transactions and optional adapters. The default frontend is SQLite-compatible; the restricted MySQL-inspired frontend lowers to the same execution AST. StatementIR validates operation and binding metadata. SemanticProfile and FunctionRegistry expose native semantics and function metadata. Neither the IR nor alternate semantic profiles are a stable portable contract.
2. Relational layer: catalog, typed rows and secondary index entries map to an ordered byte-key/value space. Constraint evaluation and all related writes are atomic within a transaction.
3. Transaction layer: snapshot plus read/range dependencies and write overlay; optimistic validation at publication. Groups can combine compatible independent transactions.
4. Index layer: immutable sorted runs ordered newest first, bounded block indexes, Bloom filters, point/range access, compaction. LSM binary is the only engine.
5. Storage: immutable object identity and separately atomic publication (`ObjectStore`, `CommitStore`). Local FS, memory and object-storage profiles are distinct; filesystem support is conditional on actual semantics, not just file access.
6. Operations: integrity checks, snapshot roots, archives, offline copy/rekey and optional encryption.

## Required storage capabilities

`put(bytes)` returns a verified content ID only after the backend's required durability boundary; immutable objects MUST NOT change under the same ID. `get(id)` MUST verify content identity. `getRange` is full-object-verified by default; authenticated partial reads require trusted descriptor digest and exact range checks. `head()` observes the authoritative snapshot or empty state. `compareAndSwap(expected,next)` MUST atomically reject a stale expectation and MUST NOT publish a reference before all reachable new objects are durable. A transport timeout can leave an unknown publication outcome. Backends lacking these primitives are not eligible for shared writers. A backend MUST NOT garbage collect reachable objects from any protected snapshot; remote destructive GC is not supported.

## Profiles

| Profile | Status |
|---|---|
| Memory | Functional; not durable |
| Local FS | Experimentally tested on Linux and, with fewer guarantees, Windows; [requirements](TRANSACTION_PROTOCOL.md#what-a-local-store-requires-of-the-system) |
| S3 classic | Signed simulated HTTP; conditional writes; append-only |
| S3 coordinated v3 / queued v4 | Simulator-tested, optional fencing/queue/pins; no destructive GC |
| Encryption | Optional AES-256-GCM and HKDF/HMAC identities; legacy labels fixed |
| Independent implementation | Not yet qualified; independent fixtures test a bounded wire subset |

Each implementation must state its capabilities, version, runtime constraints and known failure semantics. A future implementation must not claim interoperability based solely on parsing blocks. It must preserve SQL catalog and constraint semantics, commit protocol, synchronization, encryption, recovery and all maintenance roots. The reference source plus historical ADRs remain authoritative where this draft is incomplete. See CONFORMANCE.md.

## Default local profile

`openSql`, the ADOdb driver and the CLI use `lsm-o1` for new databases: binary LSM runs with 256 KiB block packing, ordered secondary indexes under manifest version 4, local group commit with a bounded adaptive collection window, tiered compaction with an 8 MiB soft input budget, and collection of old history every 256 commits keeping 64 snapshots. Only the codec and manifest are persisted properties; batching, compaction and planning policies may change without changing the format. The other profiles remain for the experimental remote backends and for fixtures; they have no ordered indexes. The intended first Beta covers only this profile, on a local filesystem, with encryption experimental; see the [support boundary](SUPPORT_MATRIX.md#first-beta-boundary).

## Ordered secondary indexes

Legacy GRS1 secondary tuple keys support equality rather than SQL order. The default lsm-o1 profile persists O1 memcomparable keys under manifest version 4. Incompatible legacy/O1 readers are rejected; there is no automatic conversion or downgrade. Unique guards, atomic publication, snapshot and durability invariants remain in force. Planner sort elimination requires proof of ordering; otherwise retain the fallback. See [storage format](STORAGE_FORMAT.md) for the byte contract and known limitations and [conformance](CONFORMANCE.md) for executable tests. Independent writers are not qualified.
