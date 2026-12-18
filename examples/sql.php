<?php

declare(strict_types=1);

require __DIR__ . '/../src/GrugletDB.php';

use GrugletDB\LocalStore;
use function GrugletDB\openSql;

$path = $argv[1] ?? sys_get_temp_dir() . '/grugletdb-example-' . bin2hex(random_bytes(6));

$db = openSql(new LocalStore($path));

$db->execute(
    'CREATE TABLE IF NOT EXISTS customers(id INTEGER PRIMARY KEY, name TEXT NOT NULL, credit NUMERIC DEFAULT 0)'
);

$db->beginTransaction();

try {
    $db->execute('DELETE FROM customers');
    $insert = $db->prepare('INSERT INTO customers VALUES(?,?,?)');
    $insert->execute([1, 'Mario', 10.5]);
    $insert->execute([2, 'Luigi', 20]);
    $db->execute('UPDATE customers SET credit=credit+? WHERE id=?', [5, 1]);
    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    throw $e;
}

$select = $db->prepare('SELECT id,name,credit,typeof(credit) AS credit_type FROM customers WHERE id=?');

print_r($select->execute([1])->fetchAssoc());

print_r($db->query('SELECT count(*) AS customers,sum(credit) AS total FROM customers')->fetchAssoc());
