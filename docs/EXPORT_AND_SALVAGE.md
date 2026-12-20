# Export, import and salvage

Human-readable export of a store, import of an export, and recovery from damage. PHP (`php -n bin/grugletdb.php`) and Python (`python -m grugletdb`) take the same arguments and give the same files, JSON line and exit codes. Set `GRUGLETDB_KEY_FILE` (or the envelope variables) for encrypted stores, as for the other commands.

```
export  DATABASE_DIR OUT_DIR [--snapshot=ID | --at=ISO8601]
import  EXPORT_DIR NEW_DATABASE_DIR
salvage DATABASE_DIR OUT_DIR
```

Exit codes: 0 success, 1 error (or nothing recoverable), 2 busy, 4 partial salvage. A usage error prints the usage text and exits 1.

## Export

Reads one snapshot through the SQL layer, read-only: it takes no writer lock and does not block writers. `OUT_DIR` must not exist or must be empty. `--snapshot` takes a manifest id; `--at` the newest snapshot in the history at or before that time (ISO 8601, UTC when no zone is given). Output:

- `grugletdb-export.json`: `format` (`grugletdb-export-v1`), `snapshot`, `time_us`, `partial`, `user_version`, the schema file hash, `sequences`, and per table `name`, `file`, `columns`, `primary_key`, `foreign`, `rows` and `sha256` of its CSV.
- `schema.sql`: tables, indexes and views in dependency order (creation order of the catalog), then `INSERT INTO sqlite_sequence` for the AUTOINCREMENT state and `PRAGMA user_version`.
- `data/<table>.csv`: header row, then `_rowid` first and the declared columns. The file is named after the table when it is `[a-z0-9_]{1,64}` and not a reserved Windows name, otherwise `x_` and 32 hex digits of its SHA-256 (see the manifest).

After writing, the export is read back and the counts and hashes compared; on mismatch `OUT_DIR` is removed and the command fails. The output JSON line has `status`, `snapshot`, `time_us`, `tables`, `rows`, `views`.

## CSV format `grugletdb-csv-v1`

UTF-8, LF line ends, RFC 4180 quoting. Values are typed without a schema:

| Type | Written as |
|---|---|
| NULL | empty unquoted field |
| INTEGER | decimal, `-?[1-9][0-9]*` or `0` |
| REAL | shortest decimal that round-trips: plain decimal with at least `.0` for exponents -4 to 16, else `d.ddde+XX`; `-0.0` is kept; identical in PHP and Python |
| BLOB | unquoted `x'lowercasehex'` |
| TEXT | as is; quoted when it is empty, contains comma, quote, CR or LF, has a leading or trailing space, or would read as a number or blob (starts with a digit, `+`, `-`, `.` or `x'`). Quotes are doubled. |

A quoted field is always TEXT. Reader: an unquoted field is NULL, an integer, a real or a blob literal; any other unquoted field that does not look numeric is TEXT; an unquoted field that looks numeric or blob-like but is malformed (`01`, `1.`, `x'0'`) is an error. Writers never emit unquoted text that could be ambiguous, so the round trip is lossless. NaN and infinity cannot be stored. The codec is `GrugletDB\Csv`/`CsvReader`/`CsvWriter` and `grugletdb.csvcodec` (`encode_row`, `decode`, `CsvWriter`, `CsvReader`).

## Import

Creates a new store from an export. It checks the manifest and the hashes of the files, creates tables, indexes and views, loads the rows with explicit rowids (foreign keys are satisfied by loading parents first; a cycle or self reference is loaded with NULL and fixed afterwards), restores sequences and `user_version`, runs the integrity check (`sql=true`) and then compares every row, the schema text, the sequences and `user_version` with the export. A NOT NULL foreign key column inside a reference cycle cannot be loaded and fails the import. `NEW_DATABASE_DIR` must not exist; with an encryption key configured the new store is encrypted. Output: `status`, `tables`, `rows`, `snapshot`, `integrity`.

A store imported from an export is logically identical to the source snapshot (rows, rowids, indexes, sequences, views). Manifest ids, timestamps and history are new.

## Salvage

For a damaged store. It never trusts HEAD blindly and never modifies the source: the store is opened read-only, no lease, no compaction, no garbage collection.

1. Candidates are HEAD and its parent chain. If HEAD or a manifest in the chain is missing or unreadable, `objects/` is scanned for manifest objects by content and ordered by `time_us`.
2. Each candidate is checked completely: descriptors, every block (hash, identity, decode).
3. The newest fully readable snapshot is exported exactly like `export` (status `full`, exit 0).
4. If none is readable, a best-effort export is built from the newest manifest, skipping unreadable runs and blocks (status `partial`, exit 4, `partial: true` in the export manifest).
5. If nothing can be recovered the status is `failed` and the exit code 1.

`report.json` is always written to `OUT_DIR`: `status`, `partial`, `chosen_snapshot`, `skipped_snapshots` (id, time, reason `object_missing`, `object_corrupt`, `structure_invalid` or `export_failed`, failing object), `unreadable_objects`, `tables`, `rows`, `views`, `head`, `candidates`, `problems` and `warnings`. Encrypted stores need the key: a wrong key reports `wrong_key` and a missing key `key_required`, not corruption. The output JSON line has `status`, `partial`, `chosen_snapshot`, `tables`, `rows`, `skipped_snapshots`, `unreadable_objects`.

### What salvage cannot do

- A partial export may be inconsistent: rows may be missing, deleted or overwritten rows may reappear, and constraints may not hold between tables. Check it before importing; import verifies integrity and fails on violations.
- Scanning can pick a manifest that was never committed (written by a crashed writer) as the newest snapshot.
- It does not repair the store and does not recover data whose blocks are gone from every snapshot.
- It does not read other transactions' pending state, checkpoints or remote (S3) stores; local stores only.
- A source being written concurrently or garbage-collected during salvage may give a snapshot that turns unreadable mid-run; the result is then reported as skipped.
