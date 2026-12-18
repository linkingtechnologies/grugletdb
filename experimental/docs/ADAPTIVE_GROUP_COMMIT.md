# Adaptive group commit (M12.4f)

Experimental scheduling policy for S3 v6–v9. `S3Store(..., adaptiveGroupCommit: true)` is enabled by default where `adaptivePolling` and writer admission are enabled. Set `adaptiveGroupCommit: false` to use the alpha.29 scheduling policy. No changes to the control schema, transaction encoding, storage marker, queue capacity, conflict detection, or administrative drain.

## Scheduling

- On observing an idle owner, start a process-local monotonic clock. Target pending depth is `min(8,max(2,count(writers)))`; it is a collection threshold, not a batch capacity. The window is 2 ms for one writer, 16 ms for two or three, 45 ms for four to seven, 80 ms for eight or more. Sleep with bounded jitter until the window expires or depth reaches the target. Re-read control after every sleep. The original 10-second nominal commit wait budget still applies; blocking HTTP can exceed it.
- The lexicographically smallest pending transaction key is preferred to attempt the fence. Other pending clients defer until their local idle-round elapsed time reaches the collection window plus 20 ms, then may compete. Clock is not restarted on unrelated revisions or new queue entries. It resets after observing a busy fence or after draining a batch. There is no FIFO, global election, persistent scheduler, guaranteed fairness, or time-based authority. A missing preferred producer cannot prevent another active producer from making progress solely because of the hint. A held fence is still never revoked automatically.
- With request optimization enabled, use the exact just-read control/ETag to acquire the fence after rechecking writer context and admission. No sleep occurs between that observation and the CAS. With request optimization disabled use the original fresh-read drain path. Re-read control after election and before publishing; validate exact owner, epoch, head, queue, request identities and GC publication safety. All conditional writes remain. Existing limits (64 pending, 128 pending+receipts, 2 MiB pending payload, 32 registered writers, 64 reader pins, control record size) remain. A batch drains the entire frozen queue and applies existing OCC validation in order, not leader preference order.
- A stale observation cannot win the CAS. A lost response remains unknown, never retried as a new transaction. Terminal receipts are acknowledged only by the observing client or explicit administrator. No reader/writer/fence cleanup is inferred from elapsed time. All prior cooperative-client, immutable object, non-rollback and external exclusion assumptions apply. Mixed runtime versions have not been qualified; disable the policy if latency is unacceptable.

## Metrics

`grugletdb_control_contention_` prefix, `_total` suffix: `drain_batches_ge2`, `drain_batches_ge4`, `drain_election_races`, `leader_deferrals`, `leader_sleeps`, `leader_wait_us`, `leader_fallbacks`, `leader_preferred_attempts`. Existing `drain_batches` and `drain_transactions` measure confirmed batch publications and terminal requests (including conflict receipts), not solely successful SQL inserts. The counters are process-local. Election races count rejected fence acquisitions, not all HTTP 412s. Older versions do not emit these new counters; absent measurements must not be interpreted as measured zeros.

## Reproduction

```
python3 experimental/tests/fencing_loopback.py /tmp/m124f-guards.json
```

Targeted loopback tests also inject a competing checkpoint CAS immediately before fence acquisition, check the stale ETag rejection and verify that the checkpoint survives.

The comparisons with earlier releases quoted here needed an extracted older tree; those scripts were removed with the old result files.