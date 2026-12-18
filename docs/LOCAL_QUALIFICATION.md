# Local filesystem qualification — experimental

Use a dedicated synthetic-data directory on the filesystem being qualified. Never run the fault injector against application databases. Linux/glibc, a C compiler, Python 3 and PHP CLI are development prerequisites; no additional library is required by the production engine.

```sh
python3 tests/storage/io_faults.py --work /mounted/test-volume/new-fault-cases \
  --filesystem "$(stat -f -c %T /mounted/test-volume)" \
  --report /tmp/grugletdb-fault-report.json
```

The path must not exist. The runner creates private temporary children and deletes only its synthetic fixtures. `--baseline /path/to/M10/grugletdb` additionally verifies the three original unsafe behaviors. `tools/test-core.sh` runs the local smoke suite and `tools/test-storage.sh` the storage and crash suite; `tests/storage/disk_full.sh` runs the private 8 MiB tmpfs saturation test when Linux user/mount namespaces are available. `ADODB_PATH` points to the original optional ADOdb `adodb.inc.php`; `DONOR_ARCHIVES` points to original donor ZIPs. Runner creates output files and some legacy suites regenerate report files in the source checkout.

Use the earlier M9f.2 stress runner on a dedicated volume for a qualifying campaign:

```sh
for mode in plain encrypted; do
  python3 tests/storage/soak.py --work /mounted/test-volume/soak-$mode --mode $mode --seconds 86400 --workers 8 --ops 350
  python3 tests/storage/soak_verify.py /mounted/test-volume/soak-$mode
done
```

Two sequential rolling campaigns, one plain and one AES-GCM, each at least the requested duration. Archive independent replay evidence; protect/delete the synthetic test key after the test. Report filesystem/device, mount options, OS/kernel, PHP, storage configuration, failures and elapsed time. The rolling workload resets its synthetic rows after every verified epoch. It is not a growing-dataset soak or continuous 24-hour write workload. It writes the `lsm-packed` profile, so it does not yet qualify the default `lsm-o1` of the [intended first Beta](SUPPORT_MATRIX.md#first-beta-boundary).

Qualification matrix: overlayfs and tmpfs tested in earlier local campaigns; ext4, XFS, Btrfs, NTFS and NFS/EFS not qualified. The CI regression runs on an ext-family runner filesystem (`stat` reports `ext2/ext3`); that is a software test run, not a qualification of ext4. tmpfs is volatile. Overlayfs is not a substitute for a known physical persistent filesystem. A supported filesystem must supply atomic rename, reliable flock coordination, file and directory fsync, durable pre-provisioned mountpoints/aliases and a readable canonical ancestry at initialization. Restrict durability-disabled stores to tests. The same filesystem requirement applies to object and control directories. Use private directories and no concurrent external mutation. Do not infer support for network filesystems from local tests.

Physical qualification: use the independent witness protocol in POWER_LOSS_TEST.md and a dedicated disposable test machine. Only qualified personnel should arrange controlled interruption. No physical power-loss operation is performed by these tools. A real EIO may represent lost writeback: stop writers and GC, investigate device health and recover using an independently verified backup and transaction acknowledgments. Never blindly replay UnknownCommit. A successful retry of fsync alone does not certify hardware recovery. Gates for a production claim include prolonged soak, actual power-loss tests, multiple PHP versions, independent audit and target-filesystem validation; the first Beta asks for less, listed in [BETA-QA](RELEASE_CHECKLIST.md#beta-qa).

The experimental shared-filesystem profile supplies preparatory hardening, syscall emulation and a dedicated two-client harness; see NFS_QUALIFICATION.md (`experimental/docs/NFS_QUALIFICATION.md`, Source Edition). Real NFS/EFS remains unqualified.

## Reliability evidence boundary

The Core qualification matrix on PHP 8.3–8.5 now records the checkout and temporary fixture filesystem types and runtime details, exercises local advisory lock recovery and runs the independent witness protocol in local process-kill rehearsal mode. Its artifact also includes the extended ledger campaign in plain and encrypted modes. A PASS applies only to the tested runner environment and fault model. It does not certify ext4, XFS, Btrfs, NTFS, SMB, NFS, EFS or actual device power loss. Do not infer the fixture filesystem from the checkout filesystem. Retain the previously recorded earlier overlayfs/tmpfs evidence as historical evidence only. No distributed backend is promoted to supported. A soak on the target filesystem remains a Beta prerequisite; physical campaigns and independent security audit remain production prerequisites.
