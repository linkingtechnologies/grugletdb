# Remote backends (experimental)

S3, AWS KMS and shared-filesystem (NFS) support. **EXPERIMENTAL: not production-qualified and outside the first-Beta claim** (see [support matrix](../SUPPORT_MATRIX.md)). No real AWS, MinIO or EFS validation has been done; tests run against signed loopback simulators. Use only disposable data and dedicated test prefixes.

The classes live in `src/Remote/` (namespace `GrugletDB`) and are loaded on first use by `src/GrugletDB.php`, so the local profile pays nothing for them. `src/Remote/Remote.php` loads them eagerly.

```php
require '/path/to/grugletdb/src/GrugletDB.php';
$store = new GrugletDB\S3Store(/* see examples/s3.php */);
```

| Path | Content |
|---|---|
| `src/Remote/` | S3 store, SigV4 signer, cache, queue, garbage collection, remote maintenance, portable backup, recovery witness, AWS KMS |
| `tools/remote/` | S3 and KMS commands, S3 (MinIO) and NFS/EFS lab files (Source Edition) |
| `tests/remote/` | Loopback, fault and qualification tests (Source Edition) |
| `docs/remote/` | Guides: start from [API](API.md), [operations](OPERATIONS.md), [S3 lab](S3_MINIO_LAB.md), [NFS lab](NFS_EFS_LAB.md) |
| `examples/s3.php`, `examples/s3.py` | Minimal S3 configuration (PHP and Python) |

`src/Database.php` and `src/Operations.php` contain the few branches that these backends use. They are inactive unless an `S3Store` exists. Moving them out would need new extension points and has not been done.