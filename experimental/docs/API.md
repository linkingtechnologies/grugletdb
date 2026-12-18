# Experimental distributed API

## S3 and encryption

`S3Store`, `S3HttpTransport`, `S3Signer`, `AwsCloudConfig`, `Aes256Gcm`, `KeyEnvelope`, `GcmBudget`, `AwsKmsMasterKeyProvider` are available after loading `experimental/distributed.php`. Remote mode options and credentials are described in CLOUD_QUALIFICATION.md; use only isolated experimental prefixes. Use `GRUGLETDB_*` configuration variables. Use `bin/grugletdb` or `bin/grugletdb.php` for local maintenance. Development harnesses may require their documented prefix. The S3 and KMS commands are under `experimental/bin/`.

### M12.4e — Request amplification

`S3Store(..., requestOptimization: true)` (default) combines fresh writer/GC safety observations for CAS and PUT and deduplicates reads within v9 publication validation. `false` restores the separate validation reads; adaptive polling is independent. See [request amplification](REQUEST_AMPLIFICATION.md) for invariants, counters, benchmark reproduction and limitations.
