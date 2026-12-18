<?php

declare(strict_types=1);

// GROUP BY keeps one accumulator per group, not the rows of the group.
require __DIR__ . '/../../src/GrugletDB.php';

$passed = 0;
function check(bool $condition, string $label): void {
    global $passed;
    if (!$condition) {
        fwrite(STDERR, "FAIL $label\n");
        exit(1);
    }
    $passed++;
}

$db = GrugletDB\openSql(new GrugletDB\MemoryStore(), 'lsm-o1');
$db->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, g INTEGER, v TEXT)');
$db->transaction(function ($db) {
    for ($i = 1; $i <= 120000; $i++) $db->execute('INSERT INTO t VALUES(?,?,?)', [$i, $i % 3, 'v' . ($i % 7)]);
});

$rows = $db->query(
    'SELECT g, count(*), sum(id), min(v), max(v), count(DISTINCT v) FROM t GROUP BY g ORDER BY g'
)->rows;
check($rows === [
    [0, 40000, 2400060000, 'v0', 'v6', 7],
    [1, 40000, 2399980000, 'v0', 'v6', 7],
    [2, 40000, 2400020000, 'v0', 'v6', 7]
], 'aggregates over more than 100000 input rows');

$rows = $db->query('SELECT g+1, avg(id) FROM t GROUP BY g+1 HAVING count(*) > 1 ORDER BY max(id) DESC LIMIT 1')->rows;
check($rows === [[1, 60001.5]], 'grouped expression, HAVING and ORDER BY on an aggregate');

$rows = $db->query('SELECT count(*), sum(id), min(v) FROM t WHERE id < 0 HAVING count(*) = 0')->rows;
check($rows === [[0, null, null]], 'aggregates over no rows');

try {
    $db->query('SELECT id, count(*) FROM t GROUP BY id');
    check(false, 'too many groups must be refused');
} catch (GrugletDB\Sql\SqlError $error) {
    check($error->getMessage() === 'GROUP BY memory budget', 'too many groups must be refused');
}

// A pivot: many groups, each with 30 aggregates.
$db->execute('CREATE TABLE p(id INTEGER PRIMARY KEY, person INTEGER, shift INTEGER)');
$db->transaction(function ($db) {
    for ($i = 0; $i < 30000; $i++) $db->execute('INSERT INTO p(person, shift) VALUES(?,?)', [intdiv($i, 2), $i % 30]);
});
$pivot = 'SELECT person';
for ($i = 0; $i < 30; $i++) $pivot .= ", max(CASE WHEN shift = $i THEN 'x' || person ELSE '' END) AS t$i";
$rows = $db->query("$pivot FROM p GROUP BY person")->rows;
check(count($rows) === 15000 && array_count_values($rows[0])[''] === 28 && $rows[14999][30] === 'x14999', 'pivot of 15000 groups and 30 columns');

$rows = $db->query("$pivot FROM p GROUP BY person ORDER BY person DESC LIMIT 3 OFFSET 1")->rows;
check(array_column($rows, 0) === [14998, 14997, 14996], 'ordered page of a pivot');
check(count($db->query("$pivot FROM p GROUP BY person LIMIT 20")->rows) === 20, 'first page of a pivot');

echo "GROUP BY accumulators: $passed/7 PASS\n";
