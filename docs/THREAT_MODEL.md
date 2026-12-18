# Threat model — GrugletDB

This is an internal engineering review, not a penetration test, a security certification or approval for production. The supported runtime is embedded in the application's process. SQL is not a security or authorization boundary, and callers can use lower-level APIs directly. Treat all application and administrator code, PHP extensions, storage directory ancestors, mount configuration and key-management operations as trusted.

## First Beta boundary

The [intended first Beta](SUPPORT_MATRIX.md#first-beta-boundary) assumes a trusted application process and a trusted private local directory. It would claim detection of accidental corruption within the limits below, not protection against someone who can write the storage. Encryption is experimental: its controls are implemented and regression-tested, but not independently reviewed. The remote backends, and the rows and sections about them, are outside the claim. No independent security review has been done; the Beta would declare that, and a production claim would require one.

## Assets, trust boundaries and controls

| Boundary | Assets / risk | Implemented control | Residual risk |
|---|---|---|---|
| SQL text / bind values | Allocation amplification, excessive work, unauthorized operations | Closed AST interpreter, binds, expression/token budgets, bounded expansion and SELECT materialization | No SQL user/role model; no complete CPU, memory, transaction or query quota. Huge supplied parameters, many statements, joins, writes, aggregates, sorting and DISTINCT can still use resources. Use application allowlists and process/request isolation. |
| Immutable object | Incorrect reads, malformed headers, lengths and directories | Content hash or keyed HMAC plus authenticated encryption, bounded row/block lengths, run-directory checks, whole-object integrity scan | Plain hashes are not adversarial authentication. A party able to construct an internally consistent plaintext database can change data. Structural checks cannot verify Bloom correctness, all logical constraints or all unseen data during point reads. |
| Local filesystem | Symlinks, special files, oversized objects, local tampering | Selected final-component type checks (`lstat`); object length guard; regular-file operational policy | Not race-free: `lstat` then open is subject to TOCTOU, ancestors and aliases can be redirected, hardlinks and concurrent hostile writers are not isolated. Backup/catalog/key/cache paths have not all been hardened in this increment. Trusted private paths are mandatory. |
| Local publication | Ambiguous commits, failure recovery | Directory barriers, commit locks, immutable objects and reconciliation | Real device writeback errors and physical power-loss remain unqualified. |
| Remote HTTP / S3 | Transport manipulation, stale HEAD, object corruption | TLS, SigV4, conditional updates, ETag fencing, authenticated Range frames | No actual AWS/MinIO qualification. Malicious storage can withhold or replay authentic objects/HEAD. Distributed GC, quota and partition testing are incomplete. |
| Encryption domain | Disclosure, forged data, nonce misuse | OpenSSL AES-256-GCM; HKDF-separated encryption and identity keys; context-bound AAD; HMAC identity; optional local GCM budget | No independent cryptographic audit; no anti-rollback service, distributed nonce accounting, secure memory erasure, or protection of RAM, logs, swap, core dumps or compromised processes. Metadata sizes, counts, equality and access patterns can leak. |
| Supply chain | Compromised distribution or donor code | Source attribution, exact archive hashes, reproducible tests, release manifest | Hashes alone are not signatures or an independent legal/security review; no signed release or security disclosure infrastructure yet. |

## Input bounds (not a general memory budget)

- SQL text remains limited to 1 MiB, no NUL; new token consumption ceiling 32,768 (count includes parser token takes). Existing recursive expression depth 100 and flat operator chain 100 remain.
- `concat` (`||`), `replace` expansion and `hex` output: reject predicted output above 16 MiB before allocating it. This is not a universal bound on input values. Text operations that create per-character PHP arrays (`trim`, text `substr`, `length`) reject inputs above 1 MiB of the string being processed; Blob substring uses byte slicing. Byte limits are measured on encoded byte strings, not Unicode character counts.
- GRS1 row encoder: maximum 16 MiB including header/tags; existing maximum 2,000 fields. Existing GDB3 record value limit is 16 MiB. Strict JSON tagged defaults reject noncanonical integer/real/base64 representation. No on-disk encoding change.
- Simple SELECT materialization: estimated cumulative 32 MiB for projected values, order keys, row overhead and unique DISTINCT keys. A separate per-row check precedes retention; this is conservative accounting, not exact PHP RSS measurement. Existing advanced SELECT/subquery budgets remain. Intermediate evaluation can still allocate memory, and aggregate execution, scan work, write sets and expression caching are not comprehensively limited.
- Local object ceiling: 67,108,832 logical bytes (aligned with S3's existing limit), 67,108,864 physical bytes for encrypted objects. `HEAD` read limited to 256 bytes; `STORAGE_MODE` reads bounded to 257 bytes, exact marker comparison. This can reject previously accepted large local objects; existing data should be checked and backed up before upgrade. Generic provider envelopes must fit the physical limit. Checkpoint/catalog parsing remains a residual resource risk.
- Run directory checks: lowercase even-length hex key bounds (up to 1 MiB decoded key), non-overlapping ordered ranges, run/block bounds consistency, positive count at least block count, Bloom encoding/decoded size (8 bytes..1 MiB), existing pack offset/length checks. A full integrity check remains necessary to compare directory/Bloom against actual contents.

## Crypto review scope

The GDR1 tests call the actual frame codec using a synthetic key and isolated fixtures. AAD binds logical object ID, total plaintext size and frame index. Frame bit flips, truncation and wrong logical object IDs are rejected in the tested cases; previous HTTP range suite also tests swapped frames and response contract violations. No cipher or protocol changes were made. Random nonces, cross-domain key use, budget rollback, replay, availability and exposure outside storage require independent review. Authentication of a selected range does not authenticate unread frames until a full verification.

## Operator requirements and release gates

Use a dedicated service account, private trusted directories and `umask 077`, private keys outside databases and archives, TLS and least-privilege S3 credentials. Disable error display/debug logging, impose OS/PHP request and resource limits, reject arbitrary user SQL, and treat unknown commit outcomes as unknown until reconciled. Use verified backups and integrity checks. Legacy raw key loading remains for compatibility and is not equivalent to the hardened private key-envelope loader. No automatic unsafe repair is attempted.

Before production: independent audit and remediation, coverage-guided and long-running fuzzing (including schema AST, legacy engines, backup/control formats, transport and cache), complete resource quotas, filesystem race-safe architecture where adversarial paths are needed, physical durability qualification, long-duration runs, supported PHP-version matrix, real cloud qualification for distributed profiles, and a disclosure process. See SECURITY.md and release checklist.

## Distributed rollback and disaster recovery

Replay of an authentic HEAD is a demonstrated negative control across v6–v9. In v8/v9 even a post-GC generation can be rolled back; never resume a rolled-back prefix. The read-only external frozen-state witness detects differences from an independently trusted reference, not live rollback, client death or a rollback to the exact approved state. See recovery witness (`experimental/docs/RECOVERY_WITNESS.md`, Source Edition) and [security findings](history/milestones/M12.5.md). Independent storage policy, isolation, key usage accounting, review and real fault qualification are mandatory open gates.
