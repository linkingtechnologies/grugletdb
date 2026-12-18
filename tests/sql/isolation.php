<?php
/** Snapshot isolation and conflicts for the M12.8 SQL features, on memory, plain and encrypted stores. */
declare(strict_types=1);
error_reporting(E_ALL);
set_error_handler(static function ($s, $m, $f, $l) {
    if (!(error_reporting() & $s)) return false;
    throw new ErrorException($m, 0, $s, $f, $l);
});
require __DIR__ . '/../../src/Integrity.php';

use GrugletDB\{Aes256Gcm, Conflict, LocalStore, MemoryStore};
use function GrugletDB\openSql;

$checks = 0;
function ck(bool $ok, string $label): void {
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL ' . $label);
    ++$checks;
}
function conflicts(callable $f, string $label): void {
    try {
        $f();
    } catch (Conflict) {
        ck(true, $label);
        return;
    }
    throw new RuntimeException('FAIL ' . $label . ' (no conflict)');
}
function rm(string $p): void {
    if (!is_dir($p)) return;
    foreach (scandir($p) as $f) if ($f !== '.' && $f !== '..') is_dir("$p/$f") ? rm("$p/$f") : unlink("$p/$f");
    rmdir($p);
}

$base = sys_get_temp_dir() . '/gdb-m128-iso-' . bin2hex(random_bytes(4));
try {
    foreach (['memory', 'plain', 'encrypted'] as $mode) {
        if ($mode === 'encrypted' && !extension_loaded('openssl')) {
            echo "SKIP encrypted: PHP OpenSSL missing\n";
            continue;
        }
        $store = match ($mode) {
            'memory' => new MemoryStore(),
            'plain' => new LocalStore("$base/plain"),
            default => new LocalStore("$base/encrypted", encryption: new Aes256Gcm(random_bytes(32)))
        };
        $a = openSql($store, 'lsm-o1', 0);
        $b = openSql($store, 'lsm-o1', 0);
        $a->execute('CREATE TABLE acct(code TEXT PRIMARY KEY, bal INTEGER, grp TEXT COLLATE NOCASE)');
        $a->execute("INSERT INTO acct VALUES('a',10,'X'),('b',20,'x'),('c',30,'y')");

        // A reader keeps its snapshot while another connection commits.
        $a->beginTransaction();
        $before = $a->query('SELECT grp, count(*), sum(bal) FROM acct GROUP BY grp ORDER BY grp')->rows;
        $b->execute("INSERT INTO acct VALUES('d',40,'Y')");
        ck($a->query('SELECT grp, count(*), sum(bal) FROM acct GROUP BY grp ORDER BY grp')->rows === $before, "$mode snapshot read is repeatable");
        ck($a->query('WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 3) SELECT sum(i) FROM n')->rows === [[6]], "$mode CTE inside a transaction");
        ck($a->query('SELECT count(*) FROM (SELECT code FROM acct UNION SELECT code FROM acct)')->rows === [[3]], "$mode compound over the snapshot");
        $a->commit();
        ck($a->query('SELECT count(*) FROM acct')->rows === [[4]], "$mode new snapshot sees the commit");

        // A write decided by a correlated subquery conflicts with a concurrent change of the rows it read.
        $a->beginTransaction();
        $b->beginTransaction();
        $a->execute('UPDATE acct SET bal = bal + (SELECT count(*) FROM acct x WHERE x.grp = acct.grp)');
        $b->execute("INSERT INTO acct VALUES('e',50,'x')");
        $b->commit();
        conflicts(fn () => $a->commit(), "$mode correlated UPDATE conflicts with a concurrent insert");
        ck($a->query('SELECT bal FROM acct WHERE code = ?', ['a'])->rows === [[10]], "$mode failed commit leaves the data alone");

        // DDL conflicts with writers of the same table.
        $a->beginTransaction();
        $b->beginTransaction();
        $a->execute('ALTER TABLE acct RENAME COLUMN bal TO balance');
        $b->execute("UPDATE acct SET bal = 1 WHERE code = 'a'");
        $b->commit();
        // Rows are positional, so a rename and a write to other keys merge cleanly.
        $a->commit();
        ck($a->query("SELECT balance FROM acct WHERE code = 'a'")->rows === [[1]], "$mode RENAME COLUMN merges with a concurrent write");

        $a->beginTransaction();
        $b->beginTransaction();
        $a->execute('ALTER TABLE acct DROP COLUMN grp');
        $b->execute("INSERT INTO acct VALUES('f',60,'z')");
        $b->commit();
        conflicts(fn () => $a->commit(), "$mode DROP COLUMN conflicts with a concurrent insert");
        ck(count($a->query('SELECT * FROM acct LIMIT 1')->columns) === 3, "$mode column still there after the conflict");

        // CREATE TABLE AS SELECT is atomic and invisible until commit.
        $a->beginTransaction();
        $a->execute('CREATE TABLE snap AS SELECT code, balance FROM acct WHERE balance > 15');
        ck($b->tableNames() === ['acct'], "$mode other connection does not see an uncommitted table");
        $a->rollBack();
        ck($a->tableNames() === ['acct'], "$mode rolled back CREATE TABLE AS leaves nothing");
        $a->execute('CREATE TABLE snap AS SELECT code, balance FROM acct WHERE balance > 15');
        ck($b->query('SELECT count(*) FROM snap')->rows === [[$a->query('SELECT count(*) FROM acct WHERE balance > 15')->rows[0][0]]], "$mode committed CREATE TABLE AS visible");

        // Two connections rename the same table: one wins.
        $a->beginTransaction();
        $b->beginTransaction();
        $a->execute('ALTER TABLE snap RENAME TO snap_a');
        $b->execute('ALTER TABLE snap RENAME TO snap_b');
        $a->commit();
        conflicts(fn () => $b->commit(), "$mode concurrent renames conflict");
        ck(in_array('snap_a', $b->tableNames(), true) && !in_array('snap_b', $b->tableNames(), true), "$mode first rename wins");

        $r = GrugletDB\Integrity::check(GrugletDB\openDatabase('lsm-o1', $store, 0));
        ck($r['ok'] === true, "$mode integrity after all of it");
    }
} finally {
    rm($base);
}
echo "PASS M12.8 isolation: $checks checks\n";
