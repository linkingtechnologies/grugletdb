# QA0.3e.4 — SQL qualification baseline

Observed on 2026-12-12, implementation commit `5660d1ece1bb304c79069b11c10cf68671b2ab5f` (PHP original, memory profile, PHP 8.4 / Python 3.12 CI matrix selections, SQLite 3.40.1, Ubuntu runner). This is a historical CI record, not a certification or a statement about later commits.

- [Shared SQL conformance, run 49012527613](https://github.com/linkingtechnologies/grugletdb/actions/runs/49012527613): success.
- [Alpha qualification](https://github.com/linkingtechnologies/grugletdb/actions/runs/49012527634): success.
- [Distribution and Composer qualification](https://github.com/linkingtechnologies/grugletdb/actions/runs/49012527655): success.
- Artifact ID 16633397281; archive digest SHA-256 `1930484479f189bb5f425bc90393a1d4aee0b8b438116718cb7c79e21f9767d0` as reported by GitHub; expires 2027-03-12. Counts below transcribed from the completed job log, not independently extracted from the archive.

| Corpus | Passed | Failed | Timeout | Not run |
|---|---:|---:|---:|---:|
| Project differential SQL | 1630 | 0 | 0 | 0 |
| select1 | 1031 | 0 | 0 | 0 |
| select2 | 1031 | 0 | 0 | 0 |
| select3 | 3351 | 0 | 0 | 0 |
| select4 | 3857 | 0 | 0 | 0 |
| select5 | 1436 | 0 | 0 | 0 |
| Isolated joins | 4 | 0 | 0 | 0 |
| Total | 12340 | 0 | 0 | 0 |

Upstream subtotal: 10706 statement/query records, all five pinned files, zero SQLite oracle mismatches, no exclusions. Isolated joins repeat four upstream queries and are counted as separate executions, not unique SQL cases. Five runner unit tests and the wide-join safety step also passed and are not included in the total.

| Isolated case | SQLite ms | PHP adapter round-trip ms |
|---|---:|---:|
| select4-2056 | 0.171 | 2.762 |
| select4-2064 | 1.542 | 9.353 |
| select5-729 | 0.082 | 1.629 |
| select5-741 | 0.099 | 1.861 |

Previous isolated/corpus runs exceeded 15 seconds on these queries. Timing is single-run diagnostic evidence, not a controlled benchmark; setup is excluded and the SQLite and adapter measurements have different overhead.

## Scope and reproduction

Re-run the Shared SQL conformance workflow at the implementation commit above, or follow its pinned SQLite build and test commands. Upstream revision `c93ac416f05635ff5cc490009add936d9753d01d`; file blob identities in `tests/conformance/sqllogictest.py`. No claim of full SQLLogicTest coverage, ANSI SQL compliance, SQLite file compatibility, physical durability, production readiness, independent audit, or Haxe/Python interoperability. Wide joins are supported only in the documented optimized subset. Future runs emit a consolidated qualification.json, checked against required corpus identities and completeness, in addition to the individual reports.
