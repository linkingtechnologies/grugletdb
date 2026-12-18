# M11.8 — Experimental generation-aware portable backup and restore

**Experimental. Only disposable data.** Supports S3 v8/v9 binary LSM (including packed/framed objects), via a separate local content-addressed archive. This is offline capture and isolated-prefix restore, not incremental backup or in-place rollback. No remote DELETE, cutover, automatic fence release or automatic retry is performed. Real S3/MinIO qualification remains outstanding.

## Safety prerequisites

- Stop source application clients and maintenance tasks, exclude protocol-bypassing clients through infrastructure controls, drain reader/writer registrations, queue, receipts and GC intent. Acquire the source GC barrier using the appropriate v8/v9 CLI and keep it throughout capture. Do not clear abandoned registrations by editing HEAD.
- Reserve a new local directory (private permissions; durable filesystem). Its HEAD points to an archive catalog, not a database manifest. Do **not** open it as a live database or use legacy backup/GC on it. Copy the entire closed directory and preserve its encryption keys separately. Protect the archive from deletion/tampering. Do not use shared/untrusted writable directories.
- Use a fresh, never previously used destination prefix, nonoverlapping with the source, reserved solely for restore; no other client or GC worker may access it until verification and manual cutover. The CLI confirmation is an operator attestation, not IAM enforcement. Never reset HEAD, reuse a retired prefix, or replay a prior generation counter.
- If source or archive is encrypted, its downstream copy must also be encrypted. Separate keys/domains are supported. Configure remote keys using normal `GRUGLETDB_KEY_FILE` / envelope / KMS variables; local archive keys with `GRUGLETDB_ARCHIVE_KEY_FILE`, or `GRUGLETDB_ARCHIVE_KEY_ENVELOPE` + `GRUGLETDB_ARCHIVE_KEK_FILE`, optionally `GRUGLETDB_ARCHIVE_GCM_BUDGET`. Key files must be outside the store; retain keys securely and independently. The code decrypts and re-encrypts data in process memory; do not capture process dumps.

## Example commands

Set normal AWS region/credentials, endpoint, bucket, source prefix, source encryption and `GRUGLETDB_S3_PORTABLE_VERSION=9` (or `8`), `GRUGLETDB_S3_GC_TOKEN` to the operator's 32-hex token, plus the required confirmation of the respective GC CLI. Acquire barrier with `php experimental/bin/s3-gc.php acquire` (or v8). Record its epoch securely. After satisfying external isolation:

```sh
export GRUGLETDB_S3_PORTABLE_OFFLINE_CONFIRM=yes
php experimental/bin/s3-portable-backup.php capture /secure/archives/archive-001 "$EPOCH"
# OR capture with an explicit retention suffix (at least 100 manifests; older pins extend it):
# php experimental/bin/s3-portable-backup.php capture /secure/archives/archive-001 "$EPOCH" 100
php experimental/bin/s3-portable-backup.php verify /secure/archives/archive-001
```

Record the returned `catalog` identifier independently and verify the archive. Release the source barrier only using the appropriate GC CLI once capture is confirmed and the source may safely resume. For migration/cutover rather than point-in-time recovery, keep source isolated and fenced until destination verification and routing change; otherwise subsequent source writes will not be included.

Configure destination prefix and encryption (same or new domain), choose version 8 or 9. Archive encryption settings remain unchanged. After confirming the prefix has never been used and contains no other client data:

```sh
php experimental/bin/s3-portable-backup.php init-destination
php experimental/bin/s3-portable-backup.php restore /secure/archives/archive-001 "$CATALOG"
php experimental/bin/s3-portable-backup.php reconcile /secure/archives/archive-001 "$CATALOG"
```

Verify application queries, checkpoint IDs using the mapping, integrity, and that writer registrations are drained before routing traffic. `restore` reports the map from archive IDs and original source IDs to destination IDs. The source remains untouched. `reconcile` recomputes expected destination generation-1 IDs without writing remote objects; `published_verified` is only evidence that the copy is published and matches the archive, not permission to bypass isolation or ignore unresolved writer registrations. `not_observed` does **not** authorize retry. Keep an uncertain prefix isolated, never reuse or reset it. Use a different fresh prefix for a subsequent explicitly approved restore after investigation. No deletion of the abandoned prefix is authorized by this tool.

## Format and consistency

Archive format `grugletdb-portable-archive-v1`; existing v8/v9 storage markers/control formats unchanged. Local catalog contains source protocol, source HEAD, remapped HEAD, original-to-archive snapshot map, checkpoint names/creation times/remapped IDs, omitted count and boundary flag. The catalog identifier is content-addressed (keyed for encrypted archives), not a digital signature. Protect the approved catalog ID independently. Max 10,000 scanned manifests; local disk and memory capacity must accommodate the full selected chain and ID maps. A checkpoint earlier than the requested retention extends the suffix; oldest retained manifest records `history_truncated=true` when needed. Full retained history, tx/txs and time_us remain intact. Missing transaction IDs under retained-history protocols return unknown. Raw block/pack payloads are copied exactly, typed references in run descriptors and manifest formats 1/2/3 are remapped; no global string replacement. All retained states undergo physical and SQL integrity checks and exact visible key/value comparison during both capture and restore. New HEAD and all checkpoint roots publish in one conditional control update under admitted writer; destination must be empty, generation 1 and epoch 0, with no competing registration. Operator isolation remains required even if CAS succeeds. No queue or reader state is copied.

## Qualification

`python3 experimental/tests/portable_backup_loopback.py /tmp/m118.json` uses PHP CLI and Python botocore (independent SigV4 validation). `sh tools/test-core.sh` runs local smoke/regression. No real cloud, KMS restore qualification, ADOdb official package, long history/large database stress, power-loss archive qualification, migration from v1-v7, arbitrary nonbinary engines, archive incrementals, automatic archive GC, restore in-place, online capture, or automated cutover. The legacy maintenance paths remain disabled for v8/v9; only this explicit portable format is supported here.
