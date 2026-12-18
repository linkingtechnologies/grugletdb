<?php

declare(strict_types=1);

// SPDX-License-Identifier: LGPL-3.0-only
// Choosing between indexes without ANALYZE: the planner counts, up to a bound, what each lookup would read. The
// choice follows the data at once, never changes a result, writes nothing and adds nothing to the read set.

require __DIR__ . '/../../src/GrugletDB.php';

use GrugletDB\{Conflict, LocalStore, MemoryStore};
use function GrugletDB\openSql;

$checks = 0;
function ok(bool $yes, string $message): void {
    global $checks;
    if (!$yes) throw new RuntimeException($message);
    $checks++;
}

$directory = $argv[1] ?? null;
if ($directory === null) exit("usage: sampling.php DIRECTORY\n");

foreach (['memory', 'local'] as $backend) {
    $engine = 'lsm-o1';
    $at = "$directory/$engine";
    $store = $backend === 'memory' ? new MemoryStore() : new LocalStore($at);
    $db = openSql($store, $engine);
    $db->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, status TEXT, customer INTEGER, note TEXT)');
    $db->execute('CREATE INDEX by_status ON t(status)');
    $db->execute('CREATE INDEX by_customer ON t(customer)');
    $insert = $db->prepare('INSERT INTO t VALUES(?,?,?,?)');
    $db->beginTransaction();
    for ($i = 1; $i <= 2000; $i++)
        $insert->execute([$i, $i % 20 === 0 ? 'closed' : 'open', $i % 400, "n$i"]);
    $db->commit();
    $tag = "$engine $backend";

    // Declared first and as long as the other: only a count tells that it reads nearly the whole table.
    $query = "SELECT id FROM t WHERE status='open' AND customer=7 ORDER BY id";
    $expected = [[7], [407], [807], [1207], [1607]];
    $result = $db->query($query);
    ok($result->rows === $expected, "$tag rows");
    ok(str_starts_with($result->plan, 'SEARCH INDEX by_customer'), "$tag selective index: {$result->plan}");
    // With the other value the other index is the selective one.
    $rare = $db->query("SELECT id FROM t WHERE status='closed' AND customer=100");
    ok(count($rare->rows) === 5 && str_contains($rare->plan, 'by_customer'), "$tag customer still cheaper: {$rare->plan}");
    $db->execute('UPDATE t SET customer = 1 WHERE id <= 1900');
    $skewed = $db->query("SELECT count(id) FROM t WHERE status='closed' AND customer=1");
    ok($skewed->rows === [[95]] && str_contains($skewed->plan, 'by_status'), "$tag follows the data: {$skewed->plan}");
    $db->execute('UPDATE t SET customer = id % 400 WHERE id <= 1900');

    // A rowid range that holds most of the table yields to a much smaller index, and keeps a narrow one.
    $wide = $db->query('SELECT id FROM t WHERE id > 0 AND customer = 7 ORDER BY id');
    ok(count($wide->rows) === 5 && str_contains($wide->plan, 'by_customer'), "$tag wide rowid range: {$wide->plan}");
    $narrow = $db->query("SELECT id FROM t WHERE id BETWEEN 1 AND 10 AND status = 'open' ORDER BY id");
    ok(count($narrow->rows) === 10 && str_contains($narrow->plan, 'PRIMARY KEY RANGE'), "$tag narrow rowid range: {$narrow->plan}");

    // EXPLAIN shows the same choice and writes nothing.
    $head = $store->head();
    $explain = $db->query("EXPLAIN QUERY PLAN $query");
    ok(str_contains($explain->rows[0][3], 'by_customer'), "$tag explain");
    $db->query($query);
    ok($store->head() === $head, "$tag nothing written by reading");

    // Counting is not reading: rows added to the index that was only counted do not conflict, those in the index
    // that was used do.
    $other = openSql($store, $engine);
    $db->beginTransaction();
    $db->query($query);
    $other->execute("INSERT INTO t VALUES(5001,'open',8,'x')");
    $db->execute("UPDATE t SET note='kept' WHERE id=1");
    $db->commit();
    ok($db->query('SELECT note FROM t WHERE id=1')->rows === [['kept']], "$tag counted index is not a read");
    $db->beginTransaction();
    $db->query($query);
    $other->execute("INSERT INTO t VALUES(5002,'open',7,'x')");
    $db->execute("UPDATE t SET note='lost' WHERE id=1");
    try {
        $db->commit();
        ok(false, "$tag phantom of the used index");
    } catch (Conflict) {
        ok(true, "$tag phantom of the used index");
    }

    // Uncommitted rows are not counted, but they are still found; a rollback leaves the choice as before.
    $db->beginTransaction();
    for ($i = 6000; $i < 6050; $i++) $insert->execute([$i, 'open', 7, 'y']);
    ok(count($db->query($query)->rows) === 56, "$tag own writes are found");
    $db->rollBack();
    ok(count($db->query($query)->rows) === 6, "$tag rollback");

    // Lists, joins, correlated subqueries and changes choose the same way.
    $list = $db->query("SELECT id FROM t WHERE status='open' AND customer IN (7,8) ORDER BY id");
    ok(count($list->rows) === 12 && str_contains($list->plan, 'by_customer'), "$tag IN list: {$list->plan}");
    $db->execute('CREATE TABLE c(customer INTEGER)');
    $db->execute('INSERT INTO c VALUES(7),(8),(9)');
    ok($db->query("SELECT count(*) FROM c JOIN t ON t.customer=c.customer WHERE t.status='open'")->rows === [[17]], "$tag join");
    ok($db->query("SELECT customer, (SELECT count(*) FROM t WHERE t.customer=c.customer AND t.status='open') FROM c ORDER BY 1")
        ->rows === [[7, 6], [8, 6], [9, 5]], "$tag correlated subquery");
    $changed = $db->execute("UPDATE t SET note='u' WHERE status='open' AND customer=9");
    ok($changed->plan !== null && str_contains($changed->plan, 'by_customer') && $db->changes() === 5, "$tag update: {$changed->plan}");
    $removed = $db->execute("DELETE FROM t WHERE status='open' AND customer=9");
    ok(str_contains((string) $removed->plan, 'by_customer') && $db->changes() === 5, "$tag delete: {$removed->plan}");

    // ANALYZE keeps its say, a new index or a dropped one is seen at once, and the choice survives reopening.
    $db->execute('ANALYZE t');
    ok(str_contains($db->query($query)->plan, 'by_customer'), "$tag analyzed");
    $db->execute('DROP INDEX by_customer');
    ok(str_contains($db->query($query)->plan, 'by_status') && count($db->query($query)->rows) === 6, "$tag dropped index");
    $db->execute('CREATE INDEX by_customer ON t(customer)');
    $reopened = openSql($backend === 'memory' ? $store : new LocalStore($at), $engine);
    $again = $reopened->query($query);
    ok(count($again->rows) === 6 && str_contains($again->plan, 'by_customer'), "$tag reopened: {$again->plan}");
    echo "$tag: index choice PASS\n";
}

echo "$checks checks PASS\n";
