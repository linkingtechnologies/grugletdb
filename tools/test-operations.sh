#!/bin/sh
# SPDX-License-Identifier: LGPL-3.0-only
# Operator tooling: diagnostics, redaction, public names and wire vectors.
# Usage: sh tools/test-operations.sh
set -eu
cd "$(dirname "$0")/.."
D=$(mktemp -d); trap 'rm -rf "$D"' EXIT
php -n tests/ops/operations.php "$D"
python3 tests/ops/cli.py
php -n tests/package/naming.php "$D"
GRUGLETDB_KEY_FILE="$D/key" php -n bin/grugletdb.php health "$D/db"
php -n spec/conformance/check.php
