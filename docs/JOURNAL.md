# Incremental CSV journal

An optional, opt-in, human-readable log of every committed transaction: one line per commit, one record per changed row, the schema changes as SQL. It is meant for audit, off-site incremental copies and point-in-time rebuilds with `journal-replay`. PHP (`src/Journal.php`, `JournalTools.php`) and Python (`grugletdb.journal`, `journaltools`) write byte-identical journals and read each other's.

It is a best-effort stream, **not** part of the durability protocol and **not a replacement for backups**. See [Guarantees](#guarantees-and-non-guarantees).

## Enabling

```php
$db = GrugletDB\openSql('/data/db', journal: '/audit/db-journal');                  // PHP: trailing options
$db = GrugletDB\openDatabase(..., journal: '/audit/db-journal', journalSync: true); // fsync every record
```

```python
db = open_database('/data/db', journal='/audit/db-journal', journal_sync=False)
```

- Off by default. When off, the journal code is not even loaded: the only cost is one `null` check after a commit.
- The journal directory must be **outside** the store directory (inside is rejected) and is created private (0700 where the platform has modes).
- `journal_sync` / `journalSync` fsyncs the record files before each commit marker line and the marker line itself. Without it records are buffered by the OS only.

## Layout

| File | Content |
| --- | --- |
| `journal.json` | format marker `grugletdb-journal-v1` |
| `journal.lock` | lock file for appends |
| `commits.csv` | header `seq,snapshot,parent,time_us,tx,tables,rows,kind,skipped`; one line per commit, appended **last**: it is the commit marker |
| `tables/<table>.csv` | header `_seq,_op,_rowid,<columns…>`; `I` = insert or update with the full new row, `D` = delete (columns empty) |
| `tables/<table>.<n>.csv` | the table after its columns changed (ALTER): a new file `n` ≥ 2 with the new header |
| `ddl.sql` | every schema change as SQL, each block starting `-- seq N snapshot ID`, plus `-- seq N post` blocks for sequences (`sqlite_sequence`) and `PRAGMA user_version` / `schema_version` |
| `baseline-<seq>/` | a full export of a snapshot (see [EXPORT_AND_SALVAGE.md](EXPORT_AND_SALVAGE.md)) |

Values use the shared `grugletdb-csv-v1` codec, so NULL, `''`, BLOBs, numbers and text stay distinguishable. Records inside a commit are sorted by rowid, tables by file name, so equal workloads give equal bytes.

`commits.csv` columns: `kind` is `commit`, `baseline` or `gap`; `tables` lists `file@end-offset` entries (`ddl.sql` first, then table files) so a reader knows how many bytes of each file belong to the commit, or the `baseline-<seq>` directory for `baseline` / `gap` lines; `skipped` counts maintenance manifests (compaction) between the parent and this commit; `tx` is the transaction id (siblings of one group commit share a snapshot and each get a line).

Records are derived from the transaction's write set (`sql:r:<table id>:<rowid>` keys decoded with the schema of the new snapshot, tombstones become `D`, index and internal keys ignored), so the cost is proportional to the rows changed; the database is never diffed. A DDL change and its rows in the same commit are decoded with the new schema.

## Chain, gaps and multiple writers

Every `commits.csv` line carries the `parent` snapshot, which must equal the previous line's `snapshot` (maintenance manifests in between are skipped and counted). Otherwise a commit is missing from the journal: a crash between publish and journal write, a journal error, another process running without the journal, or a store restored elsewhere. The next writer then:

1. waits briefly (50 ms) in case the missing commit belongs to another journaling process that has not appended yet;
2. if it still does not fit, appends a `gap` line and writes a full baseline of its snapshot into `baseline-<seq>/`. Replay resumes from that baseline; `journal-verify` reports the gap (exit 4).

The first write to an empty journal of a non-empty database writes a `baseline` first (lazily, with the first commit). Several processes, PHP and Python mixed, may share one journal: appends happen in a short critical section under `journal.lock`, and a writer whose commit arrives before its predecessor is handled by the wait/gap rule above, so the order in `commits.csv` always follows the parent chain, with a gap where it cannot.

Whether a commit is new, already covered by a baseline, or out of chain is decided from the parent chain only: `time_us` is stored for `--at` but never orders commits, because clocks of different processes or hosts disagree (a writer whose clock is behind the others is journaled correctly).

The resulting guarantee, tested with concurrent PHP and Python writers on real and skewed clocks: **the journal replays equal to the database, or the gap is reported** (`journal-verify` exit 4, `gap` line and `baseline-<seq>/`) and replay from that baseline is equal. Silent loss is not expected. It assumes what the database itself assumes: transaction ids are unique (they are random 128-bit values; a clock that repeats them, such as the test `DeterministicClock` shared by several processes, makes the database treat different commits as one, and the journal then follows the database).

Anything after the last marker line is **torn** (a crash, or a kill during an append) and is ignored by readers; the next writer truncates it under the lock. Table file bytes beyond the offsets of the last marker are treated the same way.

## Guarantees and non-guarantees

- A commit never fails or waits because of the journal; errors are counted (`stats()`: `commits`, `baselines`, `covered`, `errors`, `last_error`) and force a gap baseline at the next commit.
- The journal is written after the commit is published, so a crash can lose the most recent commit(s) from the journal (a gap, repaired by a baseline). Without `journal_sync` an OS crash can also lose acknowledged journal data.
- The journal is plaintext even for an encrypted store: protect the directory.
- It is not a backup: it needs the store's snapshots only for `--source`/DB checks, but a lost gap or tampered file is detected only by `journal-verify` and replay. Keep real backups.
- No rotation or compaction: files only grow. Start a new journal directory (a new baseline) to cut it.
- Replay limitations: the SQL replay applies deletes then writes per commit and retries foreign-key ordering; a swap of values between rows under a UNIQUE index inside one commit cannot be replayed row by row and is reported as an error.

## Tools

```
grugletdb journal-verify JOURNAL_DIR [DB_DIR]
grugletdb journal-replay JOURNAL_DIR NEW_DB_DIR [--to-seq=N | --at=ISO8601] [--source=DB_DIR]
```

(PHP: `php bin/grugletdb.php …`; Python: `python -m grugletdb …`.) Output is one JSON line, identical in both runtimes.

`journal-verify` checks CSV validity, marker offsets, chain continuity and torn tails; with `DB_DIR` also whether the journal head equals the database snapshot (`db_status` `equal`, `behind`, `ahead`; `behind` with `behind: 0` only means maintenance manifests, such as a compaction, follow the last commit), and counts commits the journal missed (`unjournaled_commits`). Exit 0 ok, 4 gaps, 1 error, 2 journal busy. A torn tail is only a warning.

`journal-replay` starts at the newest baseline/gap at or before the target (or from an empty database for a chain starting at the first commit), applies DDL and rows commit by commit, runs the integrity check and prints `status`, `seq`, `baseline_seq`, `commits`, `tables`, `rows`, `integrity`, `equal`. `--source` compares the result with the source database (schema, sequences, user_version, every row with its rowid, SHA-256 per table); `equal` is `null` when not asked. Exit 0 ok, 1 error or mismatch, 2 journal busy.

### Restore procedure

1. `journal-verify JOURNAL_DIR` (and `DB_DIR` if the database still exists). Exit 4 means gaps: you can still restore, from the newest baseline.
2. `journal-replay JOURNAL_DIR /restore/db` for the latest state, `--to-seq=N` or `--at=2025-01-31T12:00:00Z` for an earlier one.
3. Check `integrity` is `ok`; point the application at `/restore/db`.

## Performance

`tools/journal_bench.py` (durable `LocalStore`, group commit, plain table with a text, a real and a blob column, medians of 3 repetitions, Windows, PHP 8 / Python 3.14, buffered journal):

| Runtime | Rows per transaction | Journal off | Journal on | Overhead |
| --- | --- | --- | --- | --- |
| PHP | 1 | 64.9 ms | 64.4 ms | −0.8 % (noise) |
| Python | 1 | 50.7 ms | 50.8 ms | +0.2 % (noise) |
| PHP | 1000 | 133 ms | 143 ms | +7.0 % |
| Python | 1000 | 212 ms | 220 ms | +3.8 % |

A durable commit is dominated by fsync (50–65 ms on this machine), so the journal adds well below the noise for small commits and a few percent for large ones. `journal_sync` adds the cost of two or three more fsyncs per commit. Numbers depend heavily on the disk; rerun the script on yours.

## Tests

`spec/conformance/journal_cross.py`: byte-identical journals from the same workload in both runtimes (INSERT/UPDATE/DELETE, DDL, ALTER, views, sequences, foreign keys, BLOB/NULL/`''`/unicode, rolled-back transactions not journaled); verify and replay across all reader/writer pairs; `--to-seq` and `--at`; torn tails; gaps after a commit with the journal off; PHP and Python writers sharing a journal, alternating and concurrent; nothing journal-related loaded when disabled.
