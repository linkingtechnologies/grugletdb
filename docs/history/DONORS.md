# Donor and research catalogue

This catalogue covers the acquired archives, not an assertion that all code was imported. Revisions/hashes are acquisition identifiers from the manifests, not authenticated signed upstream releases. Dates are source/release dates only where established by the archived evidence. For exact paths and notices see CODE_PROVENANCE.md, THIRD_PARTY_NOTICES.md, licenses/ and reference/*-provenance.json.

| Project / archive | License evidence or treatment | Role |
|---|---|---|
| Posql (`Posql-master.zip`, Polygon Planet, 2010 header) | MIT option elected | Actual PHP recovery/adaptations, scalar functions and pagination |
| SQLite (`sqlite-src-3400100.zip`, 3.40.1) | Public domain, selected files with disclaimers | Affinity/substring, one-row planner and ANALYZE prefix-statistics adaptations, original tests, independent oracle |
| rqlite/sql (`sql-master.zip`, Ben Johnson) | MIT | Selective lexer/parser translation Go to PHP |
| SlateDB (`slatedb-main.zip`, Chris Riccomini notice 2024) | Apache-2.0 | Selective Rust adaptations: checkpoints, size-tiered compaction and bounded consolidation, metadata, block offsets/ranges, fencing and limits; additional design references |
| simple-s3 (`simple-s3-main.zip`, Matthieu Napoli notice 2022) | MIT | Actual SigV4 and credential-method recovery, extended to STS/KMS |
| HC-tree (`hctree.zip`) | Public-domain notices in selected test files | Historical conflict tests adapted, design research only for engine |
| BoltDB (`bolt-master.zip`, Ben Johnson notice 2013) | MIT | Batching/snapshot design references, preserved source, no direct port |
| JDBM3 (`JDBM3-master.zip`) | Apache-2.0 source header, archive license and project POM | Selective MRU/LRU cache-policy adaptation; historical cache-bound test; page/B-tree design research |
| ADOdb (`ADOdb-5.22.12.zip`, John Lim and maintainers) | BSD-3-Clause OR LGPL-2.1-or-later | External optional dependency, API compatibility, not bundled |
| ADOdb Lite (`adodb_lite1.42.zip`) | LGPL 2.1 documentation, individual drivers differ | Research only |
| Gladius (`gladius-0.8.1.zip`) | GPLv2-only as observed, no later-version permission established | Excluded from combined GPLv3 runtime |
| YetiSQL (`YetiSQL-main.zip`) | MIT | PHP storage study; no port |
| LDBA (`ldba-php-master.zip`) | MIT | Study, no port |
| Code School sqlite-parser (`sqlite-parser-master.zip`) | MIT observed | Grammar research, no port |
| Flysystem (`flysystem-3.x.zip`) | MIT | Storage abstraction reference, no port/dependency |
| Flatbase (`flatbase-master.zip`) | Research only; no incorporation or release clearance asserted | Persistence research |

Original archives not included wholesale. The `reference/manifest.json`, `cross-language-manifest.json`, `storage-manifest.json` and `m81-provenance.json` identify all 16 acquired archive entries; individual preserved-source manifests cover actual recovery. Source authors' notices remain authoritative; incomplete metadata is not invented.
