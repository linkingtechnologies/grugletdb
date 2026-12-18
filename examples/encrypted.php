<?php

declare(strict_types=1);

require __DIR__ . '/../src/GrugletDB.php';

if ($argc !== 3)
    throw new InvalidArgumentException(
        'Usage: php -n examples/encrypted.php DATABASE_DIR EXTERNAL_RAW_32_BYTE_KEY_FILE'
    );

$keyPath = realpath($argv[2]);

$dbPath = realpath($argv[1]);

if ($keyPath === false || ($dbPath !== false && str_starts_with($keyPath, $dbPath . DIRECTORY_SEPARATOR)))
    throw new InvalidArgumentException('Key file must exist outside database directory');

$provider = GrugletDB\Aes256Gcm::fromKeyFile($keyPath);

$store = new GrugletDB\LocalStore($argv[1], encryption: $provider);

$db = GrugletDB\openSql($store);

$db->execute('CREATE TABLE IF NOT EXISTS customers(id INTEGER PRIMARY KEY,name TEXT)');

if (!$db->query('SELECT id FROM customers WHERE id=1')->rows)
    $db->execute('INSERT INTO customers VALUES(?,?)', [1, 'Mario Rossi']);

print_r($db->query('SELECT * FROM customers WHERE id=1')->fetchAssoc());
