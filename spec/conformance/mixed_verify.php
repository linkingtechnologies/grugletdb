<?php
declare(strict_types=1);
// Verifier of mixed_writers.py: Integrity::check, then the counters and the log as JSON.
require __DIR__ . '/../../src/Sql.php';
require __DIR__ . '/../../src/Integrity.php';
use GrugletDB\{LocalStore, Integrity};
use GrugletDB\Sql\Connection;
use function GrugletDB\openDatabase;

$database = openDatabase('lsm-o1', new LocalStore($argv[1]));
$db = new Connection($database);
Integrity::check($database, true);
echo json_encode([
    'counters' => $db->query('SELECT id,n FROM counters ORDER BY id')->rows,
    'log' => $db->query('SELECT lang,worker,COUNT(*),MIN(i),MAX(i) FROM log GROUP BY lang,worker ORDER BY lang,worker')->rows,
]), "\n";
