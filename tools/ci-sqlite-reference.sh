#!/bin/sh
# SPDX-License-Identifier: LGPL-3.0-only
# For CI: fetch the pinned SQLite 3.40.1 source, check it and build the library the SQL tests compare against,
# so that the SQLite of the runner does not decide the answers. Needs curl, unzip, tclsh, make and gcc.
set -eu
if [ "$#" -ne 1 ]; then echo "Usage: $0 /absolute/output/libsqlite3.so" >&2; exit 2; fi
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT HUP INT TERM
archive="$work/sqlite-src-3400100.zip"
curl -fsSL --retry 3 -o "$archive" https://www.sqlite.org/2022/sqlite-src-3400100.zip
# The same archive as in reference/manifest.json.
echo "5064126aa50db20c35578b612b56c3129425c0506ed4d1610efa4a0f01bdf8d0  $archive" | sha256sum -c -
sh "$(dirname "$0")/build-sqlite-reference.sh" "$archive" "$1"
