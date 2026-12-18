# Experimental distributed backends

S3, AWS KMS and shared-filesystem (NFS) research. **Not production-qualified, not part of the local profile, and not shipped in the PHP Edition.** No real AWS, MinIO or EFS validation has been done; tests run against signed loopback simulators. Use only disposable data and dedicated test prefixes.

```php
require '/path/to/grugletdb/experimental/distributed.php'; // also loads the local library
```

| Path | Content |
|---|---|
| `distributed.php` | Bootstrap for the S3 and KMS classes |
| `src/` | S3 store, SigV4 signer, cache, queue, garbage collection, remote maintenance, portable backup, recovery witness |
| `bin/` | S3 and KMS commands |
| `docs/` | Guides: start from [API](docs/API.md), [operations](docs/OPERATIONS.md), [S3 lab](docs/S3_MINIO_LAB.md), [NFS lab](docs/NFS_EFS_LAB.md) |
| `examples/s3.php` | Minimal S3 configuration |
| `examples/s3.py` | Python counterpart of `s3.php` |

`src/Database.php` and `src/Operations.php` still contain the few branches that these backends use. They are inactive unless an `S3Store` exists, which needs this bootstrap. Moving them out would need new extension points and has not been done.

Their tests are in `experimental/tests/`, and the lab files in `experimental/tools/`.
