<?php

declare(strict_types=1);

// transaction() retries and automatic garbage collection, in one process.
require __DIR__ . '/../../src/GrugletDB.php';

use GrugletDB\{LocalStore, Conflict, Integrity};
use GrugletDB\Sql\SqlError;
use function GrugletDB\{openSql, openDatabase};

$n = 0;
function check(bool $ok, string $label): void {
    global $n;
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    $n++;
}

function throws(callable $work, string $class, string $label): void {
    try {
        $work();
    } catch (Throwable $e) {
        check($e instanceof $class, $label . ' threw ' . get_class($e) . ': ' . $e->getMessage());
        return;
    }
    check(false, $label . ' did not throw');
}

$root = $argv[1] ?? sys_get_temp_dir() . '/grugletdb-m127-' . bin2hex(random_bytes(6));
mkdir($root, 0700, true);

// --- transaction() -----------------------------------------------------------
$memory = new GrugletDB\MemoryStore();
$a = openSql($memory);
$b = openSql($memory);
$a->execute('CREATE TABLE c(id INTEGER PRIMARY KEY, v INTEGER)');
$a->execute('INSERT INTO c VALUES(1,0)');

$runs = 0;
$result = $a->transaction(function ($db) use ($b, &$runs) {
    $v = $db->query('SELECT v FROM c WHERE id=1')->fetch()[0];
    if (++$runs === 1) $b->execute('UPDATE c SET v=100 WHERE id=1');
    $db->execute('UPDATE c SET v=? WHERE id=1', [$v + 1]);
    return $v;
});
check($runs === 2 && $result === 100, 'conflicting transaction runs again on a fresh snapshot');
check($a->query('SELECT v FROM c')->rows === [[101]] && !$a->inTransaction(), 'no lost update');

$runs = 0;
$losing = function ($db) use ($b, &$runs) {
    $db->query('SELECT v FROM c WHERE id=1');
    $b->execute('UPDATE c SET v=v+1 WHERE id=1');
    $db->execute('UPDATE c SET v=0 WHERE id=1');
    $runs++;
};
throws(fn () => $a->transaction($losing, 2), Conflict::class, 'exhausted retries');
check($runs === 3 && !$a->inTransaction(), 'retry budget is respected');

throws(fn () => $a->transaction(function ($db) {
    $db->execute('INSERT INTO c VALUES(2,2)');
    throw new DomainException('stop');
}), DomainException::class, 'application error is not retried');
check($a->query('SELECT count(*) FROM c')->rows === [[1]], 'application error rolls back');
throws(fn () => $a->transaction(fn ($db) => $db->commit()), SqlError::class, 'callback must not commit');
throws(function () use ($a) {
    $a->beginTransaction();
    try {
        $a->transaction(fn () => null);
    } finally {
        $a->rollBack();
    }
}, SqlError::class, 'no nesting');

// --- automatic GC ------------------------------------------------------------
$objects = fn (string $dir) => count(glob($dir . '/objects/*'));
$fill = function ($db, int $rows, int $from = 0) {
    for ($i = $from + 1; $i <= $from + $rows; $i++) $db->execute('INSERT INTO t VALUES(?,?)', [$i, "row$i"]);
};

foreach (['on' => 32, 'off' => 0] as $label => $every) {
    $db = openSql(new LocalStore("$root/$label", durable: false), 'lsm-o1', 32, $every, 8);
    $db->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, name TEXT)');
    $fill($db, 400);
    check($db->query('SELECT count(*), sum(id) FROM t')->rows === [[400, 80200]], "rows survive, GC $label");
    $raw = openDatabase('lsm-o1', new LocalStore("$root/$label", durable: false), 0);
    check(Integrity::check($raw, true)['ok'], "integrity, GC $label");
}
check($objects("$root/on") < 150 && $objects("$root/off") > 800, 'automatic GC bounds the object count');

// An open transaction elsewhere postpones collection and keeps its snapshot.
$writer = openSql(new LocalStore("$root/busy", durable: false), 'lsm-o1', 32, 16, 2);
$writer->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, name TEXT)');
$fill($writer, 5);
$reader = openSql(new LocalStore("$root/busy", durable: false), 'lsm-o1');
$reader->beginTransaction();
$before = $reader->query('SELECT * FROM t ORDER BY id')->rows;
$fill($writer, 100, 5);
check($objects("$root/busy") > 150, 'GC waits for active readers');
check($reader->query('SELECT * FROM t ORDER BY id')->rows === $before, 'old snapshot stays readable');
$reader->rollBack();
$fill($writer, 1, 105);
check($objects("$root/busy") < 50, 'GC runs once the reader is gone');

// A checkpoint pins history.
$store = new LocalStore("$root/pinned", durable: false);
$db = openSql($store, 'lsm-o1', 32, 16, 1);
$db->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, name TEXT)');
$fill($db, 3);
$pinned = $store->createCheckpoint('keep');
$fill($db, 100, 3);
$old = new GrugletDB\Transaction(openDatabase('lsm-o1', $store, 0), $pinned);
check(iterator_count($old->rows()) > 0, 'checkpointed snapshot is still readable');
$old->rollback();

// Collection reads each run descriptor once, however many retained snapshots share it.
$store = new LocalStore("$root/on", durable: false);
$db = openDatabase('lsm-o1', $store, 0);
$refs = [];
for ($id = $store->head(), $i = 0; $id !== null && $i < 8; $i++) {
    $manifest = GrugletDB\Codec::decode($store->get($id));
    array_push($refs, ...$manifest['state']['run_refs']);
    $id = $manifest['parent'];
}
$reads = $db->metadata->metrics['descriptor_reads'];
check(!$db->collect(8)['busy'], 'collection runs');
check(count(array_unique($refs)) < count($refs), 'retained snapshots share runs');
check($db->metadata->metrics['descriptor_reads'] - $reads === count(array_unique($refs)), 'each run descriptor is read once');

// The low-level API keeps every snapshot unless asked otherwise.
check(openDatabase('lsm-o1', $store)->collectEvery === 0, 'openDatabase does not collect by default');

$files = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($files as $file) $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
@rmdir($root);
echo "M12.7 retry and automatic GC: $n/$n PASS\n";
