<?php
declare(strict_types=1);
// Helper of exportsalvage_cross.py: writes a store with PHP, one commit per SQL statement of the JSON list in $argv[2]
// (the key, if any, comes from GRUGLETDB_KEY_FILE like the CLIs).
require __DIR__ . '/../../src/Database.php';
require __DIR__ . '/../../src/Sql.php';
require __DIR__ . '/../../src/KeyEnvelope.php';
use GrugletDB\{KeyEnvelope, LocalStore};
use function GrugletDB\openSql;

$db = openSql(new LocalStore($argv[1], true, encryption: KeyEnvelope::fromEnvironment($argv[1]) ?: null), 'lsm-o1', 0, 0);
foreach (json_decode(file_get_contents($argv[2]), true) as $sql) $db->execute($sql);
