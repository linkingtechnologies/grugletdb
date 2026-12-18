<?php

// SPDX-License-Identifier: LGPL-3.0-only
// Disposable synthetic-data quickstart. Never opens an existing database path.
declare(strict_types=1);

require_once __DIR__ . '/../src/GrugletDB.php';

use GrugletDB\LocalStore;
use function GrugletDB\openSql;

if ($argc !== 1) throw new InvalidArgumentException('Usage: php -n examples/quickstart.php');

umask(0077);

$parent = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'grugletdb-demo-'
    . bin2hex(random_bytes(16));

if (!mkdir($parent, 0700)) throw new RuntimeException('Cannot create private demo directory');

$path = $parent . DIRECTORY_SEPARATOR . 'db';

$db = openSql(new LocalStore($path));

$db->execute('CREATE TABLE customers(id INTEGER PRIMARY KEY, name TEXT NOT NULL)');

$db->beginTransaction();

try {
    $db->execute('INSERT INTO customers VALUES(?,?)', [1, 'Mario']);
    $db->execute('INSERT INTO customers VALUES(?,?)', [2, 'Luigi']);
    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    throw $e; // Never retry an uncertain commit blindly.
}

unset($db);

$db = openSql(new LocalStore($path));

$rows = $db->query('SELECT id,name FROM customers ORDER BY id')->rows;

if ($rows !== [[1, 'Mario'], [2, 'Luigi']]) throw new RuntimeException('Unexpected reopened data');

echo json_encode(['status' => 'demo_ok', 'database' => $path, 'rows' => $rows], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)
    . PHP_EOL;
