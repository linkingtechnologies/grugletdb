#!/bin/sh
set -eu
cd "$(dirname "$0")/../.."
unset GRUGLETDB_KEY_FILE GRUGLETDB_KEY_ENVELOPE GRUGLETDB_KEK_FILE
umask 077
D=$(mktemp -d); trap 'rm -rf "$D"' EXIT
php -n -r 'echo random_bytes(32);' > "$D/kek1"
php -n -r 'echo random_bytes(32);' > "$D/kek2"
php -n bin/key.php create "$D/env" "$D/kek1"
export GRUGLETDB_KEY_ENVELOPE="$D/env" GRUGLETDB_KEK_FILE="$D/kek1"
php -n -r 'require "src/Sql.php"; require "src/KeyEnvelope.php"; $p=$argv[1];$db=GrugletDB\openSql(new GrugletDB\LocalStore($p,encryption:GrugletDB\KeyEnvelope::fromEnvironment($p)));$db->execute("CREATE TABLE t(id INTEGER PRIMARY KEY, v TEXT)");$db->execute("INSERT INTO t VALUES (1, ?)",["data"]);' "$D/db"
php -n bin/grugletdb.php integrity_check "$D/db" > "$D/check"
php -n bin/backup.php full "$D/db" "$D/archive" > "$D/full"
php -n bin/key.php rotate "$D/env" "$D/kek1" "$D/kek2"
if php -n bin/key.php verify "$D/env" "$D/kek1"; then echo 'wrong KEK accepted' >&2; exit 1; fi
export GRUGLETDB_KEK_FILE="$D/kek2"
php -n bin/key.php verify "$D/env" "$D/kek2"
php -n bin/backup.php verify "$D/archive" > "$D/verify"
php -n bin/backup.php restore "$D/archive" "$D/restore" > "$D/restore-report"
php -n bin/grugletdb.php integrity_check "$D/restore" > "$D/restored-check"
php -n -r 'require "src/Sql.php";require "src/KeyEnvelope.php";$p=$argv[1];$db=GrugletDB\openSql(new GrugletDB\LocalStore($p,encryption:GrugletDB\KeyEnvelope::fromEnvironment($p)));if($db->query("SELECT v FROM t")->rows!==[["data"]])exit(1);' "$D/restore"
echo 'PASS CLI create, rotate, wrong KEK rejection, integrity, backup, restore'
