#!/bin/bash
# SPDX-License-Identifier: LGPL-3.0-only
set -euxo pipefail
export DEBIAN_FRONTEND=noninteractive
apt-get update
apt-get install -y php-cli php-common php-sqlite3 python3 nfs-common openssh-client util-linux iptables unzip gcc libc6-dev
install -d -m 0755 /mnt/grugletdb-efs /mnt/grugletdb-nfs
printf 'ready\n' >/var/tmp/grugletdb-m122-ready
