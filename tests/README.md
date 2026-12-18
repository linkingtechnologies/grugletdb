# Tests

Tests of the local profile, grouped by subject. Tests of the distributed research are in `experimental/tests/`.

| Folder | What it covers |
|---|---|
| `sql/` | SQL semantics: differential runs against SQLite, application workloads (`application.py`, `domains/`, `application_concurrency.py`), join sizes and budgets (`joins.php`), local time in several zones (`timezones.py`), random `printf` and reals (`printf_differential.py`), random index lookups (`lookups.py`), the statements of SQLite's own tests (`upstream.py`), extensions beyond SQLite, fuzzer, planner, constraints, `ALTER TABLE`, concurrency. `frozen/` holds case files and the SQLite 3.40.1 answers they are compared with. The live differentials use the SQLite of Python: CI builds 3.40.1 with `tools/ci-sqlite-reference.sh` and preloads it, and with another release the statements marked `@reference-only` are skipped. |
| `adodb/` | The ADOdb driver, with the official distribution or the contract double. |
| `storage/` | Engines, compaction, garbage collection, crash and fault injection, soak. |
| `backup/` | Backup, restore and checkpoints. |
| `security/` | Encryption, key rotation, limits and malicious input. |
| `ops/` | Operator tooling and diagnostics. |
| `package/` | Distribution, Composer and public names. |

## Running

```sh
sh tools/test-core.sh [/path/to/adodb.inc.php]   # main local regression
sh tools/test-storage.sh                          # compaction, group commit, locks, crash during compaction
sh tools/test-operations.sh                       # operator tooling and public names
python3 tools/verify-reference.py                 # preserved originals match their records
python tools/test-windows.py                      # on Windows: every test, with the reason for each one left out
```

`python3 tools/qualify-release.py --output <new directory>` runs the longer local qualification. Run it in a disposable copy. Fault-injection tests need Linux with glibc and a dynamically linked PHP, because they load a library with `LD_PRELOAD`. With a statically linked PHP, `tests/storage/write_limit.py` fails too: the interpreter does not start under its 4 KiB file size limit.
