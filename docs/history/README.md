# History

`milestones/` holds the source acquisition reports and the few milestone reports that current documents or source files still cite, kept as they were written; the others were removed. Some of them cite result files (`tests/*.txt`, `benchmarks/*.json`, `laboratory/*.json` and similar) that were produced by the runs of that time and were removed from the repository: they came from earlier builds and under the former name of the project, so they no longer describe the code. Test, script and `reference/` paths in these reports are those of that time: the tests are now grouped by subject (see `tests/README.md`) and the preserved originals by project (see `reference/README.md`). Current results are in `benchmarks/sql_features_results.txt` and `docs/SQL_COMPATIBILITY.md`.

The SQLite 3.40.1 answers that some tests compare against are kept, in a neutral format, in `tests/sql/frozen/`. The preserved parts of the original works are in `reference/` and are checked by `tools/verify-reference.py`.

See [development history and qualification checkpoints](DEVELOPMENT_TIMELINE.md) for the pre-consolidation reference tree and subsequent qualification evidence.
