# Transaction protocol — draft 0.1

Describes the current reference behavior; not a formal proof or fully specified cross-language wire protocol. See `src/Database.php`, `Storage.php`, `GroupCommit.php`, `S3Store.php`, `DistributedControl.php`, `DistributedQueue.php` and ADRs 024–027.

## Snapshot and validation

- Begin captures authoritative HEAD and reads an immutable snapshot. Local maintenance leases protect objects; optional S3 automatic reader pins are available with queued storage. Reads see own write overlay. Record point reads, including absent keys; writes also register the prior value. Range dependencies are half-open `lo,hi)` with null unbounded; full scans conservatively invalidate on changed HEAD.
- On commit with writes, serialize publication (local commit lock or remote CAS). If HEAD changed, compare all recorded point reads and range contents to current visible state; unchanged relevant immutable runs can short-circuit exact range comparison. Full-scan dependency rejects changed snapshot. A failed validation raises conflict, never silently retries application logic.
- Prepare immutable runs and durable objects; build manifest with current parent and transaction ID. Publish HEAD atomically only after object durability. Local file fsync, atomic rename and directory fsync are part of the durability contract. Local GC takes exclusive maintenance lock; cooperative readers/writers/backup hold shared leases.
- Read-only transaction closes on its snapshot without publishing. Savepoints and failed statements undo writes; conservatively retain dependency reads. All SQL constraints and index updates must be in the same transaction. Compaction must not resurrect old data; preserve tombstones unless merging through the oldest run; rebase only with validated suffix.

## Local recovery barrier

A successful rename is not a durable publication until the directory barrier succeeds. Local GC, while holding the exclusive maintenance lease, obtains the commit lock, reads HEAD, synchronizes its directory (including CHECKPOINTS namespace changes), and establishes the initialization marker if needed, before validating roots and unlinking anything. A failed barrier aborts GC before deletion. Local `committed()` uses the same barrier; an unsuccessful barrier returns null rather than a positive/negative result from a merely visible HEAD. This does not certify that historical data are intact: run `integrity_check`, and investigate real device errors. Normal snapshot reads do not force a new fsync. First initialization synchronizes canonical directory ancestors on the same filesystem before publishing STORAGE_MODE; existing mountpoints are assumed independently provisioned. Durability-disabled test stores do not acquire a durability guarantee from this method. No persistent format change.

## Local group commit

Cooperative process-local filesystem queue, no daemon. Freeze bounded requests, validate in order including already accepted group writes, commit one manifest carrying accepted transaction IDs. Durable directory barrier before HEAD, then notify clients. Request ownership uses locks; notifications are not the durable commit record. The leader publishes each result and then removes its request, both while it holds the queue gate. A requester whose request is gone removes its result without the gate; a request still queued is removed only under the gate. A leader that finds an answered request removes it unprocessed, and collection removes abandoned queue files. A read made on the very head a group extends needs no second lookup. Foreign-language writers must implement the exact ownership and locking protocol before sharing the database. The Python port (`python/grugletdb/storage/groupcommit.py`) implements it and shares the queue with PHP, in both directions (`spec/conformance/group_cross.py`). Do not mix other independent runtime versions without compatibility qualification.

## What a local store requires of the system

What the PHP reference relies on, for anyone who reimplements or shares a local database. It is a list of requirements, not a layer in the code.

### Locks

Locks cover a whole file, can be shared or exclusive, can wait or fail at once, and end with the process that holds them.

| File | Held |
|---|---|
| `commit.lock` | shared to read HEAD, exclusive to publish |
| `maintenance.lock` | shared by every reader, writer and backup while it needs its snapshot; exclusive, without waiting, by garbage collection |
| `compaction.lock` | exclusive, without waiting |
| `group.lock` | exclusive, without waiting: the gate of the local group queue |
| `key-XX.lock` | exclusive: optional application key locks |
| `group/request-…` | exclusively by its owner while it waits for the result |

On Linux the reference takes `flock(2)` locks. **`fcntl` record locks do not exclude them** (in Python, use `fcntl.flock`, not `fcntl.lockf`). On Windows its locks cover every byte range of the file and are mandatory.

### Files and publication

- Only regular files and directories. A symbolic link, junction or any other type in their place is refused.
- A new file is created exclusively under a random temporary name, written in full, synced, then renamed to its final name. A rename within one directory must replace the target in one step, so that a reader sees the old content or the new, never part of either. Objects, `HEAD`, `CHECKPOINTS`, `STORAGE_MODE` and `INITIALIZED` are published this way.
- Order of a durable commit: each object file synced; the `objects` directory synced; the new `HEAD` synced and renamed; the database directory synced; only then is the commit acknowledged. First initialization also syncs the ancestor directories on the same filesystem.
- A read of `HEAD` must see the latest completed rename of any process, never cached metadata or content.
- A failed rename leaves the outcome unknown, unless the implementation can show that it did not happen. The reference claims this only on Windows, where it finds the temporary file still in place.

### Where Linux and Windows differ

| | Linux | Windows |
|---|---|---|
| Directory sync | `fsync` on the directory | not available from PHP: no guarantee across a power cut or system crash |
| A file that another program holds open | can be replaced and deleted | replacing, deleting or reading it may be refused: the reference tries again for about two seconds, then fails having published nothing; collection leaves the file |
| Group queue | used | cannot be used, because a leader cannot read a request its owner holds locked: each writer publishes alone under `commit.lock` |
| Key files, key envelopes, GCM budget ledger | need owner-only POSIX permissions | refused |

Network and synchronised folders are not qualified on either; see the [support matrix](SUPPORT_MATRIX.md).

## Remote storage

Classic S3 uses conditional creation of immutable objects and If-Match HEAD. Never rely on cached mutable HEAD; an observed ETag is only valid for the exact expected state. Coordinated S3 uses one control record with `format` (`grugletdb-control-v1` or `grugletdb-control-v2`), random revision token, `head`, epoch, owner, checkpoint pins; v4 adds queue, receipts and readers. Atomic CAS changes revision and fences old writers; epoch monotonically increases on acquisition/revocation. v4 requests are immutable objects with snapshot, read/range dependencies and writes; queue and receipt IDs use `t:<32-hex token>`. A group publishes HEAD and receipts in one CAS. Capacity: 64 pending, 128 pending+receipts, 2 MiB pending payload, 64 reader pins, 128 checkpoints, 64 KiB control record. Exact validation in DistributedQueue.php. Explicit revocation or opt-in observed-revision recovery, not automatic time-expiring reader pins. A slow owner can be fenced; stale owner may upload orphan objects but cannot publish. Remote GC remains append-only; offline copy/rebuild requires coordinated maintenance and a distinct prefix.

## Error and recovery contract

A conflict requires a new snapshot and rerun of application logic. An ambiguous publication raises UnknownCommit (or UnknownBatchCommit with IDs); preserve the ID and reconcile against receipts and retained confirmed history. `committed()` may return true/false/null; false is not proof against in-flight publication. Registered remote queue requests may commit after client death. A missing initialized HEAD is corruption, not an empty database. Backup/restore validates authoritative bytes and domain; old transaction history can be unavailable after retention or snapshot rebuild. Time-based restore is snapshot-based, not exact external commit timestamp. No claim of exactly-once delivery. Power-loss tests and real cloud validation remain open.

## Experimental remote v6

`GrugletDB-s3-v6` uses `grugletdb-control-v3`, the queued control-v2 fields plus `writers` (map of `w:<32 lowercase hex>` to true, max 32) and `gc_barrier` (null or exact owner token). A held barrier requires no writers/readers/queue/receipts. All admission and barrier transitions are conditional updates of HEAD, with a fresh revision. No automatic revocation, destructive GC or implicit migration. This does not change older protocol identifiers or data-object encodings. See [remote admission (`docs/remote/REMOTE_ADMISSION.md`, Source Edition) for limitations.

## Experimental remote v7

A reviewed mark plan is recomputed under an exclusive drained barrier. CAS atomically creates deletion intent and permanently retires the target IDs before any DELETE. Every new writer is admitted and may not recreate a retired key or publish a manifest referencing it. A delayed DELETE cannot delete a recreated live key under the cooperative protocol because reuse is forbidden. `finish` confirms all targets absent before clearing intent, and `release` is separate. All confirmed history is retained; no online sweep concurrent with active transactions or safe automatic reclamation of abandoned pins. Bounded experimental design only. Superseded by the v9 protocol (`docs/remote/REMOTE_GC_V9.md`).


## Experimental remote v8

Same exclusive barrier and mark protocol as v7. Rather than accumulating retired IDs, prepare advances `object_generation` in the same CAS that publishes the exact intent. Admitted writers cannot upload with a previous generation. New object keys therefore cannot alias a delayed DELETE target, provided the control high-water mark is never rolled back and no client bypasses the protocol. Sweep/finish/release remain explicit and serialized by the intent; no nonblocking online sweep. All confirmed history is retained. See `docs/remote/REMOTE_GC_V9.md`.

## Acknowledgement cleanup

No storage-format change. Automatic terminal receipt cleanup for admitted writers runs after the outer writer scope has finished. The store remembers exact observed receipt tuples in process-local memory, at most 128 entries, never retries the transaction and never scans for receipts to discard. CAS cleanup re-reads HEAD, checks receipt identity and waits for an unowned control record; uncertain cleanup outside a writer scope is reconciled by a fresh read before another exact conditional removal. Absence is not a statement about the commit result. Reader/writer release remains limited to the caller's own token. See receipt cleanup (`docs/remote/RECEIPT_CLEANUP.md`, Source Edition).

## Cooperative control contention reduction

Known-closed automatic reader and non-poisoned writer tokens may be released in the same CAS outside the writer scope. No owner fence may be held. Exact same-process evidence only; ambiguous admission or publication is not a closed writer. Optional reader admission limit applies only to cooperating automatic transaction pins. Receipt handling and persistent formats are unchanged. See `docs/remote/CONTROL_CONTENTION.md`.

## Adaptive group scheduling

Collection and preferred-caller selection are local hints only. Conditional election is based on a fresh observation, exact ETag and checked admission; subsequent fence and publication validations are unchanged. No timing-based revocation or persisted leader identity. See adaptive group commit (`docs/remote/ADAPTIVE_GROUP_COMMIT.md`, Source Edition).
