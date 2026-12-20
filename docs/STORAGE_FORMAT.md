# Storage format — descriptive draft 0.1

This document records the binary/LSM profiles of the PHP reference implementation. Together with the sections on canonical JSON, the write protocol and the SQL catalog it is the basis of the Python port; the SQL expression AST and the SQL language itself are specified in "SQL AST grammar" and by the source and the conformance tests. The identifiers below are compatibility constants, NOT product branding to be changed. See `src/BinaryEngine.php`, `ManifestMetadata.php`, `Storage.php`, `Sql/Values.php`, `Sql/Connection.php`, `Encryption.php`, `S3Store.php`, `DistributedControl.php`, `Backup.php` and ADRs 018, 021, 022, 024, 025. All lengths are byte counts. Integers below are big-endian unless stated otherwise.

## Logical objects

Plain object ID = lowercase hex SHA-256 of exact logical bytes. IDs are 64 ASCII hex characters. JSON is UTF-8 encoded without whitespace by PHP `json_encode(JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)`. Identity is over actual bytes, not a canonicalized JSON tree; key ordering, escaping and number rendering matter. Readers must verify raw bytes before parsing. The exact byte rules are in Canonical JSON below; a writer in another language must reproduce them.

The four-byte magics in this document start with `G`. Unpublished builds up to alpha.34 used other magics; this build rejects their data and does not convert it.

### GDB3 sorted block

Four ASCII magic bytes `GDB3` then zero or more records to end-of-buffer. Each record: key length u32, value length u32, key bytes, value bytes. Value length `0xffffffff` denotes a tombstone with no value bytes; zero means empty bytes. Keys are strictly ascending by unsigned bytewise lexicographic order; no duplicates. Maximum key 1 MiB, value 16 MiB. Default target block 16 KiB, oversized records may be standalone. Reject truncation, impossible lengths and unsorted keys. A newer tombstone shadows an older value. Ordered run merge uses first/newest matching record; tombstones are not visible.

### GDP1 pack

Magic `GDP1` followed by concatenated full GDB3 blocks, no in-band directory. Descriptor entries supply object ID, offset from pack start, length, min/max key hex; modern entries also supply SHA-256 of GDB3 bytes and total logical `pack_size`. Normal target 256 KiB; framed max 1 MiB. Single-block packs may be stored as standalone GDB3. Full reads verify object identity and block digest where supplied.

### Run descriptor and manifest

Run descriptor JSON: `min`, `max` (lowercase hex keys), `count` (number of entries including tombstones), `bloom` (base64 bit array), ordered `blocks` of `min`, `max`, `id` and packed fields where applicable. Bloom: first 16 bytes of SHA-256(key) interpreted as four u32; each modulo bit-count; bit numbering least significant bit first within each byte. Builder uses ceil(estimatedCount*1.25) bytes bounded 8..1,048,576. False positives allowed, false negatives forbidden. Separate descriptor object `{"format":"grugletdb-run-v1","run":{...}}`.

Manifest JSON fields `format`, `engine`, `parent` (id or null), `tx` (id or null), `time_us` (preparation time, monotonic relative to parent, not exact external commit time), `state`; optional `txs` for group IDs. The only manifest format is 4: `engine` is `lsm-binary`, `sql_index_format` is `O1` and `state` is exactly `{"run_refs": [descriptor ids]}`, newest run first. Descriptors are always separate immutable objects.

### GRS1 SQL row

Magic `GRS1`, u16 field count (max 2000), fields in catalog column order. Each field begins with one tag byte: 0 NULL (no payload), 1 signed two's-complement i64, 2 IEEE-754 binary64, 3 TEXT (u32 length + bytes), 4 BLOB (u32 length + bytes). Text is represented by PHP byte strings; full Unicode collation is not standardized. Reject unknown tags, truncation and trailing bytes.

SQL namespace: `sql:s:<hex table>` table schema JSON; `sql:r:<table-id>:<rowid>` row, where rowid is 16 lowercase hex digits of signed i64 bits XOR 0x8000000000000000; `sql:i:<hex index name>` maps index name to table; `sql:o1:<index-id>:<tuple><rowid>` secondary index entry and `sql:u:<index-id>:<tuple>` unique guard (see "O1 byte encoding"); `sql:a:<table-id>` decimal AUTOINCREMENT high-water mark; `sql:w:<hex view name>` view; `sql:g` marker that `sqlite_sequence` exists (decimal creation order of the first AUTOINCREMENT table); `sql:q` decimal creation-order counter, incremented by every CREATE TABLE/VIEW. Table/index IDs are random 16-byte hex. Names inside keys and catalog references are lower case; the optional `label` of a table, column, index, view or foreign key (`parentLabel` for the referenced column) is the written spelling, used for display only. Integral REALs are normalized to INTEGER for equality in unique tuples.

### SQL catalog JSON

Table schema (`sql:s:`), keys in this order as written by CREATE TABLE: `id`, `table`, `label`, `pk` (name of the INTEGER PRIMARY KEY column or null), `cols`, `indexes`, `autoincrement` (bool), `sql` (`CREATE TABLE ` + original text), `seq` (value of `sql:q` at creation), then optionally `primaryKey` (list of column names), then `checks`, `checkText`, `foreign` (an entry whose parent key is not the INTEGER PRIMARY KEY carries `key: true`: the child value is matched by value against the single-column UNIQUE index of the parent, through the `sql:u:` guard; no new key family), then `strict` (`true`, present only for `CREATE TABLE ... STRICT`; rows are stored exactly as in a non-strict table and the flag only enables write-time type checks, so older tables and readers are unaffected). ALTER statements may add, remove or rewrite members (`planner_stats` is legacy: it is ignored by readers and dropped when a column is removed). A column: `name`, `label`, `type`, `typeText`, `pk`, `autoincrement`, `notnull`, `unique`, `primary`, `default`, `defaultText`, `checks`, `checkText`, `foreign`, `collate`, then `aff` (affinity derived from `type`). A literal default is stored as a tagged value (`Values::tag`); any other default is the expression AST. An index: `id`, `name`, `label`, `cols`, `coll` (collation per column, or null), `unique`, `auto` (true for constraint indexes named `sqlite_autoindex_<table>_<n>`), and for CREATE INDEX also `sql`. Foreign key: `column`, `table`, `parent`, `explicit`, plus labels and actions. View (`sql:w:`): `name`, `label`, `cols`, `body` (select AST), `sql`, `seq`.

The expression and select ASTs (`checks`, non-literal `default`, `body`) are arrays tagged by their first element (`lit`, `literal`, `unary`, `bool`, `call`, `binary`, `case`, `cast`, ...); the grammar is given in "SQL AST grammar" below. The parser is `Sql/Parser.php`, mirrored by `python/grugletdb/sql/parser.py` (cross-checked against PHP over every statement of the SQL corpus and its mutations by `spec/conformance/sqlparse_cross.py`; `spec/conformance/ast_grammar.py` checks that every AST it produces fits the grammar below). A reader that only needs rows can ignore them; a writer must either produce them itself (the Python parser does) or treat the SQL layer as unsupported. Views are written with the canonical JSON encoder.

### SQL AST grammar

Names (`col`, `qualified`, tables, aliases, function names) are lower case, except where noted. Operators and keywords are upper case. A text literal is the raw source text of the token (already unquoted), never a decoded value.

Expression node (a JSON array whose first element is the tag; `E` = expression node, `S` = select object):

| Node | Meaning |
|---|---|
| `["lit", v]` | value: `null` or an integer (`-9223372036854775808` is produced as `lit`) |
| `["literal", kind, text]` | `kind` is `int`, `real`, `text` or `blob`; `text` is the token text |
| `["bool", 0 or 1]` | `FALSE` / `TRUE` |
| `["param", n]` | bound parameter number n (1..32766); only in executed statements |
| `["col", name]` | column reference |
| `["qualified", table, name]` | `table.name` |
| `["star"]` | `*`, only as a select column or as the only argument of `count` |
| `["qstar", table]` | `table.*` |
| `["unary", op, E]` | `op` is `+`, `-`, `~` or `NOT` |
| `["binary", op, E, E]` | `op`: `OR AND = == != <> < <= > >= IS "IS NOT" IN LIKE GLOB`, their `NOT` forms (`"NOT LIKE"`, `"NOT GLOB"`), `& \| << >> + - * / % \|\|`. Row comparisons are expanded into `binary` trees; `x ISNULL`/`NOTNULL`/`NOT NULL` become `IS`/`IS NOT` against `["lit", null]`; `IS DISTINCT FROM` is `IS NOT` and `IS NOT DISTINCT FROM` is `IS` |
| `["call", name, [E...]]` | function call; `CURRENT_DATE`, `CURRENT_TIME`, `CURRENT_TIMESTAMP` are calls with no arguments |
| `["call", name, [E...], true]` | the same with `DISTINCT` |
| `["case", base, [[when, then]...], else]` | `base` and `else` are `E` or `null`; `agg(x) FILTER (WHERE w)` is rewritten to `agg(CASE WHEN w THEN x END)` |
| `["cast", E, type]` | `type` is the upper-case type words joined by one space; size arguments are dropped |
| `["collate", E, name]` | `name` upper case |
| `["between", E, E, E, neg]` | `neg` is a boolean |
| `["in", E, [E...], neg]` | list form |
| `["inquery", E, S, neg]` | subquery form |
| `["escape", op, E, E, E, neg]` | `LIKE`/`GLOB` with `ESCAPE`; `op` is `LIKE` or `GLOB` |
| `["row", [E...]]` | row value `(a, b)`; comparisons and `IN` over rows are rewritten away, so it survives only where a row value is misused elsewhere (for example `SELECT (1, 2)`), which executors reject |
| `["subquery", "scalar" or "exists", S]` | scalar subquery or `EXISTS` |

A row `IN (SELECT ...)` becomes a scalar subquery over a CTE named `__r` with columns `__c0`, `__c1`, ...; the select object it generates may carry the statement-level bookkeeping keys `slots`, `named` and `used` after `op` (readers must ignore them; they carry no meaning in a catalog).

Select object `S` (JSON object; key order: `table`, `source`, `joins`, `group`, `having`, `cols`, `where`, `distinct`, `order`, `limit`, `offset`, `compound`, `with`, `op`, then `recursive` when a `WITH` clause is present):

- `op` is always `"select"`. `table` is the first source's name or `null`; `distinct` is boolean; `where`, `having`, `limit`, `offset` are `E` or `null`; `group` is `[E...]`.
- `cols`: `[[E or ["star"], alias or null, text, spelled alias or null]...]`, where `text` is the trimmed source text of the expression (`""` for `*`).
- `order`: `[[E, 1 or -1]...]` (-1 is `DESC`).
- `source`: `{"table", "alias"}` plus `"query"` (`S`) for a derived table, or `"call"` (`[function name, [E...]]`) for a table-valued function; derived tables and table functions get the synthetic table name `(subquery N)` / `(name N)`.
- `joins`: a list of source objects with the extra keys `"kind"` (`inner`, `left`, `cross`) and `"on"` (`E` or `null`); a comma join is `kind` `cross` with `"comma": true`.
- `compound`: `[[all, S', kind]...]`, where `kind` is `union`, `intersect` or `except`, `all` is boolean, and `S'` is a select object with empty `order`, `limit`, `offset`, `compound`, `with`.
- `with`: `[[name, columns or null, S]...]`; `VALUES` rows are represented as selects whose columns are named `column1`, `column2`, ... and a `union` compound chain.

Limits enforced by the parser (and therefore bounds on stored ASTs): expression depth 100, 100 operators in a chain, 256 subqueries, 8 joins (63 comma joins), 63 compound branches, 32 CTEs. The `sql92-entry` frontend can hand the engine five transient extensions that are never stored (it rejects them inside `CREATE`/`ALTER`): a fifth `inquery` element `[op, all]` for a quantified comparison, `"using"` / `"natural"` on a join, `"mode"` (`restrict`/`cascade`) on a `drop`, join kinds `"right"`/`"full"`, and a fourth compound entry element (the `BY` column list, possibly empty) for `CORRESPONDING`.

## Canonical JSON

All JSON objects stored by the engine (manifests, descriptors, catalog schemas, control files) are encoded as follows; `src/CanonicalJson.php` and `python/grugletdb/storage/canonical_json.py` implement it and are cross-checked against PHP `json_encode` by `spec/conformance/canonical_cross.py`.

- No whitespace anywhere. Object keys keep insertion order (they are never sorted). A list is a JSON array; a map is a JSON object; an empty list or map is `[]` (never `{}`).
- Integers are decimal. Strings are UTF-8: `"` `\` backspace, form feed, LF, CR and tab become `\" \\ \b \f \n \r \t`; other C0 controls become `\u00xx`; `/` and DEL (0x7f) are literal; every non-ASCII code point is written as lowercase `\uXXXX` (UTF-16 surrogate pairs above U+FFFF). Invalid UTF-8 is an error.
- Floats use the shortest digits that round-trip (as Python `repr`) laid out as PHP does: integral values lose the `.0` (`1.0` is `1`, `-0.0` is `-0`, so they read back as integers); decimal notation when the decimal exponent is in [-4, 16] (`0.0001`, `10000000000000000`); otherwise scientific with a mantissa that always has a fractional digit and an exponent that always has a sign and no padding (`1.0e-5`, `1.5e+300`, `5.0e-324`, `1.0e+17`). NaN and infinity are errors.

## Write protocol (local store)

This is what a second writer must do to share a database directory with PHP. Concurrency between runtimes is NOT yet tested and is not guaranteed.

1. **Object put.** id = SHA-256 hex of the bytes (plaintext). If `objects/<id>` exists, read it back and verify instead of rewriting. Otherwise write `objects/.tmp-<32 hex random>` created exclusively, write fully, fsync, rename to `objects/<id>`, then fsync the `objects` directory (one barrier per batch is enough). Maximum object size 67,108,832 bytes.
2. **Commit.** Build the new runs (blocks, packs, descriptor, manifest) and put every object before publishing. The manifest `parent` is the HEAD it was built on and `time_us` is `max(now_us, parent.time_us + 1)`.
3. **Publish (compare-and-swap).** Open `commit.lock` (create if missing) and take an exclusive lock; re-read HEAD; if it differs from the expected one, release and retry with a rebuilt manifest (or report a conflict); otherwise write `HEAD.tmp`-style temporary file in the database directory containing the manifest id and `\n`, fsync, rename over `HEAD`, fsync the directory, then create or refresh `INITIALIZED` the same way. A failure after the rename is an unknown outcome, not a failure. Readers take a shared lock on `commit.lock` while reading HEAD (at most 256 bytes, trimmed, 64 hex). If `INITIALIZED` exists and `HEAD` does not, the store is corrupt, not empty.
4. **Transactions.** Optimistic: a transaction remembers the HEAD it read; on commit with a different HEAD it must re-check every key it read, every range it scanned and fail with a conflict if anything changed.
5. **Other lock files** (`maintenance.lock`, `compaction.lock`, `key-XX.lock`) serialize compaction, garbage collection and per-key work; an independent writer that does not compact need not take them, but must not delete unreferenced objects (garbage collection decides liveness from manifests and checkpoints).
6. **Windows.** Directory fsync is skipped; replacing a file that another process holds open is retried for about two seconds.
## Physical storage

Local: `objects/<id>` immutable logical bytes or encrypted envelope; `HEAD` points to manifest ID plus newline, protected by commit lock. `STORAGE_MODE` = `GrugletDB-storage-v1\n<domain>\n`; `INITIALIZED` guards against treating missing HEAD as empty. Checkpoint catalog `CHECKPOINTS`. Locks and staging are described in Write protocol (local store); the local group queue is implementation-specific. Archive HEAD points to a `grugletdb-archive-v1` catalog, not a live manifest.

S3: `<prefix>/objects/<id>`, `<prefix>/HEAD`, `<prefix>/STORAGE_MODE`. Marker `GrugletDB-s3-v9` (the only supported S3 protocol), then newline + identity domain + newline + `framed` or `classic` + newline. HEAD contains the control JSON (`grugletdb-control-v6`), optionally encrypted. Purpose for HEAD is `s3-head:<prefix>`. Remote marker/configuration must agree; no in-place conversion. Older markers (v1-v8) are rejected.

## Encryption profile

32-byte random master; HKDF-SHA256 (empty salt), 32 bytes each with literal info `GrugletDB M52 encryption v1` and `GrugletDB M52 object identity v1`. Domain = hex HMAC-SHA256(idKey, ASCII `GrugletDB M52 domain v1`); plain domain `plain-sha256`. Encrypted object ID = hex HMAC-SHA256(idKey, bytes `object\0` followed by logical object). GDE1 = magic, 12-byte random nonce, 16-byte GCM tag, ciphertext. AES-256-GCM AAD = `GDE1\0<domain>\0<purpose>` (NUL delimiters). Purpose `object:<id>` for ordinary objects, `head` for local HEAD. Nonces and key lifecycle must be managed conservatively; optional local GCM accounting is not a distributed enforcement mechanism.

GDR1 physical envelope = `GDR1` + u32 logical pack length + independent GDE1 frames over consecutive 16384-byte chunks (last may be shorter). Purpose per frame = `s3-pack-frame-v1:<object-id>:<logical-size>:<zero-based-frame-index>`. Each adds 32 bytes. Authenticate frames, verify exact bounds and selected block digest from verified metadata; full read checks complete logical identity. Partial reads cannot detect damage outside requested frames.

Key envelopes use the purpose `GrugletDB key envelope v1` and the KEK wrapping info `GrugletDB KEK wrapping v1`; the KMS context key is `grugletdb-domain`. These strings are part of the format: changing any of them makes existing data unreadable. Data written under the former name is rejected, with no migration. More exact schemas for envelope, archives, checkpoint and queue records, unknown-version rules and migration are needed before independent writers are permitted. Independent deterministic fixtures are in `spec/conformance/`.

### Optional advisory planner metadata

Schema JSON may include `planner_stats`: `{"version":1,"rows":N,"indexes":{"<index-id>":{"distinct":[...],"mean":[...]}}}`. For each index prefix, `distinct` counts encoded distinct prefixes and `mean` estimates rows per prefix. It is written only by ANALYZE and used by the planner only as a cost hint (the O1 planner otherwise samples counts when planning). It may be stale, must never be required for correctness, and a writer may omit it.

## Experimental remote v9

`GrugletDB-s3-v9` is the only S3 protocol (v1-v8 were removed). It uses `grugletdb-control-v6`: durable pending requests with atomic terminal receipts, writer admission (`writers`, max 32), reader pins, retained history, an object generation (`object_generation`, initial 1) and a GC barrier/intent. Physical ID is 64 lowercase hex: `G || first48(D("GrugletDB physical object v8\0" || G || "\0" || D(bytes)))`, where G is the generation as 16 lowercase hex and D is the full hex content-ID function (SHA-256 or keyed HMAC). Full GET verifies the embedded generation and derived digest; AEAD purposes bind the physical ID. All admission, barrier and queue transitions are conditional updates of HEAD. Fence revocation, repository-format backup of S3 stores and the former raw object cache do not exist. See `docs/remote/REMOTE_ADMISSION.md`, `REMOTE_GC_V9.md`, `REMOTE_LIFECYCLE.md` and `PORTABLE_BACKUP.md`.

## Advisory files for automatic garbage collection

A local database directory may contain `GC_PENDING` (one byte per write commit since the last automatic collection) and `GC_LIVE` (decimal count of objects retained by it). They only decide when collection runs: they are not synced, may be deleted at any time and are ignored by older releases.

## Manifest compatibility contract

The only supported manifest is format 4 (O1). The persisted engine name is `lsm-binary`; `sql_index_format` MUST equal `O1`. The state has exactly the `run_refs` member (immutable descriptor IDs, newest first). Runs may use plain GDB3 blocks or packed GDP1 references. Readers MUST reject every other `format` value, including numeric strings, and unknown epochs must not be interpreted as empty stores. Normal commit, compaction and backup paths must not publish descendants of an incompatible HEAD. Formats 1-3 (`runs`, v2 `run_refs`, `run_entries`) were removed: there is no migration, use fresh databases. This is not a production or independent-writer certification.

### O1 byte encoding

The following byte-level rules specify the implemented O1 codec on normalized SQL values, independently of PHP. Hexadecimal byte literals below are unsigned. Compare encoded bytes lexicographically as unsigned bytes. Normalize boolean values to integer 0 or 1 and IEEE NaN to NULL. Apply text collation before encoding: BINARY is unchanged, NOCASE folds ASCII A–Z to a–z throughout the byte string, RTRIM removes trailing 0x20 bytes only. Collation does not affect non-text values.

| Value | Bytes (hex) |
|---|---|
| NULL | 10 |
| Negative infinity | 20 10 |
| Negative finite nonzero number | 20 20 followed by complemented magnitude |
| Integer or real zero, including negative zero | 20 30 |
| Positive finite nonzero number | 20 40 followed by magnitude |
| Positive infinity | 20 50 |
| TEXT | 30 followed by escaped bytes |
| BLOB | 40 followed by escaped bytes |

For a finite nonzero number, let e = floor(log2(abs(value))) computed exactly, without rounding an integer to binary64. Magnitude is a big-endian unsigned u16 e+1074 followed by a big-endian unsigned u64 significand S = abs(value) * 2^(63-e). S is an exact integer in [2^63, 2^64). Encode negative numbers by XORing all ten magnitude bytes with ff; do not complement the type and sign tags. This covers signed i64 and all finite IEEE binary64 values, including subnormals and INT64_MIN. Equal numeric values have identical bytes regardless of INTEGER/REAL storage class.

For TEXT/BLOB replace each 00 byte by 00 ff and append 00 00. Components are prefix-free; concatenate without an arity prefix. ROWID is a signed i64 represented by its two's-complement bits XOR 8000000000000000, big-endian. Physical SQL index tuple components are individually lowercase hexadecimal encoded and followed by a colon; append the 16-character ROWID hex suffix to the secondary entry key. Secondary namespace is sql:o1:<index-id>:<tuple><rowid>; unique guards use sql:u:<index-id>:<tuple>. Do not confuse raw concatenated codec tuples with the physical SQL key representation. The independent Python rational-arithmetic oracle and PHP checker under spec/conformance exercise scalar/tuple bytes and ROWID extremes.

Known semantic limitation: SQLite NOCASE with embedded NUL is excluded from SQLite equivalence in the existing oracle; the O1 implementation folds the entire byte string. Invalid UTF-8 TEXT has byte-level coverage, not Python SQLite binding coverage. O1 is the default SQL profile. Do not silently change these bytes or certify all SQLite collation behavior.

### O1 optional covering payload

An O1 secondary entry value is either empty (earlier experimental writer) or GRS1 containing the original indexed columns in index definition order, before collation folding. ROWID remains in the key. Readers must fall back to the base row for empty payloads. Integrity checks must compare nonempty payload bytes to the indexed original values. Legacy sql:x entries remain empty. No change to key encoding or manifest version. Older O1 maintenance tools are not qualified for payload-bearing entries.
