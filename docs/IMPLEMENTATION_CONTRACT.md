# Implementation contract

The PHP reference implementation is the behavioral reference for the current experimental product. This document identifies the portable contract and its gaps; it is not a declaration of independent implementation compatibility. A new runtime may choose its own internal representation and implementation language.

## Portable obligations

| Layer | Required behavior | Reference |
|---|---|---|
| Object storage | Immutable content identity, verified reads, atomic compare-and-swap publication; durable objects before publication on a durable profile | [Specification](SPECIFICATION.md), [storage format](STORAGE_FORMAT.md) |
| Binary encoding | Exact byte order, tags, lengths, signed integers, binary64, manifest admission, content identifiers and cryptographic labels | [Storage format](STORAGE_FORMAT.md) |
| Ordered indexes | Preserve byte ordering and equality of normalized values within the defined codec domain; reject incompatible manifest epochs | [Storage format](STORAGE_FORMAT.md) |
| Transactions | Snapshot and own-write visibility, point and range validation, atomic constraint/index updates, conservative rollback dependencies, publication conflict and unknown-outcome handling | [Transaction protocol](TRANSACTION_PROTOCOL.md) |
| Relational execution | Typed values, binding, NULL semantics, affinity, comparison, collation, constraints, result labels and statement atomicity within the declared SQL subset | [SQL compatibility](SQL_COMPATIBILITY.md) |
| Maintenance | Preserve protected roots; never reclaim reachable data; reject incompatible or corrupt data; compaction must not resurrect tombstones | [Operations](OPERATIONS.md), [transaction protocol](TRANSACTION_PROTOCOL.md) |

Use fixed-width integer and byte operations rather than host-language floating-point coercion for identifiers and exact ordering. Treat physical markers, cryptographic domain separators and object naming as compatibility constants, not cosmetic labels. Never silently reinterpret unsupported versions or treat corrupt/missing metadata as an empty database.

The default local O1 profile enables group publication, adaptive collection and an 8 MiB soft compaction input budget. It also chooses between indexes by counting a bounded sample of each while it plans; nothing is stored. These policies do not change the persisted codec or transaction durability obligations, and a new runtime is not required to make the same choices: only the rows returned are part of the contract.

## Frontends and semantic boundary

The SQLite-compatible frontend is the default. The optional mysql-subset frontend accepts selected alternate syntax with the same native semantics, not MySQL semantics. The internal execution AST and StatementIR wrapper are reference implementation details, not a standardized interchange format. SemanticProfile and FunctionRegistry describe the existing native behavior; no interchangeable vendor semantic profile is qualified. A new implementation may use a different parser and IR if externally observable behavior conforms.

## Independent implementation admission

1. Declare runtime version, target platform, storage profile, SQL subset, unsupported features and fault model.
2. Implement and verify deterministic wire primitives against the independent fixtures in spec/conformance.
3. Admit the batch and streaming JSON adapter using the documented protocol and typed oracle in tests/conformance.
4. Run the shared SQL corpus, pinned SQLite comparison, SQLLogicTest and transaction suites. Preserve exact outcomes, including rejected statements and result types.
5. Qualify persisted snapshots and mutations separately, then recovery, locking, concurrent histories, backup and maintenance. Until cross-runtime writer qualification is complete, use separate databases and do not share writable stores.
6. Retain commit-bound reports, fixture identities and negative-control evidence. Missing or incomplete tests are not passes.

The executable entry points and adapter contract are described in [conformance](CONFORMANCE.md) and, in the Source Edition, tests/conformance/README.md. The pinned SQLite oracle is 3.40.1.

## First Beta

The intended first Beta covers the PHP reference implementation only, within the [support boundary](SUPPORT_MATRIX.md#first-beta-boundary). The obligations above describe the product; they are not a Beta promise of format stability or of interoperability with another runtime, which remain experimental.

## Boundaries still to standardize

The full relational catalog grammar and expression representation, all checkpoint/archive/envelope records, exact cross-runtime locks and queue ownership, migration paths, and independent recovery/interoperability are not fully standardized. The existing byte-level fixtures cover a bounded subset, not the complete format. Do not freeze these gaps by inferring behavior from a single successful fixture or by translating implementation classes mechanically. Resolve ambiguities with source review, independent fixtures and explicit compatibility decisions. What a local store [requires of the operating system](TRANSACTION_PROTOCOL.md#what-a-local-store-requires-of-the-system) is listed with the transaction protocol.

See [support matrix](SUPPORT_MATRIX.md) for current claims and [release readiness](RELEASE_READINESS.md) for external qualification and release gates. Historical development decisions are separate from the current product contract.
