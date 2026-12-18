# GrugletDB endurance and fault qualification (M12.4)

Experimental only. Use synthetic data, new directories and dedicated test endpoints. Never point these runners at an existing database or use their deliberately synthetic encryption keys for real data. No production certification, remote teardown or automatic repair is implied. Read `NFS_EFS_LAB.md`, `S3_MINIO_LAB.md` and `REMOTE_LIFECYCLE.md` first. AWS requests, retained objects, archives and infrastructure can incur charges. Set service quotas/budget alerts and operator-approved limits before a long run; a billing alert is not a hard cap. No deployment is performed by this package.

## Persistent local workload

Use the existing independently replayed M9f.2 runner (full Source Edition). Choose seconds = 3600, 86400, or 259200 for 1, 24, or 72 hours. Each epoch resets the logical ledger after verified capture/restore, while preserving the database directory. This exercises account balances, transaction ordering, concurrent capture, final capture and local GC. The time limit is checked between epochs, not a hard wall-clock deadline.

```sh
python3 tests/storage/soak.py --work /tmp/gdb-local-plain --mode plain --seconds 3600 --workers 8 --ops 500
python3 tests/storage/soak.py --work /tmp/gdb-local-encrypted --mode encrypted --seconds 3600 --workers 8 --ops 500
python3 experimental/tests/endurance_replay.py /tmp/gdb-local-plain /tmp/gdb-local-encrypted
```

The local runner uses a synthetic key file; keep its private work directory protected. A short PASS is not a 24h pass. Preserve the compressed ACK/final-state evidence and report. This harness reports elapsed times, conflicts and storage after GC; no new local per-transaction latency instrumentation was added.

## Persistent S3 v9 workload

```sh
python3 experimental/tests/endurance.py --backend loopback --mode plain --work /tmp/gdb-loopback --seconds 30 --max-epochs 3 --workers 2 --ops 4
python3 experimental/tests/endurance_replay.py /tmp/gdb-loopback
```

The loopback control requires Python botocore solely to independently verify SigV4, not a new engine dependency. Each run creates a random M12.3 namespace and exactly one persistent workload database. Each epoch creates one known orphan, acquires a barrier, computes the mark plan, prepares a v9 intent, launches gated independent PHP writers, sweeps the orphan, collects ACKs and finishes the intent. All SQL rows and the historical seed checkpoint are verified. No retry on UnknownCommit. Only explicit Conflict is retried by workers (bounded). Each epoch records counts of writers/readers/queue/receipts/fence/intent and stops on residue. A report failure retains completed ACK and observed row evidence. No automatic cleanup or recovery of an unexpected leftover is performed.

Every `--backup-every N` epochs (default 2; 0 disables), take a portable archive under an exclusive barrier, restore to a fresh prefix, compare exact rows and checkpoint. Every `--crash-every N` epochs (default 2; 0 disables), start a known isolated child that registers a reader and writer, wait until registration is complete, SIGKILL and join it, observe the abandoned registrations, then use lifecycle recovery only for that deliberately killed child after all workload processes have joined. Recheck all rows. This is not a general client-death detector and is not an in-flight network fault test.

Use a new private work directory for each run. For real endpoints, configure M12.3's dedicated test bucket and credentials, `GRUGLETDB_M123_CONFIRM=disposable-synthetic-only`, `GRUGLETDB_S3_TEST_ROOT=qualification`, regional HTTPS for AWS, or HTTPS for MinIO. For example, after M12.3 provisioning and endpoint qualification:

```sh
python3 experimental/tests/endurance.py --backend aws --mode encrypted --work /secure/evidence/gdb-aws-1h --seconds 3600 --max-epochs 1000 --workers 4 --ops 25 --backup-every 20 --crash-every 10 --timeout 900
```

Use `--backend minio` for the MinIO lab. The runner is single-host; a remote endpoint is not a multi-host qualification. Monitor the actual provider identity, IAM, costs, and TLS externally. Local simulator reports only actual simulator GET/PUT/DELETE counts, 412s, object count and stored bytes (including backup destination and control records). These are not provider billing metrics. Optional `replay.py --get-per-1000 X --put-per-1000 Y --delete-per-1000 Z` computes a cost illustration using your input prices; it excludes storage, transfer, KMS, request classification and actual billing treatment. No current prices are bundled. PHP peak allocated bytes are not process RSS. Latencies are measured in each PHP worker, including conflict retries; throughput is per workload phase including sweep and collection, not whole-run TPS. Worker-alive count is evidence of overlap in process lifetime, not proof of exact simultaneous server-side operations.

`PASS_SHORT_CONTROL` means a selected short run; `PASS_SELECTED_DURATION` means the requested >=1h duration was reached with all completed selected checks passing; it does not mean infrastructure certification. `INCOMPLETE_EPOCH_CAP` (exit 2) means a long run hit its maximum epochs first. `FAIL` (nonzero) preserves evidence; do not retry an uncertain write. Duration is checked at epoch boundaries, so a long epoch can overrun it. Full history is retained; mark scans all history, backup is capped by the engine's 10,000-manifest limit and the seed checkpoint can extend retention. Archive and restore storage grows; monitor and stop early if needed. No automatic removal of archives or remote prefixes. The loopback server stores objects in memory, so a 24/72h loopback is not a storage-scale test.

### Deterministic receipt contention control

```sh
python3 experimental/tests/endurance.py --backend loopback --mode plain --work /tmp/gdb-receipt-fault --seconds 10 --max-epochs 1 --workers 1 --ops 1 --inject-receipt-cas
python3 experimental/tests/endurance_replay.py /tmp/gdb-receipt-fault
```

In alpha.25 the first command failed after 20 injected HTTP 412s. From alpha.26, the transient fault is expected to pass: the client confirms the commit, retries the exact receipt and drains it, then verifies maintenance. The fault is restricted to plaintext loopback. `experimental/tests/receipts_loopback.py` also tests v8/v9, encrypted/plain, ambiguous cleanup updates and exhaustion using a transport shim. A permanent fault must retain the receipt and must never lead to a replay of the application transaction. For any unexpected residue, stop, preserve evidence and use explicit transaction-level reconciliation per `REMOTE_LIFECYCLE.md`. Do not indiscriminately acknowledge receipts or revoke a live client. See `RECEIPT_CLEANUP.md`.

## NFS/EFS repeated qualification campaign

```sh
python3 experimental/tests/nfs_campaign.py --root /tmp/gdb-scratch --work /tmp/gdb-nfs-control --local-control --seconds 60 --max-rounds 1 --ops 8 --fault-every 1
```

Root must already exist, work must be a new directory. Each round creates fresh synthetic databases with M11.5's exact ledger checks, not a persistent NFS endurance test. Set `--seconds 3600`, `86400` or `259200`, and an appropriate `--max-rounds` for the target. For the real M12.2 lab, replace local control with `--peer ubuntu@CLIENT_B_PRIVATE_IP --confirm-disposable-lab`. Real network/reboot faults require the additional `--enable-network-and-reboot` and `--fault-every N`; do not use on any production/shared host. M12.2 restricts disruptive tests to the lab mount/IP range and schedules firewall rollback before the fault. The harness stops on any failed round, insufficient disk space or child failure, and reports incomplete long durations when the round cap is reached. It retains scratch directories and reports; external cleanup is required. No NFS real endpoint or remote disruption was tested for M12.4.

## Release gate

Run all supported modes for the selected duration, verify every ACK independently, record all unknown outcomes without replay, require clean operational state after successful clients leave, verify restore and historical snapshots, and review actual provider metrics/cost. A single residual receipt is a failed operational gate. Require real multi-host NFS/EFS and S3/MinIO, network/power failure tests, 24–72h stability, and the still-open packaging and security qualifications before promoting to beta. An exhaustion control is expected to retain the receipt while passing its explicit safety assertions; it must never be counted as a positive endurance pass. The 20-CAS transient fault control is expected to pass from alpha.26.
