# M11.5 — NFSv4.1 / Amazon EFS qualification procedure (experimental)

**Status: not qualified on real NFS or EFS.** This is a functional qualification harness, not a deployment certification. A local control run or syscall emulator never establishes network filesystem correctness. A successful two-client run is necessary but not sufficient for production use.

## Design requirements and restrictions

GrugletDB executes transactions on each client, without a database daemon. All processes must cooperate through the same stable advisory lock files and see the same HEAD, objects, checkpoint catalog and queue. `LocalStore` assumes reliable shared/exclusive `flock`, coherent opens, atomic same-directory rename, file and directory fsync, and a readable, sync-capable ancestry at initialization. The preflight requires Linux NFSv4.1, hard mounts, close-to-open enabled, `local_lock=none`, and writable storage. It rejects NFSv3, soft/softerr/softreval, nolock, nocto and local-only locking. This intentionally narrow qualification policy is not a general statement that other NFS configurations never work.

Use a dedicated non-production NFS export or EFS filesystem/access point, synthetic data only, same POSIX identity and permissions on both clients. Provision the mount and a private writable scratch parent first. All database subdirectories must reside on the same filesystem; no nested mounts, symlinks, external mutation, lifecycle deletion, or lock-file replacement. On EFS prefer the AWS mount helper with TLS, the recommended hard NFSv4.1 settings and an isolated access point. Confirm that the actual mount matches the expected service and account; the script cannot attest AWS identity or encryption in transit. Verify the same filesystem independently (EFS ID or export identity); mount source strings can differ when local TLS proxies are used. Do not mount over an existing directory containing live databases.

The fixture checks close/reopen after rename with both clients, but this is not proof of coherent cache behavior for all workloads. `clearstatcache` only clears PHP caches, not kernel NFS caches. Test real cache behavior, including negative dentries and directory enumeration, under target mount settings. Do not casually add `noac`, `actimeo=0` or `lookupcache=none` to a production mount; measure their impact and requalify each configuration. EFS documented close-to-open semantics and advisory locks do not provide a database transaction protocol.

## Prerequisites

Two independently booted Linux hosts (not merely two containers or processes on one host), identical GrugletDB release, identical absolute checkout and scratch parent paths, PHP >=8.3 64-bit CLI (OpenSSL with `php -n`, POSIX extension with ordinary `php` for the process-kill fixture), Python 3, util-linux `findmnt`, GNU `timeout`, OpenSSH. SSH public-key access and host key verification must be configured; the harness does not modify SSH settings or provision infrastructure. GCC/cc and glibc are required only for the local syscall emulation. No AWS credentials are needed by the tests. Do not run as root on a live mount. Review mounts and free space before executing; the suite writes and deletes only its generated `m115-<random UUID>` child.

Example on host A, after copying the release to the same absolute path on both hosts and verifying the mount manually:

```sh
cd /opt/grugletdb
findmnt -T /mnt/efs/qualification -o FSTYPE,OPTIONS,SOURCE,TARGET
ssh tester@host-b 'findmnt -T /mnt/efs/qualification -o FSTYPE,OPTIONS,SOURCE,TARGET'
python3 experimental/tests/nfs_qualify.py --root /mnt/efs/qualification \
  --peer tester@host-b --ops 250 --timeout 900 \
  --output /tmp/grugletdb-m115-efs.json
```

Run once on dedicated NFSv4.1 and separately on real EFS, preserve evidence and mount/runtime details. `--ops` is per writer per encryption profile; four writers (two per host) run per profile. Data is intentionally synthetic; encryption keys are deterministic test-only values derived from the run ID and held in local temporary files, **not secret**. Never reuse them in real applications. `--timeout` bounds individual commands, not the entire campaign. A hard mount can leave tasks blocked in uninterruptible I/O even after a timeout or SIGKILL; do not assume timeout implies termination or that it is safe to remove the directory. Inspect both hosts before cleanup. The report retains the scratch path and potentially private host/mount metadata; sanitize before sharing. Scratch remains for investigation and is not automatically deleted by the harness. Remove it only after confirming all processes are stopped on both hosts.

Local control:

```sh
mkdir -p /tmp/grugletdb-m115
python3 experimental/tests/nfs_qualify.py --root /tmp/grugletdb-m115 \
  --local-control --ops 30 --timeout 180 --output /tmp/grugletdb-m115-local.json
python3 experimental/tests/nfs_preflight.py
python3 experimental/tests/nfs_faults.py
```

Run without Python optimization (`-O` or `PYTHONOPTIMIZE=1`); the independent historical serial replay uses assertions. The local control deliberately bypasses the remote mount/host preflight, but must never report a two-client pass. The report records boot identity, kernel, PHP version, source digest, filesystem and mount options. Test data and ACKs are verified in memory; the report contains counts rather than all transaction records. Retain the synthetic fixture for forensic review.

## Acceptance checks

- Distinct boot IDs, identical runtime source digest and PHP version, explicit mount policy, shared random marker verified both directions. These are basic checks, not cryptographic attestation.
- File fsync, atomic rename, directory fsync and reopened data equality both directions. Shared and exclusive flock matrix both directions, release and reacquisition.
- Stale transaction must conflict; a live reader preserves its snapshot during peer update and compaction; GC must return busy until the reader releases its maintenance lease. Named checkpoint remains readable.
- SIGKILL at before/after HEAD rename and after group publication. Peer reconciles transaction status through a durable barrier. Before rename the test value must be absent; after rename the value must be visible and the transaction committed. Process kill is not server crash or loss of stable storage.
- Plain and AES-GCM SQL transfers; exact ACK equality, independent version-DAG serial replay, balances and index integrity on both clients; post-compaction/GC snapshot checked again. An additional snapshot is submitted during the workload but may complete before/after all transfers (report records number of observed rows); the explicit KV pin test guarantees overlapping reader/writer lifetime.
- Local syscall shim separately enforces writable exclusive flock, injects a successful rename followed by EIO for HEAD/checkpoint/request publication and an EIO before queue publication at request fsync. No real NFS RPC traffic is generated by the shim.

Expected final status `PASS_TWO_CLIENT_FUNCTIONAL` only if all checks pass and the mount and host checks pass. `PASS_LOCAL_CONTROL` means local only. `FAIL` is not a pass, even if some individual cases succeeded; inspect the retained report. A missing/incomplete report is also not a pass.

## Open gates before production

| Gate | Required evidence |
|---|---|
| Real NFSv4.1 / EFS functional | Two independent clients, actual target mount, both modes, repeated runs. |
| Network failure and NFS lock reclaim | Isolated authorized lab: test partition, disconnect/reconnect, client reboot, server restart/grace period; independent witness of every ACK, no concurrent writer after lock loss. |
| Uncertain rename / cache | Real-server retry behavior, negative lookup visibility, directory enumeration and cross-client queued requests, stale handles; validate all configurations separately. |
| Durability | Independently retained witness, actual server/storage failure where feasible, restore verification. SIGKILL and successful fsync alone do not prove physical persistence. |
| Sustained workload | 24-hour growing workload, repeated contention, long-lived snapshots and group queue churn; account for ACKs, p50/p95/p99, EFS throughput, IOPS, billing and request-sync overhead. |
| Security and encryption | Separate test of shared GCM budget ledger, nonce usage limits, identity and least privilege, encrypted backups and restore; plain AES-GCM fixtures do not qualify distributed budget accounting. |
| Incident procedures | On lock loss, EIO, uncertain commit or mount failure, quiesce all clients and destructive maintenance, reconcile durable history and independent witnesses, verify backup/restore. Do not blindly replay a transaction. |

Do not enable online distributed GC until its dedicated M11.7 qualification. The functional GC test only demonstrates the advisory lock protocol on a disposable directory; it cannot establish safety under partition, lock loss or server recovery. No fencing proof or external consensus mechanism is introduced here. If the required filesystem guarantees cannot be established, retain local-only operation or design a separately qualified storage/coordination adapter rather than weakening them.

## References (technical documentation, no donor code copied)

- Linux `flock(2)`: https://man7.org/linux/man-pages/man2/flock.2.html — NFS whole-file locking and writable descriptors.
- Linux `rename(2)`: https://man7.org/linux/man-pages/man2/rename.2.html — NFS lost-reply ambiguity.
- Linux `nfs(5)`: https://man7.org/linux/man-pages/man5/nfs.5.html — caching, hard mounts, locking.
- Amazon EFS features: https://docs.aws.amazon.com/efs/latest/ug/features.html
- Amazon EFS recommended settings: https://docs.aws.amazon.com/efs/latest/ug/mounting-fs-nfs-mount-settings.html
- Amazon EFS performance tips: https://docs.aws.amazon.com/efs/latest/ug/performance-tips.html

M12.2 adds a separate [real NFS/EFS lab runbook](NFS_EFS_LAB.md) with an opt-in network-partition and client-reboot harness. Actual infrastructure and disruptive scenarios remain unqualified.
