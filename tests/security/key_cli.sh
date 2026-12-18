#!/bin/sh
set -eu
cd "$(dirname "$0")/../.."
unset GRUGLETDB_KEY_FILE GRUGLETDB_KEY_ENVELOPE GRUGLETDB_KEK_FILE GRUGLETDB_GCM_BUDGET
umask 077
D=$(mktemp -d); trap 'rm -rf "$D"' EXIT
php -n -r 'echo random_bytes(32);' > "$D/src-kek"
php -n -r 'echo random_bytes(32);' > "$D/dst-kek"
php -n bin/key.php create "$D/src-env" "$D/src-kek"
php -n bin/key.php create "$D/dst-env" "$D/dst-kek"
export GRUGLETDB_KEY_ENVELOPE="$D/src-env" GRUGLETDB_KEK_FILE="$D/src-kek"
php -n -r 'require "src/Sql.php";require "src/KeyEnvelope.php";$p=$argv[1];$db=GrugletDB\openSql(new GrugletDB\LocalStore($p,encryption:GrugletDB\KeyEnvelope::fromEnvironment($p)));$db->execute("CREATE TABLE t(id INTEGER PRIMARY KEY, v TEXT)");$db->execute("INSERT INTO t VALUES (1, ?)",["data"]);' "$D/source"
export GRUGLETDB_SRC_KEY_ENVELOPE="$D/src-env" GRUGLETDB_SRC_KEK_FILE="$D/src-kek"
export GRUGLETDB_KEY_ENVELOPE="$D/dst-env" GRUGLETDB_KEK_FILE="$D/dst-kek"
php -n bin/gcm-budget.php init-fresh "$D/destination" "$D/ledger" 1000 10000000 > "$D/budget-init"
export GRUGLETDB_DST_KEY_ENVELOPE="$D/dst-env" GRUGLETDB_DST_KEK_FILE="$D/dst-kek" GRUGLETDB_DST_GCM_BUDGET="$D/ledger"
php -n bin/rekey.php "$D/source" "$D/destination" > "$D/migration"
if php -n bin/rekey.php "$D/source" "$D/destination"; then exit 1; fi
export GRUGLETDB_GCM_BUDGET="$D/ledger"
php -n bin/grugletdb.php integrity_check "$D/destination"
php -n bin/backup.php full "$D/destination" "$D/new-archive" > "$D/full"
php -n bin/backup.php restore "$D/new-archive" "$D/restore" > "$D/restored"
php -n -r 'require "src/Sql.php";require "src/KeyEnvelope.php";$p=$argv[1];$db=GrugletDB\openSql(new GrugletDB\LocalStore($p,encryption:GrugletDB\KeyEnvelope::fromEnvironment($p)));if($db->query("SELECT v FROM t")->rows!==[["data"]])exit(1);' "$D/restore"
unset GRUGLETDB_GCM_BUDGET
php -n bin/gcm-budget.php status "$D/destination" "$D/ledger"
echo 'PASS CLI migrate, refusal to overwrite, integrity, new encrypted backup and restore, persistent accounting'
