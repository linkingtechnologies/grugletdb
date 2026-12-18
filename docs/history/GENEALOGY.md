# Technical genealogy

Solid arrows below denote actual recovered/adapted runtime fragments; dotted arrows denote test, design or interoperability contributions. The final architecture is original integration, not a fork of one database.

```mermaid
flowchart TD
  Posql --> SQL[SQL and ADOdb pagination]
  R[rqlite/sql] --> SQL
  SQLite --> SQL
  SQLite -. historical tests .-> QA[Independent validation]
  HC[HC-tree] -. historical tests / design .-> QA
  SlateDB --> Storage[Checkpoints / compaction / descriptors / packs / fencing]
  BoltDB -. design .-> Storage
  JDBM3 --> Storage
  S[simple-s3] --> AWS[SigV4 / credentials]
  ADOdb -. external API contract .-> API[Application integration]
  SQL --> G[GrugletDB]
  Storage --> G
  AWS --> G
  API --> G
  QA -. evidence .-> G
```

| Kind | Examples | Evidence |
|---|---|---|
| Verbatim and adapted PHP | Posql scalar functions, pagination; simple-s3 signature methods | M5, M7, M8, M7.1a provenance |
| Cross-language translation | rqlite Go lexer/parser; SQLite C type affinity and substring; SlateDB Rust methods; JDBM3 Java cache policy | M5, M6, M9b–e, M7.1 provenance |
| Recovered tests | SQLite Tcl cases, HC-tree conflict tests | M9a, M9c, M9c.2, M9e.2, M9f provenance |
| Architecture reference only | BoltDB, Flysystem, SlateDB additional files | Historical ADRs and preserved notices |
| External interoperability | ADOdb official 5.22.12; SQLite reference compiler | M8.1 and qualification reports |
| Original engineering | Immutable object model, OCC publication, typed GRS1/GDB3/GDP1 formats, group queue, remote maintenance, crypto envelopes | Source and ADRs |

The 37 original Posql method-definition lines counted in M5 and 2 executable pagination body lines counted in M8 use different counting units. Do not sum them into a percentage. Use the source-level evidence in CODE_PROVENANCE.md; cross-language ports have no defensible verbatim-line denominator.
