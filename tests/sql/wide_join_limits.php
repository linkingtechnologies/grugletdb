<?php
declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__ . '/../../src/GrugletDB.php';
$db = GrugletDB\openSql(new GrugletDB\MemoryStore(), 'lsm-o1', 8, 16, 4);
$db->execute('CREATE TABLE w(id INTEGER PRIMARY KEY)');
$db->execute('INSERT INTO w VALUES(1)');
function refused($db, string $sql): void {
    try {
        $db->execute($sql);
    } catch (GrugletDB\Sql\SqlError $e) {
        if (str_starts_with($e->getMessage(), 'JOIN limit')) return;
        throw $e;
    }
    throw new RuntimeException('expected JOIN limit');
}
$aliases = array_map(fn ($i) => "w a$i", range(1,65));
refused($db, 'SELECT a1.id FROM ' . implode(',', $aliases) . ' WHERE a1.id=1');
refused($db, 'SELECT a1.id FROM ' . implode(',', array_slice($aliases,0,10)));
refused($db, 'SELECT a1.id FROM ' . implode(' CROSS JOIN ', array_slice($aliases,0,10)));
refused($db, 'SELECT a1.id FROM ' . implode(',', array_slice($aliases,0,10)) . ' WHERE a1.id=1 LIMIT 1');
echo "PASS wide join limits\n";
