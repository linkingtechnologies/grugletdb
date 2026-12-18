<?php

declare(strict_types=1);

// SPDX-License-Identifier: LGPL-3.0-only
// One process of tests/sql/application_concurrency.py: init | work <n> <operations> | read | check.
// Every "work" operation is what one HTTP request of an application would do.
require __DIR__ . '/../../src/GrugletDB.php';

use GrugletDB\{Aes256Gcm, Integrity, LocalStore};

[, $mode, $dir] = $argv;
$cipher = getenv('GRUGLET_TEST_ENCRYPT') ? new Aes256Gcm(str_repeat('k', 32)) : null;
$db = GrugletDB\openSql(new LocalStore($dir, encryption: $cipher), 'lsm-o1', 32, 20, 8);
$value = static fn (string $sql, array $p = []) => $db->query($sql, $p)->rows[0][0] ?? null;
const RETRIES = 2000;
const ITEMS = 5;
const MESSAGES = 30;
const STOCK = 100000;

if ($mode === 'init') {
    $db->execute('CREATE TABLE stock(item INTEGER PRIMARY KEY, qty INTEGER NOT NULL CHECK(qty >= 0))');
    $db->execute('CREATE TABLE movements(id INTEGER PRIMARY KEY AUTOINCREMENT, request TEXT NOT NULL UNIQUE, item INTEGER NOT NULL, qty INTEGER NOT NULL)');
    for ($i = 1; $i <= ITEMS; $i++) $db->execute('INSERT INTO stock VALUES(?, ?)', [$i, STOCK]);
    // The same record for every writer, and one record each.
    $db->execute('CREATE TABLE records(id INTEGER PRIMARY KEY, n INTEGER NOT NULL)');
    for ($i = 0; $i <= 32; $i++) $db->execute('INSERT INTO records VALUES(?, 0)', [$i]);
    // Messages: looked up then written inside a transaction, or left to a UNIQUE constraint.
    $db->execute('CREATE TABLE messages(number INTEGER NOT NULL, text TEXT, seen INTEGER NOT NULL)');
    $db->execute('CREATE INDEX messages_number ON messages(number)');
    $db->execute('CREATE TABLE keyed(number INTEGER PRIMARY KEY, seen INTEGER NOT NULL)');
    // Workflow without a transaction: two requests, nothing ties them together.
    $db->execute('CREATE TABLE loose(number INTEGER NOT NULL)');
    echo 'ok';
} elseif ($mode === 'work') {
    [$worker, $operations] = [(int) $argv[3], (int) $argv[4]];
    for ($i = 0; $i < $operations; $i++) {
        $request = "w$worker-$i";
        $item = 1 + ($worker + $i) % ITEMS;
        $qty = 1 + $i % 3;
        // Register a movement and take it from stock; a request sent twice is recorded once.
        for ($sent = 0; $sent < 2; $sent++) {
            $db->transaction(function ($db) use ($request, $item, $qty) {
                if ($db->query('SELECT 1 FROM movements WHERE request = ?', [$request])->rows) return;
                $db->execute('INSERT INTO movements(request, item, qty) VALUES(?, ?, ?)', [$request, $item, $qty]);
                $db->execute('UPDATE stock SET qty = qty - ? WHERE item = ?', [$qty, $item]);
            }, RETRIES);
        }
        $db->execute('UPDATE records SET n = n + 1 WHERE id = 0');
        $db->execute('UPDATE records SET n = n + 1 WHERE id = ?', [$worker + 1]);
        $number = $i % MESSAGES;
        $db->transaction(function ($db) use ($number, $request) {
            if ($db->query('SELECT COUNT(*) FROM messages WHERE number = ?', [$number])->rows[0][0])
                $db->execute('UPDATE messages SET seen = seen + 1, text = ? WHERE number = ?', [$request, $number]);
            else
                $db->execute('INSERT INTO messages VALUES(?, ?, 1)', [$number, $request]);
        }, RETRIES);
        $db->execute('INSERT INTO keyed VALUES(?, 1) ON CONFLICT(number) DO UPDATE SET seen = seen + 1', [$number]);
        if ($value('SELECT COUNT(*) FROM loose WHERE number = ?', [$number]) === 0)
            $db->execute('INSERT INTO loose VALUES(?)', [$number]);
    }
    echo 'ok';
} elseif ($mode === 'read') {
    // A dashboard: several statements in one transaction see one state of the database.
    $reads = 0;
    $inconsistent = 0;
    $until = $dir . '.done';
    do {
        $db->beginTransaction();
        $left = $value('SELECT SUM(qty) FROM stock');
        $moved = $value('SELECT IFNULL(SUM(qty), 0) FROM movements');
        $db->rollBack();
        if ($left + $moved !== ITEMS * STOCK) $inconsistent++;
        $reads++;
        clearstatcache();
    } while (!is_file($until));
    echo json_encode(['reads' => $reads, 'inconsistent' => $inconsistent]);
} else {
    $rows = static fn (string $sql) => $db->query($sql)->rows;
    $raw = GrugletDB\openDatabase('lsm-o1', new LocalStore($dir, encryption: $cipher), 0);
    echo json_encode([
        'movements' => $value('SELECT COUNT(*) FROM movements'),
        'balance' => $value('SELECT (SELECT SUM(qty) FROM stock) + (SELECT SUM(qty) FROM movements)'),
        'per_item' => $value('SELECT COUNT(*) FROM stock s WHERE s.qty != ? - IFNULL((SELECT SUM(qty) FROM movements m WHERE m.item = s.item), 0)', [STOCK]),
        'shared' => $value('SELECT n FROM records WHERE id = 0'),
        'own' => $rows('SELECT DISTINCT n FROM records WHERE id > 0 AND n > 0'),
        'messages' => $rows('SELECT COUNT(*), COUNT(DISTINCT number), SUM(seen) FROM messages')[0],
        'keyed' => $rows('SELECT COUNT(*), SUM(seen) FROM keyed')[0],
        'loose' => $rows('SELECT COUNT(*), COUNT(DISTINCT number) FROM loose')[0],
        'integrity' => Integrity::check($raw, true)['ok'],
    ]);
}
