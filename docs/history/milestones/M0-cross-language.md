# M0.7 — Cross-language audit

Five archives checked using ZIP CRC validation and SHA-256. See reference/cross-language-manifest.json. Original archives remain external; no donor code incorporated.

## Decisions (provisional)
- rqlite/sql (MIT): preferred parser donor, recursive parser and scanner; 5/5 syntax probes accepted.
- Code School (MIT): historical PEG grammar; 2/5 probes accepted; retain as reference, not primary donor.
- JDBM3: Apache 2.0 headers verified in BTree.java and BTreeNode.java; candidate for index algorithms, not Java persistence or transaction protocol.
- BoltDB (MIT): snapshot and backup reference, tx.go WriteTo/CopyFile; mmap and single-writer design not portable directly.
- HC-tree: source tree license declares primary src files public domain; inspected hct_tree.c and hct_log.c headers disclaim copyright. Use docs/design.wiki and transaction map as algorithmic reference. Experimental; no execution or concurrency validation performed.
- Posql: historical SQL functions and semantics subject to differential tests; no eval or old text storage.
- YetiSQL: potential PHP storage primitives, not an accepted durability protocol.

## Storage decision gate
Do not combine independent WAL, copy-on-write and MVCC implementations mechanically. Prototype one coherent protocol: private writes, key/range read-set validation under a serialized commit lock, durable commit log and immutable snapshots. Initially local Linux filesystem only. Validate phantoms, uniqueness, write skew, atomic multi-key changes, truncated writes, fsync failures, recovery and consistent backup. Compare with SQLite WAL at equal durability. No production claim until measured.

## Limits
Five syntax probes only; no full parser suite, file-level licensing clearance or storage benchmark. Go and JS probes ran against original source/distribution. No porting yet.
