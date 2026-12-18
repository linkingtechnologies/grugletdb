<?php

declare(strict_types=1);

// Reads a JSON list of SQL statements on stdin, writes one JSON outcome per statement.
require __DIR__ . '/../../src/GrugletDB.php';

$store = isset($argv[1]) ? new GrugletDB\LocalStore($argv[1], durable: false) : new GrugletDB\MemoryStore();
$db = GrugletDB\openSql($store, 'lsm-o1', 8, 16, 4);

$out = [];
foreach (json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR) as $sql) {
    try {
        $result = $db->execute($sql);
        $out[] = ['columns' => $result->columns, 'rows' => $result->rows, 'affected' => $result->affected];
    } catch (GrugletDB\Sql\SqlError $e) {
        $out[] = ['error' => $e->getMessage()];
    }
}
echo json_encode($out, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
