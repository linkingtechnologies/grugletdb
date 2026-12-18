<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
// Joins of tables as wide as a WorkTable, under the default memory limit. Answers against SQLite are in
// cases/joinkeys.sql and domains/joins.py; here the sizes and the memory budget are what is tested.
require __DIR__ . '/../../src/GrugletDB.php';

function check(bool $ok, string $what): void {
    if (!$ok) throw new RuntimeException($what);
    echo "PASS $what\n";
}

$db = GrugletDB\openSql(new GrugletDB\MemoryStore(), 'lsm-o1', 8, 16, 4);
$cols = implode(', ', array_map(fn ($i) => "c$i VARCHAR(250)", range(1, 27)));
$db->execute("CREATE TABLE sheet(id INTEGER PRIMARY KEY, $cols)");
$db->execute('CREATE TABLE moves(id INTEGER PRIMARY KEY, who TEXT)');
$marks = implode(',', array_fill(0, 28, '?'));
$db->beginTransaction();
for ($i = 1; $i <= 20000; $i++)
    $db->execute("INSERT INTO sheet VALUES($marks)", array_merge([$i, "nome$i", "cognome$i"], array_fill(0, 25, 'valore tipico')));
for ($i = 1; $i <= 100; $i++) $db->execute('INSERT INTO moves VALUES(?, ?)', [$i, 'nome' . ($i * 150) . ' cognome' . ($i * 150)]);
$db->commit();
$rows = fn (string $sql) => $db->execute($sql)->rows;

// 20,000 rows of which the join keeps the three columns it reads, hashed on the computed key.
$r = $rows("SELECT count(*), sum(s.id) FROM moves m JOIN sheet s ON s.c1 || ' ' || s.c2 = m.who");
check($r === [[100, 757500]], 'join on a concatenation');
$r = $rows("SELECT count(*), count(s.id) FROM moves m LEFT JOIN sheet s ON s.c1 || ' ' || s.c2 = m.who AND s.id > 7500");
check($r === [[100, 50]], 'left join on a concatenation with a further condition');
$r = $rows('SELECT count(*) FROM moves m JOIN sheet s ON s.id + 0 = m.id JOIN sheet z ON z.c1 = s.c1');
check($r === [[100]], 'two joined copies share the budget');

// All 28 columns of 20,000 rows do not fit: a refusal, not a PHP fatal error.
try {
    $rows('SELECT s.* FROM moves m JOIN sheet s ON s.id + 0 = m.id');
    check(false, 'budget');
} catch (GrugletDB\Sql\SqlError $e) {
    check($e->getMessage() === 'JOIN materialization limit', 'whole rows beyond the budget are refused');
}
check(count($rows('SELECT s.* FROM moves m JOIN sheet s ON s.id = m.id')) === 100, 'an indexed join has no such budget');
