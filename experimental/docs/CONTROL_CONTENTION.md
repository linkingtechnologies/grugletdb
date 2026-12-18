# Distributed control contention (M12.4c)

Experimental, S3 v6+; no marker or on-disk format changes. This is a bounded cooperative availability optimization, not a distributed lease or a fairness guarantee.

## Combined cleanup

A transaction's closed automatic reader pin is deferred while its owning writer scope is active. When a non-poisoned writer finishes, the exact known-closed reader and writer tokens are removed in a single CAS against the latest control revision, only when no owner fence is held. A response lost during that cleanup is reconciled by reading the current control and trying the exact remaining closed tokens again. Registration or publication ambiguity still poisons the writer; an uncertain writer is never placed into the cooperative cleanup set. Closed-reader evidence may remain deferred until a later idle cleanup after an uncertain writer outcome. Explicit low-level pin APIs retain their existing contract. Transaction objects must not be used across forked processes; a child destructor no longer releases an inherited automatic reader pin.

The same S3Store instance keeps at most 128 known closed reader tokens and 128 known closed writer tokens in process memory. No evidence is transferred across PID changes; fresh stores cannot discover which existing tokens are safe to remove. A retry runs outside the writer scope with up to 200 attempts and a nominal five-second budget, not a hard transport timeout. Exhaustion retains remote registrations and diagnostics; it never changes a confirmed commit outcome. The next idle transaction admission retries known closed pins. Applications can call `retryClosedPinCleanup()` while idle, including before terminating a worker. Receipt cleanup remains separate, using M12.4b exact observed receipts; no automatic removal of unknown receipts, owner fences, uncertain writers or abandoned live readers is introduced. Use lifecycle recovery only after independently enforcing external exclusion.

## Optional backpressure

Pass `transactionReaderLimit: 8` as the final named S3Store constructor argument on all cooperating clients. Zero (default) disables the soft admission limit; nonzero values are 1..64, v6+ only. It applies to automatic transaction reader admission, based on the total registered readers in the same control record used for CAS. It does not impose a storage policy on other clients, explicit raw pin calls, or independently admitted maintenance writers. It is not a concurrency guarantee; read-only transactions also consume a slot. The existing physical writer cap of 32 is unchanged. Admission uses bounded retry and, when enabled, progressive jitter up to 30 ms; exhaustion throws Conflict before admission. Applications should handle known pre-admission conflicts with bounded backoff; never blindly retry UnknownCommit.

## Diagnostics

`controlContentionStatus()` reports per-instance control CAS attempts/success/rejections, admission waits, pin-batch CAS attempts, pins removed by confirmed CAS, cleanup failures and deferred reader/writer counts. A CAS reconciled as absent after a lost response does not increment confirmed-CAS removal counters. These counts are not service billing metrics. `Operations::prometheus()` exports the same redacted counters and gauges.

## Reproduction

```
python3 experimental/tests/contention_loopback.py /tmp/pins.json
GRUGLETDB_M124_READER_LIMIT=8 python3 experimental/tests/endurance.py --backend loopback --mode plain --workers 64 --ops 2 --seconds 60 --max-epochs 1 --backup-every 0 --crash-every 0 --min-free-mib 0 --timeout 120 --work /tmp/m124c-64-plain
python3 experimental/tests/endurance_replay.py /tmp/m124c-64-plain
```

Repeat with encrypted mode and 16/32 clients. For comparison set limit to 0; the harness explicitly retries its own known closed pins and observed receipts before worker exit. A pass at 64 client processes with a reader cap is not 64 simultaneous admitted writers. Single-host short loopback evidence only, not a sustained capacity or service latency claim. No automatic cross-client reaping, no persistent acknowledgement-delivery ledger, no global fairness, no control record sharding, no automatic cleanup after a crash. Real service and multi-host qualification remain open.
