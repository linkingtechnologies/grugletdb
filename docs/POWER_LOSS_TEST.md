# External witness power-loss protocol (not yet executed physically)

Use a disposable isolated test machine/VM and an independent observer machine/storage that remains powered. Do not use a production database, shared host, or device with other valuable workloads. Take appropriate backups, and have an authorized operator use the hypervisor or dedicated test hardware's supported power-control mechanism. No automated power control is included. VM power-off is not equivalent to physical disk power loss; document actual failure model, storage hardware, controller/write cache, filesystem/mount options, PHP build, mode, and operator-recorded times. Test plain/encrypted separately, keep keys outside test data and securely available after reboot. Use a fresh guest DB path and witness path for each trial.

On the observer, with SSH access to the disposable guest and project deployed on both machines:

```sh
python3 tests/storage/power_loss_host.py capture --witness /observer/new-trial.jsonl --count 100000 --timeout 15 -- ssh test-guest php -n /opt/grugletdb/tests/storage/power_loss_guest.php write /var/tmp/new-disposable-db
```

Operator interrupts the disposable guest during activity. The observer remains running and records disconnection or timeout, not a PASS. After restarting the guest and making sure the old writer is stopped, collect recovery state:

```sh
ssh test-guest php -n /opt/grugletdb/tests/storage/power_loss_guest.php scan /var/tmp/new-disposable-db > /observer/trial-scan.json
python3 tests/storage/power_loss_host.py verify --witness /observer/new-trial.jsonl --scan /observer/trial-scan.json
```

For encrypted mode set `GRUGLETDB_TEST_KEY_FILE` on the guest for both write and scan (do not copy raw keys into evidence). If guest does not recover, scan fails, observer has no complete witness, or acknowledged pairs are missing, gate fails or is inconclusive; never treat inability to check as success. Record actual fault separately: verifier reports `physical_power_cut_verified: false` because it cannot attest that a physical cut occurred. Repeat at randomized times, across relevant hardware and filesystem configurations. The host writes and fsyncs each intent/ACK in sequence; any acknowledgment received but not durably recorded is conservatively considered unknown. One unacknowledged intent can be committed or absent; partial transactions, missing recorded ACKs, unexpected data and integrity failures are rejected. This single-writer pair protocol is not a general concurrent serializability proof. Run in addition to the ledger tests and explicit fault injection, not instead of them.

Local rehearsal only:

```sh
python3 tests/storage/power_loss_host.py capture --witness /tmp/new-witness.jsonl --count 50 --kill-after 50 -- php -n tests/storage/power_loss_guest.php write /tmp/new-test-db
php -n tests/storage/power_loss_guest.php scan /tmp/new-test-db > /tmp/new-scan.json
python3 tests/storage/power_loss_host.py verify --witness /tmp/new-witness.jsonl --scan /tmp/new-scan.json
```

`--kill-after` kills the launched process and is intended only for the local rehearsal; do not use it to imply a remote machine was powered off. The included rehearsal records are synthetic. Do not share production keys or logs.
