# M12.2 — Real NFS/EFS lab and qualification procedure

**Experimental. Real NFS/EFS qualification is OPEN.** Use synthetic data only. Do not mount, partition, reboot, or destroy production resources. This disposable lab uses raw NFSv4.1 (not TLS/IAM client authorization); it is not a deployment blueprint. AWS resources incur costs until destroyed. Review Terraform plans and account/region before any action. No deployment occurs during source packaging.

## Provision

`experimental/tools/nfs-lab/terraform/main.tf.json` declares a dedicated VPC, two AZs, two EC2 clients, two EFS mount targets, an encrypted EFS filesystem and a third EC2 instance running Linux NFS. Root disks are encrypted and IMDSv2 is required. Public IPv4 addresses are used only for operator SSH and bootstrap/package downloads; inbound SSH is restricted to the operator /32 and client-to-client SSH. TCP 2049 is allowed only from the client security group. No AWS credentials are passed into instances. The NFS export is synchronous and root-squashed; client UID/GID must match (Ubuntu defaults 1000). The default instance type is `t3.small`, adjustable for load tests. EFS elastic throughput is billable; monitor costs. This topology is deliberately isolated and simplified, not a production security architecture.

Prerequisites: authorized AWS sandbox account, Terraform >=1.5, AWS credentials locally, two available AZs, a verified Canonical Ubuntu 24.04 amd64 AMI ID for that region, operator public SSH key and current public IPv4 `/32`. Create a **local** untracked `terraform.tfvars`:

```hcl
region = "eu-west-1"
availability_zones = ["eu-west-1a", "eu-west-1b"]
ami_id = "ami-REPLACE_WITH_VERIFIED_ID"
operator_cidr = "REPLACE_WITH_YOUR_IPV4/32"
ssh_public_key = "ssh-ed25519 REPLACE_WITH_YOUR_PUBLIC_KEY"
```

```sh
cd experimental/tools/nfs-lab/terraform
terraform init
terraform validate
terraform plan -out=lab.tfplan
# Only after inspecting plan, account, cost and authorization:
terraform apply lab.tfplan
terraform output -json > /secure/path/m122-topology.json
```

Record the Terraform/provider versions, lock file, plan (protect as potentially sensitive), selected AMI, instance IDs, EFS ID and mount target IPs, account/region attestation, and actual security-group rules. Verify instance identity and SSH host-key fingerprints via a trusted channel, then configure normal SSH access. Do not disable SSH host key verification. Wait for `cloud-init status --wait` and `/var/tmp/grugletdb-m122-ready` on all three hosts. Use `ssh ubuntu@PUBLIC_IP` with your own trusted credentials. Copy the Source Edition to **both** clients at the same absolute path, e.g. `/home/ubuntu/grugletdb`. Verify archive SHA-256, PHP version, 64-bit runtime and OpenSSL under `php -n` as described in `NFS_QUALIFICATION.md`. Generate a separate temporary key on client A; authorize its public key on B with operator access and verify B's private-IP SSH host key. Never copy your operator private key to the lab. Confirm `ssh -o BatchMode=yes -o StrictHostKeyChecking=yes ubuntu@B_PRIVATE_IP true` from A. Both clients must support noninteractive `sudo` for the explicit fault suite; do not grant such permissions to a production application.

## Mount both backends

On each client, choose its corresponding EFS mount-target IPv4 from `efs_mount_target_ips` (same EFS ID; addresses can differ across AZs), and the same `nfs_private_ip` for NFS. Use only the dedicated lab resources. Run from source root:

```sh
sudo M122_DISPOSABLE_LAB=yes bash experimental/tools/nfs-lab/mount-lab.sh efs EFS_TARGET_IPV4
sudo M122_DISPOSABLE_LAB=yes bash experimental/tools/nfs-lab/mount-lab.sh nfs NFS_SERVER_IPV4
```

On A only, initialize EFS scratch with matching UID/GID (`sudo install -d -m 0770 -o 1000 -g 1000 /mnt/grugletdb-efs/qualification`). The NFS server bootstrap already creates its scratch parent. Verify both parents from both hosts, including write/read marker, and `findmnt -T PATH -o FSTYPE,OPTIONS,SOURCE,TARGET`. Raw NFS settings follow AWS's documented hard NFSv4.1 profile with server-side locks (`local_lock=none`); no soft mounts or local-only locks. The mount helper persists mount entries in `/etc/fstab` for the reboot test; `nofail` permits boot before availability, so the fault harness must recheck the mount before using it. See AWS documentation: https://docs.aws.amazon.com/efs/latest/ug/mounting-fs-nfs-mount-settings.html and https://docs.aws.amazon.com/efs/latest/ug/network-access.html. Encryption in transit is not qualified. Do not put sensitive data on these mounts.

## Run functional and fault campaigns

On client A (as ubuntu, not root), separately for `nfs` and `efs`:

```sh
BACKEND=efs # repeat with nfs
ROOT=/mnt/grugletdb-$BACKEND/qualification
PEER=ubuntu@B_PRIVATE_IP
python3 experimental/tests/nfs_qualify.py --root "$ROOT" --peer "$PEER" \
  --ops 250 --timeout 900 --output "/tmp/m122-$BACKEND-functional.json"
python3 experimental/tests/nfs_qualify_faults.py --root "$ROOT" --peer "$PEER" \
  --confirm-disposable-lab --enable-network-and-reboot \
  --hold-seconds 5 --timeout 300 --output "/tmp/m122-$BACKEND-faults.json"
```

Repeat functional run after fault campaign with a fresh output name. `--ops 250` = 2,000 SQL transactions across four writers and two encryption profiles. The functional harness verifies an independent serial replay, exact ACK equality and a concurrent snapshot, NFS lock matrix, close/reopen, OCC, checkpoint/GC protection, and SIGKILL around publication. The fault harness uses an isolated random scratch directory and identical sources/versions on distinct kernel boot IDs. For each of plaintext and AES-GCM it starts a gated writer on B, drops outbound TCP 2049 packets only to B's actual private mount target for a short interval, verifies no peer ACK and a successful A commit, checks the firewall rule observed packets, restores connectivity, and verifies all ACKs and rows on both clients. A systemd timer on B is scheduled **before** the fault to remove the exact rule after 90 seconds; normal cleanup also removes it. Reboot B while it holds a raw exclusive flock, verify changed boot identity, mount and shared marker, then require lock reacquisition on A and B, post-recovery commits and all previous ACKs on both. This tests recovery after client reboot, not NFS server restart, lock reclaim after server grace periods, or all possible partitions. The fault suite must be reviewed and trialed in the lab before relying on it; it has never been exercised via SSH in this environment.

If a hard mount wedges, a process timeout does not guarantee termination. Do not delete scratch, reboot other clients or remount blindly. Observe processes, firewall rules (`sudo iptables -L OUTPUT -v -x -n`), rollback units, mount state and remote ACKs. Preserve logs. A failed/missing report is not a pass. Inspect for residual `gdb-m122-...` rules and explicitly remove only the exact identified rule if needed. Do not change mount configuration or run destructive GC during a suspected loss of locks. Repeat with unique evidence paths. Test keys are public synthetic fixture keys, not secrets.

## Evidence gates

- `PASS_LOCAL_CONTROL` / `PASS_LOCAL_FAULT_CONTROL`: local control only; never count as network qualification.
- `PASS_TWO_CLIENT_FUNCTIONAL`: selected two-client functional cases pass.
- `PASS_TWO_CLIENT_SELECTED_FAULTS`: selected partition and client reboot cases pass. Both real statuses plus external AWS/export identity evidence are needed on each backend before reporting even selected lab qualification.
- Remaining: real Linux NFS server reboot/grace/reclaim and long partitions; EFS TLS/IAM access-point qualification, server-side durability and failure, cache edge cases, prolonged 24–72 h workloads, independent ACK witness under infrastructure faults, performance/cost, operational security, Composer/PHP matrix. The local filesystem adapter uses cooperative locks and does not provide an independent distributed fence if NFS locks are lost. Do not promote to production based on these campaigns alone.

Export reports, logs, topology and mount identities to an off-lab location before teardown. Redact network/account identifiers before public sharing. Inspect the destruction plan and ensure no shared/production resources are present, then `terraform destroy` in the same disposable lab state. Verify resource deletion and billing. Do not destroy until all needed evidence is safely copied. Never commit state, plans, credentials, private keys or lab variable files.

Local control (no firewall changes, no reboot):

```sh
mkdir -p /tmp/gdb-m122-local
python3 experimental/tests/lab_static_checks.py
python3 experimental/tests/nfs_qualify_faults.py --root /tmp/gdb-m122-local \
  --local-control --hold-seconds 1 --output /tmp/m122-local-fault.json
```
