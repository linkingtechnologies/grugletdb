#!/bin/sh
# Local release smoke. Requires PHP OpenSSL for optional encrypted suite; Python 3 for differential regression.
set -eu
cd "$(dirname "$0")/.."
D=$(mktemp -d); trap 'rm -rf "$D"' EXIT
find src bin drivers -name '*.php' -exec php -n -l {} \;
php -n tests/sql/ordered_key.php
php -n tests/sql/dialect.php "$D/dialect"
php -n tests/sql/statement_ir.php
php -n tests/sql/mysql_dialect.php "$D/mysql-dialect"
php -n tests/sql/sql92_dialect.php "$D/sql92-dialect"
php -n tests/sql/dialect_equivalence.php "$D/dialect-equivalence"
python3 spec/conformance/ordered_key_vectors.py
python3 spec/conformance/manifest_vectors.py
php -n tests/security/limits.php "$D/security"
php -n tests/security/key_rotation.php "$D/rotation"
sh tests/security/key_cli.sh
python3 tests/security/key_multiprocess.py
sh tests/security/cli.sh
php -n tests/storage/basic.php "$D/storage"
php -n tests/storage/bytes.php
php -n tests/storage/canonical_json.php
php -n tests/storage/clock_port.php
php -n tests/storage/run_descriptor.php "$D/run-descriptor"
python3 spec/conformance/cross_read.py
python3 spec/conformance/canonical_cross.py
python3 spec/conformance/sqlcore_cross.py
python3 spec/conformance/sqlparse_cross.py
python3 spec/conformance/sqldate_cross.py
python3 spec/conformance/sqleval_cross.py
python3 spec/conformance/sqlengine_cross.py
python3 spec/conformance/sqlengine_read_cross.py
python3 spec/conformance/cross_sql_read.py
python3 spec/conformance/cross_write.py
python3 spec/conformance/lock_interop.py
python3 spec/conformance/mixed_writers.py --php-workers 2 --py-workers 2 --ops 25 --rounds 1
python3 spec/conformance/mixed_writers.py --php-workers 2 --py-workers 2 --ops 40 --rounds 1 --kill 1
python3 spec/conformance/group_cross.py --rounds 1
python3 spec/conformance/gc_cross.py
python3 spec/conformance/integrity_cross.py
python3 spec/conformance/csv_cross.py
python3 spec/conformance/exportsalvage_cross.py
python3 spec/conformance/journal_cross.py
python3 spec/conformance/mutatekey_cross.py
python3 spec/conformance/ops_cross.py
python3 spec/conformance/backup_cross.py
python3 spec/conformance/compaction_cross.py
python3 spec/conformance/encryption_cross.py
python3 spec/conformance/keyenvelope_cross.py
python3 spec/conformance/explain_cross.py
python3 spec/conformance/ast_grammar.py
python3 spec/conformance/sqldialect_cross.py
python3 spec/conformance/sqldialect_cross.py --sql92
python3 tests/storage/compaction_crash.py
php -n tests/storage/occ.php "$D/occ"
php -n tests/storage/occ_scenarios.php "$D/occ-scenarios"
php -n tests/storage/range_occ.php "$D/range-occ"
php -n tests/storage/conflict_scenarios.php "$D/conflict-scenarios"
python3 tests/storage/history_differential.py --seeds 3
php -n tests/storage/ordered_profile.php "$D/ordered-profile"
php -n tests/sql/ordered_scan.php "$D/ordered-scan"
python3 tests/sql/ordered_scan_differential.py
python3 tests/sql/index_count.py
python3 tests/sql/index_distinct.py
php -n tests/sql/covering_o1.php "$D/covering-o1"
php -n tests/security/encryption.php "$D/encryption"
php -n tests/backup/backup.php "$D/backup"
php -n tests/backup/alter.php "$D/backup-alter"
php -n tests/backup/constraints.php "$D/backup-constraints"
python3 tests/backup/multiprocess.py
python3 tests/storage/gc_busy.py
python3 tests/storage/maintenance_multiprocess.py
php -n tests/storage/integrity.php
php -n -d memory_limit=96M tests/storage/large_commit.php "$D/large-commit"
php -n tests/sql/alter_transactions.php "$D/tx"
python3 tests/sql/frozen_reference.py
python3 tests/sql/subset_differential.py
php -n tests/storage/retry_and_gc.php "$D/retry-gc"
php -n -d memory_limit=512M tests/sql/group_by.php
php -n -d memory_limit=128M tests/sql/joins.php
python3 tests/sql/autocommit_concurrency.py
python3 tests/sql/differential.py
python3 tests/sql/application.py --quick
python3 tests/sql/extensions.py
python3 tests/sql/timezones.py
python3 tests/sql/printf_differential.py 1
python3 tests/sql/printf_differential.py 2
python3 tests/sql/upstream.py
python3 tests/sql/lookups.py 2 500
php -n tests/sql/sampling.php "$D/sampling"
python3 tests/sql/application_concurrency.py
python3 tests/sql/updatable_views.py
python3 tests/sql/fk_keys.py
python3 tests/sql/time_travel.py
php -n tests/sql/lexer.php
php -n tests/sql/constraints.php "$D/constraints"
php -n tests/sql/indexes.php "$D/indexes"
php -n tests/sql/savepoints.php "$D/savepoints"
php -n tests/sql/statistics.php "$D/statistics"
php -n tests/sql/transactions.php "$D/transactions"
python3 tests/sql/affinity.py
php -n tests/sql/strict_tables.php "$D/strict"
python3 tests/sql/strict_differential.py
python3 tests/sql/outer_joins.py
python3 tests/sql/multiprocess.py
python3 tests/sql/index_multiprocess.py
python3 tests/sql/alter_differential.py
python3 tests/sql/alter_multiprocess.py
python3 tests/sql/constraints_differential.py
python3 tests/sql/constraints_multiprocess.py
python3 tests/sql/frozen_reference_packed.py
php -n tests/storage/binary.php "$D/binary"
php -n tests/storage/compaction.php "$D/compaction"
php -n tests/storage/faults.php "$D/faults"
php -n tests/storage/maintenance.php "$D/maintenance"
php -n tests/package/extensions.php
python3 tests/sql/fuzz.py --seeds 40 --first 1 --queries 40
php -n tests/sql/isolation.php
php -n tests/adodb/driver.php --double
python3 tests/adodb/genid_concurrency.py
if [ "$#" -gt 0 ]; then
    php -n tests/adodb/integration.php "$1"
    php -n tests/adodb/helpers.php "$1"
    php -n tests/adodb/driver.php "$1"
    php -n tests/adodb/worktable.php "$1"
    python3 tests/adodb/differential.py "$1"
fi
