#!/bin/sh
# SPDX-License-Identifier: LGPL-3.0-only
# Storage engine regression: compaction, group commit, locks, crash during compaction.
# Usage: sh tools/test-storage.sh
set -eu
cd "$(dirname "$0")/.."
D=$(mktemp -d); trap 'rm -rf "$D"' EXIT
unset GRUGLETDB_TEST_KEY_FILE GRUGLETDB_TEST_ENGINE GDB_ADAPTIVE_TEST GDB_BYTE_TEST
php -n tests/storage/compaction_bytes.php "$PWD/src/GrugletDB.php" "$D/byte" 1
php -n tests/storage/write_batch.php "$D/batch"
php -n tests/storage/compaction_bytes_rolling.php "$PWD/src/GrugletDB.php" "$D/rolling" 1
GDB_BYTE_TEST=65536 python3 tests/storage/compaction_crash.py
GDB_ADAPTIVE_TEST=1 python3 tests/storage/group_multiprocess.py
head -c 32 /dev/urandom > "$D/key"
GDB_ADAPTIVE_TEST=1 GRUGLETDB_TEST_KEY_FILE="$D/key" GRUGLETDB_TEST_ENGINE=lsm-packed python3 tests/storage/group_multiprocess.py
php -n tests/storage/compaction_policy.php "$PWD/src/GrugletDB.php" "$D/default"
python3 tests/storage/locks.py
php -n tests/storage/packed.php "$D/packed"
php -n tests/storage/range_occ.php "$D/occ"
php -n tests/storage/group.php "$D/group"
python3 tests/sql/statistics_differential.py
