# Adaptive admission and polling (M12.4d)

Experimental scheduling-only change for S3 v6–v9. No persistent format, object identity, reader/writer capacity, fencing, GC or receipt semantics change. The older v1–v5 protocols keep their previous waits. No daemon, scheduler service, network cache or cross-process admission ticket is introduced.

## Configuration

`S3Store(..., transactionReaderLimit: 8, adaptivePolling: true)` enables cooperative admission at eight reader pins and the new polling strategy. Adaptive polling defaults to true for v6+; `adaptivePolling: false` restores the alpha.27 scheduling policy. The admission limit remains optional and defaults to zero. All participating clients must cooperate with that limit; it is not an IAM or storage-enforced policy.

| Phase | Nominal initial ceiling | Maximum sleep ceiling | Nominal budget |
|---|---:|---:|---:|
| Reader registration | 5 ms | 200 ms | 5 s / 100 attempts |
| Writer admission (owner/capacity) | 5 ms | 150 ms | 5 s / 100 attempts |
| Writer CAS rejection | 2 ms | 40 ms | same |
| Enqueue (owner/capacity) | 10 ms | 150 ms | 5 s / 100 attempts |
| Enqueue CAS rejection | 2 ms | 40 ms | same |
| Pending receipt, busy owner | 4 ms | 100 ms | existing 10 s commit wait |
| No-progress drain | 2 ms | 80 ms | same |
| Collection, fewer than four pending requests | 6 ms | 6 ms | same |

Each sleep is random between half and all of the exponentially growing ceiling (bounded by remaining monotonic-clock budget). A queue of four or more observed requests skips the collection sleep. These are scheduling hints, not FIFO, a distributed rate limit, or a request SLA. An in-flight HTTP operation or batch planning can exceed a nominal budget. A saturated admission may take longer to report a conflict than alpha.27. No deadline is used to revoke a pin, fence, intent or receipt. Before admission/registration, known CAS conflicts remain conflicts; after registration, missing or unresolved results remain unknown commits and must be reconciled, not automatically replayed.

A busy owner observed while waiting for a receipt avoids the redundant cooperative drain attempt. Every actual drain still validates writer admission and rereads control, then acquires its fence by CAS. Legacy observed-fence recovery remains untouched because the adaptive policy applies only to writer-admission protocols. No fresh safety read is replaced by a cached value.

## Observability

`controlContentionStatus()` and `Operations::prometheus()` now include `head_reads`, `reader_sleeps`, `reader_wait_us`, `writer_sleeps`, `writer_wait_us`, `enqueue_sleeps`, `enqueue_wait_us`, `commit_sleeps`, `commit_wait_us`, `collection_sleeps`, `collection_wait_us`, `commit_busy_observations`, and `collection_windows`. Values are instance counters; wait_us is requested sleep, not wall-clock latency. No identifiers or payloads are exported. `head_reads` includes all control reads, not only polling.

## Reproduction

Targeted checks:

```sh
python3 experimental/tests/adaptive_polling_loopback.py /tmp/m124d-targeted.json
```

The comparisons with earlier releases quoted here needed an extracted older tree; those scripts were removed with the old result files.

No hard request budget, persisted admission scheduling, FIFO, control-plane sharding, real-service qualification or production readiness is asserted.
