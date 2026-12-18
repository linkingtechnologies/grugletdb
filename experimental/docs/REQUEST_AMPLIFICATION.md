# Distributed request amplification (M12.4e)

Experimental, no persistent protocol change. `S3Store(..., requestOptimization: true)` (default) combines writer membership, generation and barrier checks with the exact fresh control observation used to construct a CAS. On PUT, the same observation supplies the retirement/online GC guard. In v9 only, private publication traversal and frozen-queue reads use the observed active intent. `requestOptimization: false` restores separate safety reads and duplicate verification. Public GET/range reads still check fresh control; no HEAD cache, no cross-operation verified-object cache. Existing adaptive polling remains independent.

## Safety argument and limits

- A confirmed non-expiring writer registration prevents any new GC barrier/intent. While it exists, the observed intent can only disappear; its target set is therefore conservative. The generation cannot advance through normal protocol operations during admission. All new operations requiring writer admission still check fresh control; queue enqueue now also checks admission against the exact CAS observation.
- Direct/fenced publication uses the ETag of the same observation used to verify membership and fence; a concurrent control modification defeats CAS. Group drain rereads control after fence acquisition and before publication, verifies owner/epoch, unchanged head/queue and writer membership. No CAS or object integrity check for a distinct object is omitted. Manifest traversal validates structure and identity, rejects GC targets and missing/corrupt objects; a bounded set (8192 IDs) avoids repeated object fetches only within that traversal. Metadata parser receives a private reader closure; public reads do not inherit it. No data bytes are retained by the dedup set.
- Trust assumptions unchanged: exclusively cooperating protocol clients, strong conditional operations, immutable objects, no out-of-band mutation, no rollback of control, and administrative recovery only under verified external exclusion. Not a defense against compromised credentials or a lying storage endpoint. A frozen intent that finishes during validation may cause conservative rejection; retry only known conflicts, never unknown commit outcomes.
- Metrics count saved checks/fetches and actual batch sizes, not an absolute billing budget. Read checks in ordinary queries and integrity/GC planning remain unchanged. V6–v8 use same-observation admission where applicable; only v9 uses guarded traversal dedup. Legacy v1–v5 persistence unchanged. No fairness, sharding, or new scheduler.

## Reproduction

```
python3 experimental/tests/request_guards.py guards.json
```

The comparisons with earlier releases quoted here needed an extracted older tree; those scripts were removed with the old result files.

## Metrics (Prometheus prefix `grugletdb_control_contention_`, counters suffixed `_total`)

- `admission_reads_saved`, `gc_guard_reads_saved`: reused safety observations.
- `publication_duplicate_gets_saved`, `publication_validation_objects`: avoided duplicate payload GETs / actual validation payload GETs.
- `drain_batches`, `drain_transactions`: confirmed batch publications and number of terminal requests, including conflicts; ratio gives average batch size, not successful SQL commits alone.
