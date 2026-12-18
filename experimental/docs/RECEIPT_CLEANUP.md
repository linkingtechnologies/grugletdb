# Distributed receipt cleanup (M12.4b)

Experimental. No new S3 marker or persistent control format. No time-based eviction, no new daemon, no recovery of unknown transactions by replay.

## Behavior

A terminal group-commit receipt is an engine-level outcome. The engine already consumes it before returning to the application; this is **not** an application-level durable delivery acknowledgment. The admitted writer now remembers the exact terminal tuple and attempts cleanup after leaving the outer writer scope. A cleanup failure never replaces a confirmed commit or confirmed conflict with an unknown outcome. The automatic path is best-effort and bounded. Legacy queued stores without writer admission attempt cleanup on observation, as before.

Each cleanup operation retries at most 200 observations with a nominal 5-second retry budget and jittered sleep capped at 30 ms. The budget is checked between requests and does not cancel a blocking transport call; it is not a hard latency SLA. Reader and writer release use the same bounded backoff for their own exact registration. Existing uncertain publication fencing remains intact. No other client's token is removed automatically.

Only an exact observed terminal receipt may be automatically removed. A fresh read before each CAS ensures pending or mismatched identities are not acknowledged. If a cleanup update returns an ambiguous response outside a writer scope, reconcile by reading again; never submit the original transaction again. If a receipt is absent and not pending, the cleanup is complete, not proof of commit. A receipt that was never consumed through `queuedPublish` is not put into the automatic cleanup set, even if a separate process queries inventory. A held owner prevents cleanup; ordinary control CAS fencing is unchanged.

## API and diagnostics

```php
$stats = $store->receiptCleanupStatus();
$deferred = $store->deferredReceiptInventory(); // exact identifiers; protect this output
$stats = $store->retryReceiptCleanup(4); // only same-store, same-process observed receipts
```

Call only on an idle store. Automatic cleanup tries up to four entries per outer scope, in insertion order. It retains failed entries (up to 128 total); overflow increments a diagnostic counter and leaves the server receipt intact. A different store or process has no such evidence. This set is **not persistent** and must not be used as evidence that the application durably consumed an outcome. No destructor retries. A process killed after observing a receipt can leave it on the server. An operator must reconcile individually using durable application evidence and the existing explicit lifecycle `ack` command; see `REMOTE_LIFECYCLE.md`. Do not clear all receipts based on age, successful ledger checks alone, or a new process's empty local set.

`Operations::metrics`/`prometheus` adds instance counters `receipt_cleanup` (attempts, owner_waits, cas_rejected, uncertain_updates, observed, confirmed_absent, failures, overflow), and gauge `receipt_cleanup_deferred`. The remote lifecycle metrics expose `receipt_ok` and `receipt_conflict` in addition to the total; these are point-in-time gauges, not process history. All normal metrics are redacted; the explicit inventory is sensitive. Multiple stores/processes have independent counters. A new process's zero counters are not a clean bill of health.

## Tests

```sh
python3 experimental/tests/receipts_loopback.py /tmp/gdb-receipts.json
python3 experimental/tests/endurance.py --backend loopback --mode plain --work /tmp/gdb-wire20 --seconds 60 --max-epochs 1 --workers 1 --ops 1 --inject-receipt-cas
python3 experimental/tests/endurance_replay.py /tmp/gdb-wire20
```

The first suite injects faults at the PHP transport boundary for both plaintext and encrypted v8/v9, with the remaining requests sent to an independently signed HTTP simulator. The second injects actual HTTP 412 responses in the simulator for 20 acknowledgement CAS attempts. Permanent exhaustion is a successful *safety test* only if the confirmed result is unchanged and the receipt remains until exact retry. It is not a successful operational workload. Run the endurance matrix with 2, 4, 8, 16 and 32 writers separately for each encryption mode; any residue or unknown outcome fails the operational gate. Do not equate clean ACK replay with complete qualification.
