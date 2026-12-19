# GrugletDB for Python

A second implementation of GrugletDB. PHP (`../src`) is the reference: this code is a close translation of it, and bytes written to a store must be identical. Not released, not a supported product; the support boundary is in `../docs`.

```
grugletdb/storage/   reader, writer (key/value, local store), canonical JSON, SQL reader
grugletdb/sql/       values, printf, lexer, parser, date functions, evaluator, and the SQL engine
                     (connection, queries, advancedselect, catalog, constraints, views, ...)
```

No dependencies beyond the standard library (Python 3.10 or later), except `tzdata` on Windows, where `zoneinfo` has no system time zone database. The SQL date modifiers `localtime` and `utc` use the zone in `grugletdb.sql.sqldate.timezone` (default `UTC`); set it to the zone the PHP side has in `date.timezone`, or the two runtimes will answer differently. `spec/conformance/sqldate_cross.py` checked Europe/Rome, America/New_York, Asia/Kolkata, Australia/Lord_Howe, Pacific/Chatham, America/St_Johns, Europe/Dublin, Africa/Casablanca and Pacific/Apia against PHP.

```python
import sys; sys.path.insert(0, 'python')
from grugletdb.storage import writer
from grugletdb.sql.connection import Connection

db = writer.open_database('/path/to/store')
sql = Connection(db)
sql.execute(b'CREATE TABLE t (a INTEGER PRIMARY KEY, b TEXT)')
sql.execute(b'INSERT INTO t (b) VALUES (?)', [b'x'])
print(sql.execute(b'SELECT * FROM t').rows)
```

Values: NULL is `None`, INTEGER `int`, REAL `float`, TEXT `bytes`, BLOB `grugletdb.sql.values.Blob`.

Garbage collection is ported (`Database.collect(retain)`, and `open_database(..., collect_every=256)` for the automatic kind, off by default); it deletes exactly what PHP deletes. The restricted MySQL frontend is ported too (`from grugletdb.sql.statementir import MySQLDialect`; `Connection(store, MySQLDialect())`). AES-256-GCM encryption is ported (open_database(path, encryption=Aes256Gcm.from_key_file(key)), grugletdb.storage.encryption; needs the optional cryptography package, pip install grugletdb[encryption]); stores are interchangeable with PHP's, and the POSIX-only GcmBudget ledger is shared with PHP. Encrypted stores can be opened for writing only; the independent read-only reader (eader.py) stays plaintext. An **experimental** S3 client is ported (grugletdb.storage.s3: open_s3_database(S3HttpTransport(S3Signer(...), endpoint, bucket), prefix, encryption=None, create=False, range_packs=False)): it speaks only the current remote protocol v9 (control document v6, writer admission, reader pins, checkpoints, physical object generations, optional framed range packs), shared with PHP's S3Store on the same prefix, including concurrent PHP and Python writers, SQL and encryption; verified against the loopback endpoint `experimental/tests/mock_s3.py` (needs `botocore`), moto and RustFS, not against AWS. Older remote formats are refused. Python commits directly by default; with `group_commit=True` (`open_s3_database(..., group_commit=True)`) it joins the PHP write queue (`enqueue`, `queued_publish`, `drain_queue`, `Database.plan_group`, `Database.committed`): requests are byte-identical to PHP's and either runtime can lead a batch. It runs portable backups and recovery witnesses (`grugletdb.storage.portable`: `PortableBackup(LocalStore).capture/verify/restore/reconcile`, `RecoveryWitness.capture/verify`; archives and witnesses are identical to PHP's and either runtime restores the other's; the per-snapshot check is the full `grugletdb.sql.integrity.check` plus a row-by-row comparison). It runs the administrative lifecycle recovery (`lifecycle_status`, `lifecycle_inventory`, `lifecycle_transaction_status`, `lifecycle_prometheus`, `lifecycle_recovery_plan`, `apply_lifecycle_recovery`, `reconcile_lifecycle_recovery`; reports and plan are identical to PHP's and either runtime can apply the other's plan) and can run the explicit remote GC cycle (`gc_plan`, `acquire_gc_barrier`, `begin_gc_intent`, `sweep_gc_target`, `finish_gc_intent`): its plan is byte-identical to PHP's `RemoteGarbageCollector::plan`, and either runtime can begin, sweep or finish a cycle started by the other. `grugletdb.sql.integrity.check(db, sql=True, snapshot=None)` is a port of PHP `Integrity::check` (same report and rejections, verified against PHP in `spec/conformance/integrity_cross.py`). Remote reads refuse objects scheduled for online GC, like PHP. `experimental/examples/s3.py` is the Python counterpart of `examples/s3.php`. Not ported: group commit on local stores (there Python always commits directly and does not join the group queue). Concurrent PHP and Python writers on one directory are tested (including killed workers), also on Linux where PHP uses group commit; Python on a local store commits directly.

Automatic compaction is on by default as in PHP (`open_database(..., compact_threshold=32)`; 0 disables, below 8 does nothing): after a write commit it merges runs chosen by the same `CompactionPolicy` as PHP, which bounds the run count (and so read cost) on long-lived stores.

The tests are in `../spec/conformance` (`*_cross.py`): each one has PHP produce cases or databases and compares the Python result with it. `../tools/test-core.sh` runs them.
