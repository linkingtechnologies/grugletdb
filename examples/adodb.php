<?php

// php -n examples/adodb.php /path/to/adodb.inc.php /path/to/new/db
// For Composer installations require vendor/autoload.php instead of adodb.inc.php.
require $argv[1];
require __DIR__ . '/../drivers/adodb/register.php';

$db = ADONewConnection('grugletdb');

if (!$db->Connect($argv[2] ?? ':memory:')) throw new RuntimeException($db->ErrorMsg());

$db->SetFetchMode(ADODB_FETCH_ASSOC);

if (!$db->Execute('CREATE TABLE IF NOT EXISTS customers (id INTEGER PRIMARY KEY, name TEXT NOT NULL)'))
    throw new RuntimeException($db->ErrorMsg());

$stmt = $db->Prepare('INSERT INTO customers (name) VALUES (?)');

if (!$stmt || !$db->Execute($stmt, ['Mario'])) throw new RuntimeException($db->ErrorMsg());

print_r($db->GetAll('SELECT * FROM customers ORDER BY id'));

$db->Close();
