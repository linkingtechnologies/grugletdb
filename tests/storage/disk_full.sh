#!/bin/sh
# Private namespace: never fill the host filesystem. Requires Linux unshare/mount.
set -eu
ROOT=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
M=$(mktemp -d)
trap 'rmdir "$M"' EXIT
unshare -Ur -m sh -eu -c 'mount -t tmpfs -o size=8m,mode=0700 tmpfs "$1"; trap "umount \"$1\"" EXIT; python3 "$2/disk_full.py" "$1"' sh "$M" "$ROOT"
