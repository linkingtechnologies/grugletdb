#!/bin/bash
# SPDX-License-Identifier: LGPL-3.0-only
# Deliberately raw NFS in an isolated synthetic-data VPC; not a TLS qualification.
set -euo pipefail
[[ $# == 2 && "${M122_DISPOSABLE_LAB:-}" == yes ]] || { echo 'Set M122_DISPOSABLE_LAB=yes; usage: mount-lab.sh efs|nfs PRIVATE_IPV4' >&2; exit 2; }
case "$1" in efs|nfs) target=/mnt/grugletdb-$1;; *) exit 2;; esac
python3 - "$2" <<'PY2'
import ipaddress,sys
if ipaddress.IPv4Address(sys.argv[1]) not in ipaddress.IPv4Network('10.84.0.0/16'):
    raise SystemExit('Target must be in dedicated lab VPC')
PY2
[[ $(id -u) == 0 ]] || { echo 'Run via sudo on disposable lab client' >&2; exit 2; }
mkdir -p "$target"
! mountpoint -q "$target" || { echo 'Already mounted; refusing to replace' >&2; exit 2; }
[[ -z $(ls -A "$target") ]] || { echo 'Nonempty mountpoint' >&2; exit 2; }
! grep -Eq "[[:space:]]$target[[:space:]]" /etc/fstab || { echo 'Existing fstab entry' >&2; exit 2; }
opts=nfsvers=4.1,rsize=1048576,wsize=1048576,hard,timeo=600,retrans=2,noresvport,proto=tcp,local_lock=none,_netdev,nofail
mount -t nfs4 -o "$opts" "$2:/" "$target"
findmnt -T "$target" -o FSTYPE,OPTIONS,SOURCE,TARGET
printf '%s:/ %s nfs4 %s 0 0\n' "$2" "$target" "$opts" >> /etc/fstab
