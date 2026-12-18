# Security policy — alpha candidate

Scope: the alpha is the local profile (`src/`). The S3, AWS KMS and NFS backends are separate, unqualified research in `experimental/`; the notes about them are kept at the end of this policy.

GrugletDB is experimental. Do not deploy it for production, critical or regulated data. No supported production release or independent security audit exists.

## Threat model

AES-GCM protects stored data/metadata against inspection and detects tampering when the key is secret. It does not hide object lengths, counts, equality within one domain or access patterns. It does not prevent deletion, denial of service or replay of authentic historical objects/HEAD. It does not protect RAM, application logs, swap, core dumps, compromised PHP processes or privileged OS users. An unencrypted store has checksums, not adversarial authentication. Use unique master keys per logical database; backups share its domain.

## Operator requirements

- Linux 64-bit, trusted private filesystem directories, existing parent, dedicated service account and umask 077. No untrusted writers, symlinks or shared writable parents. Never expose database paths or credentials to untrusted request parameters.
- Keep key files out of database, archives, source control and logs. New envelope API rejects non-private or non-regular key files; legacy raw key loader is retained for compatibility. Disable display of errors and exception argument logging (`zend.exception_ignore_args=On`). Disable application/ADOdb query debugging for sensitive data.
- For a new encrypted database, explicitly configure the provider; do not treat absent configuration as proof of encryption. Use bound parameters for values and application allowlists for SQL identifiers. SQL execution is not an authorization boundary; limit untrusted query access, request time, memory, result size and transaction size externally. No SQL user/role permissions, isolation from a hostile PHP caller, or full resource quota system.
- Restrict S3 credentials to the intended bucket/prefix; require HTTPS. No deletion lifecycle rules on live data, and no real AWS production validation yet.
- Track aggregate encryption operations across all stores and backups using a given key; the library does not enforce a persistent GCM nonce-use budget. Use a conservative limit well below 2^32 invocations per encryption key. KEK rewrap does not reset the data-key budget. Replace data keys by a separately verified migration procedure (not supplied here).
- Stop workers and serialize key administration. Maintain recoverable backups of the key envelope and KEK in separate secure locations. A retained old envelope plus old KEK still exposes the same master. Do not erase old credentials until restore has been independently verified.

## Reporting

This candidate has no verified public reporting endpoint or security support SLA. Before opening the repository, the owner must enable and test GitHub private vulnerability reporting (or establish another monitored private channel). Once enabled, use the repository Security / Advisories private reporting form, not public issues or pull requests. If no private channel is available, do not disclose the details publicly; contact a known maintainer privately to arrange one. Include version, storage profile, a minimal synthetic reproduction and impact; never send database contents, keys, credentials or sensitive logs. Coordinate disclosure after triage. No bug bounty, response deadline or supported production version is promised. See [maintainer runbook](docs/MAINTAINER_RELEASE.md).

### M9d.2 lifecycle caveats
The optional GCM accounting ledger is designed for a fresh master, one trusted local directory and cooperating writers. It cannot detect restoration of an older authenticated ledger or prevent direct unbudgeted provider use. Never initialize on a previously used key or duplicate/reset the ledger. It counts attempts before encryption and plaintext payload bytes, not a full GCM block bound or envelope-wrapping usage. The old key remains necessary for old backups; migrating current data does not revoke old copies. External master-key resolver is a contract, not a validated cloud key service. See ADR-020.

M9e.1 packed mode still authenticates complete immutable objects before extracting individual blocks. No unauthenticated Range GET or per-block encryption is implemented. GCM reservation batches are local, conservative charging before use, not a distributed nonce/usage service: reserved capacity is nonrefundable and process-local; inherited reservations are discarded on fork. Do not reset or restore an older ledger; accounting cannot prevent bypass or rollback. Older runtimes must not access new v3 databases. No independent audit or real power-loss certification.

### M9e.2 range read caveats (supersedes M9e.1's full-read-only statement)

New encrypted S3 v2 prefixes with GDR1 use independent AES-GCM frames and authenticated descriptor block digests. A partial read verifies only fetched frames and selected block, not outside corruption or complete pack header. Use full integrity_check for physical verification. The format does not protect against rollback, denial of service or hostile administrators. Plaintext checksums do not provide adversarial authentication. The storage marker is administrative: never change it in place. Frame encryption consumes one GCM invocation per chunk; budget reservations remain local and must be charged for all uses of the same key. No distributed nonce ledger or independent cryptographic audit. Require GDE1-compatible encryption provider, unique master domain, trusted prefix, HTTPS, no deletions, and no old-runtime access. See ADR-022.

### M7.1a remote cache and credentials

Optional cache stores physical S3 payloads (ciphertext for encrypted stores); validate every hit by object identity or authenticated range digest. Never cache mutable HEAD or use cache as authorization or durability evidence. A valid cached copy can mask remote deletion/corruption during routine reads. Integrity checks, archive capture, snapshot backup, rekey and commit reconciliation bypass the persistent cache. Use a private, dedicated trusted directory, same quota for all sharing processes, separate cache scope for each origin and security principal. Plaintext cache contents are sensitive. Clear/discard caches on access revocation or identity changes; no guarantee of secure erasure on SSD. Do not store KEKs, master keys or AWS credentials in cache. Credential callback must acquire authorized short-lived credentials securely, and fails closed before expiry; no actual STS/KMS integration or remote GCM budget. No untrusted filesystem paths, remote deletes, external HEAD overwrite or rollback; see ADR-023. No independent cloud or security audit.

## M7.1b remote coordination

Trusted cooperating writers only; fencing is not an authorization system or anti-replay mechanism. No automatic timeout/takeover. Never roll back the mutable control object, never delete live remote objects or apply lifecycle deletion, and do not mix legacy runtimes with v3 prefixes. A crashed coordinator requires CAS revocation using exact epoch/token and reconciliation of any uncertain transaction IDs. Explicit pins are not reader leases.

## M7.1c remote queue

Dedicated v4 prefix, trusted cooperating clients only. Queue requests contain reads/writes; encrypted databases store them encrypted, plaintext databases do not. Submission can outlive a client and is not automatically cancelled on disconnect. Never reuse IDs after terminal acknowledgement. Protect operator status output (internal tokens) and use only exact token/epoch revocation. No automatic expiry, distributed crypto budget or independent cloud/security audit. A registered reader root is not comprehensive protection for all clients; remote storage remains append-only. Never infer delete safety from the inventory. See ADR-025.

### M7.1d distributed maintenance

Automatic transaction pinning is optional and not comprehensive; no reader expiry or remote object deletion is authorized. A crashed coordinator can hold the owner fence; there is no automatic revocation, so reconcile ambiguous results by reading the control record. No new cryptographic primitives or cloud credentials clients.

### M9f reliability qualification

GC CLI returns busy/exit 2 on commit-lock contention during open or head lookup; no lock or identity validation is bypassed. A busy response alone is not evidence that the supplied key is valid. Actual isolated tmpfs ENOSPC tests exercised the distinction between prepublication failure and uncertain outcomes after publication. Always reconcile `UnknownCommit` before retry; retained history constrains certainty. Process SIGKILL is not power-loss testing. Raw error logs may contain local paths; limit exposure. No independent audit, real cloud qualification or 24-hour stress completed.

### M7.2 cloud and maintenance caveats

STS/KMS are native experimental clients validated only against loopback protocol simulators. Use trusted regional HTTPS endpoints, reviewed IAM and KMS key policies and ephemeral credentials. KMS ARN and encryption context must match exactly; context is not secret and may appear in audit logs. The decrypted master exists in PHP memory; KMS revocation does not erase it. No distributed GCM ledger or full SDK credential chain, KMS rewrap or independent crypto review. Never combine local and KMS key configurations, never expose test seams to untrusted callers. Keep wrapped keys privately backed up, separate from storage. Do not permit automatic deletion or lifecycle expiration on live prefixes. See CLOUD_QUALIFICATION.md and ADR-028.

### M10 identity
Public aliases do not change encryption, transaction or storage formats. Legacy labels and environment variable names remain intentional. No new security certification. A private disclosure channel must be configured before public launch.

### M11.2 hardening boundaries

See [threat model](docs/THREAT_MODEL.md) for concrete limits, trust boundaries and exclusions. SQL token/value/result budgets, local object size and file type checks and metadata validation are defense in depth. They are not authorization, race-free filesystem confinement or a general resource quota. Older versions can accept inputs this release rejects. No cryptographic primitive, key derivation or persisted format has been changed. GDR1 mutation tests support implementation-level validation only; an independent cryptographic review remains required.


## Experimental remote v8

Generation-aware physical IDs have a 192-bit derived digest (generic collision work ~2^96), full logical 256-bit content digest unchanged; conditional reuse verifies exact bytes. No independent review. Monotone control high-water mark is a safety invariant; do not roll back HEAD, restore old control versions, reuse a prefix, let clients bypass writer admission or enable lifecycle expiry. Separate maintenance credentials, qualify conditional DELETE externally. Persistent S3 cache and unqualified legacy backup/migration paths are rejected. Disposable isolated test data only. See `experimental/docs/REMOTE_GC_V9.md`.

## M12.5 — Current security and recovery clarification

Authentic HEAD replay (including generation rollback in v8/v9) is reproducible even with encryption. Do not restore mutable control in place. The optional recovery witness (`experimental/docs/RECOVERY_WITNESS.md`, Source Edition) checks an exact externally frozen state against an independently approved digest; it does not prevent live rollback or prove external isolation. v7–v9 GC remains experimental, with strict operator controls and no application DeleteObject permission. See [M12.5](docs/history/milestones/M12.5.md) for open critical gates.

## M11.7 offline remote maintenance clarification

All historical no-delete restrictions remain in force for normal/online operation. The sole new experimental exception is explicit offline orphan collection under externally enforced exclusive maintenance, exact fence and verified plan on queued S3 v4 binary stores. Never grant deletion to application identities or permit lifecycle deletion. Confirmation flags and digest are not authorization or proof of exclusion; stale writers can upload under the fence. See `experimental/docs/REMOTE_GC_V9.md` for prerequisites, conditional DELETE qualification, backup, and recovery. No online GC, history pruning, or actual service validation.
