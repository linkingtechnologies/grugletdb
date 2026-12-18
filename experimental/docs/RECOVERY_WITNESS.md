# Recovery witness and disaster recovery — M12.5

Experimental operator tool; no online anti-rollback guarantee. Supported scope: a single binary S3 v6–v9 backend. The wire/storage formats are unchanged. There is no daemon, external witness service or new mandatory dependency.

## Threat and trust assumptions

A historical valid HEAD can be replayed by a privileged storage actor. AES-GCM authenticates bytes and purpose, not freshness. In v8/v9 replay can lower `object_generation`, invalidating the guarantee that an old DELETE cannot address newly written content. In v7 replay can lose permanent retirements. Replaying a valid revision can also defeat ABA/fencing assumptions. Never restore HEAD, STORAGE_MODE, GCM ledgers, or mutable control objects individually or resume a suspect prefix. S3 versioning is useful for evidence/retention but does not constitute anti-rollback. Do not blindly restore a previous object version. Do not enable lifecycle deletion of live objects.

A witness is an exact reference to a trusted *frozen* state, not a lease, a monotonic counter, a signature, an online admission check or proof of client death. It cannot detect a rollback to the exact witness if subsequent changes were not externally recorded; a malicious service can replay the full expected snapshot. No automatic online rollback prevention is provided. A legitimate commit, checkpoint change, pin lifecycle or GC changes the witness. The SHA-256 digest must be approved and stored independently in a trusted, access-controlled system, not calculated from a suspect witness at verification time. If an attacker can change both evidence and approved digest, the check is meaningless.

## Capture and verify

1. Stop all application and maintenance processes, externally exclude all writers/readers/GC workers and in-flight requests, and keep exclusion enforced. Drain pending requests and reconcile all receipts using `REMOTE_LIFECYCLE.md`; never auto-ack an unobserved result. Release any legitimate maintenance barrier after its operation, without reopening admission at the infrastructure level. No active fence, barrier, intent or registrations are allowed. Confirm the source is trusted before capture.
2. Use a dedicated S3 read-only identity (GetObject for this prefix), trusted regional HTTPS endpoint, correct encryption configuration, and private output directory (`umask 077`). Do not grant DeleteObject or PutObject for this witness identity. KMS/STS operations may still be necessary for credentials and decryption. Keep output and logs private: object IDs, generation and scope are operational metadata. No secret key or raw control tokens are emitted. Never expose the CLI to untrusted input.
3. Set normal `AWS_REGION`, `GRUGLETDB_S3_ENDPOINT`, `GRUGLETDB_S3_BUCKET`, `GRUGLETDB_S3_PREFIX`, encryption environment variables and `GRUGLETDB_S3_RANGE_PACKS` matching the source. Set `GRUGLETDB_S3_WITNESS_VERSION` to 6, 7, 8 or 9. `GRUGLETDB_S3_WITNESS_EXTERNAL_QUIESCENCE=yes` is an explicit operator assertion, not an enforcement mechanism.

```sh
umask 077
export GRUGLETDB_S3_WITNESS_VERSION=9
export GRUGLETDB_S3_WITNESS_EXTERNAL_QUIESCENCE=yes
php experimental/bin/s3-recovery-witness.php capture > frozen-witness.json
# Only after checking exit status and approving this trusted state:
sha256sum frozen-witness.json
# Preserve both the exact bytes and approved digest in independent protected storage.
php experimental/bin/s3-recovery-witness.php verify frozen-witness.json "$APPROVED_SHA256"
```

Capture writes compact JSON without a trailing newline; do not reformat the file. The digest is SHA-256 of those exact bytes. Verify rejects a modified digest, scope, control, or incomplete history. The `control_sha256` within the witness is of `Codec::encode()` of the validated logical control, not the physical encrypted envelope. It is not a secret or cryptographic signature. Traversal covers every retained manifest ancestor reachable from HEAD and checkpoint roots, with full physical and SQL integrity checks, fresh remote reads and a final exact control comparison. The limit is 10,000 distinct manifests, not a partial-success limit. A nonempty frozen source is required. There is no guaranteed time or memory bound beyond the scan limit and existing object limits. No S3 PUT/DELETE is issued by these operations. API users explicitly load `experimental/src/RecoveryWitness.php` after `src/GrugletDB.php`; `RecoveryWitness::capture($db, true)` and `RecoveryWitness::verify($db, $witness, $approvedDigest, true)` also accept a lower history limit.

`exact_frozen_state_verified` means exact observed match under stated assumptions; it never authorizes cutover, a retry, or automatic reactivation. A changed control or read failure is a stop, not an instruction to rewrite HEAD.

## Disaster recovery and cutover (v8/v9)

- Isolate the old prefix, revoke old application and maintenance access and wait for or externally prove termination of in-flight operations. Preserve evidence and backups. If exclusion cannot be proven, do not resume the old prefix. An outstanding DELETE remains scoped to the old prefix; do not reuse it.
- Recover the independently approved portable catalog and corresponding archive/key material from separate protected storage. Verify the archive; reject an unknown catalog, missing archive, key mismatch, missing checkpoint or corrupt object. An integrity check on an untrusted plaintext archive does not prove authenticity. Use the previously trusted catalog digest. Do not trust a fresh witness of suspect storage as a substitute for the pre-incident record.
- Use `PORTABLE_BACKUP.md` to initialize a **new, nonoverlapping, never-used** prefix, restore under external isolation, reconcile uncertain publication without retry, verify retained snapshots and compare business/transaction ledgers. Archive capture requires its own separate maintenance barrier; witness capture does not use or release that barrier. Use a new encryption domain if appropriate; do not reset nonce accounting. No v6/v7 portable restore is implemented by this procedure.
- If verification fails or commit outcome is unknown, stop. Do not infer failed commits from missing transaction IDs after retention. Recover application-level reconciliation records. Obtain explicit independent approval for routing cutover and keep the original prefix isolated. Record a new trusted witness only after validating the destination while externally frozen. No in-place restore, automatic routing switch, RPO/RTO guarantee or automatic retry is provided.

## Release gates

Actual S3/MinIO TLS, IAM/STS/KMS and independent multi-host recovery, long endurance and power-loss tests, independent cryptographic/security review, key-use accounting, verified external exclusion and externally protected backup/witness custody are still open. A witness is a manual disaster-recovery detection control, not remediation of the underlying live rollback vulnerability.
