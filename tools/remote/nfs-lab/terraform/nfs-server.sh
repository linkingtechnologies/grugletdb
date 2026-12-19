#!/bin/bash
# SPDX-License-Identifier: LGPL-3.0-only
set -euxo pipefail
export DEBIAN_FRONTEND=noninteractive
apt-get update
apt-get install -y nfs-kernel-server
install -d -m 0770 -o 1000 -g 1000 /srv/grugletdb-lab
install -d -m 0770 -o 1000 -g 1000 /srv/grugletdb-lab/qualification
# Dedicated VPC; network access to TCP 2049 is restricted to the client SG.
printf '/srv/grugletdb-lab 10.84.0.0/16(rw,sync,fsid=0,no_subtree_check,root_squash)\n' >/etc/exports.d/grugletdb-lab.exports
systemctl enable --now nfs-kernel-server
exportfs -rav
printf 'ready\n' >/var/tmp/grugletdb-m122-ready
