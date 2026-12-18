<?php
declare(strict_types=1);
// Helper of integrity_cross.py: PHP Integrity::check of a local store, as JSON (or the error message).
require __DIR__ . '/../../src/Sql.php';
require __DIR__ . '/../../src/Integrity.php';
use GrugletDB\{LocalStore, Integrity, StorageError};
use function GrugletDB\openDatabase;

try {
    $r = Integrity::check(openDatabase('lsm-o1', new LocalStore($argv[1])), true);
    unset($r['seconds'], $r['physical']);
    echo json_encode(['ok' => true] + $r), "\n";
} catch (StorageError $e) {
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]), "\n";
}
