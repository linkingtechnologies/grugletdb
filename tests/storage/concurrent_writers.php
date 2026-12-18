<?php

declare(strict_types=1);

// SPDX-License-Identifier: LGPL-3.0-only
// Several processes insert into one new database at once; every acknowledged row must be there afterwards, with its
// own value, and the database must pass a full integrity check. Uses nothing that only one operating system has.
//   php -n tests/storage/concurrent_writers.php DIRECTORY [processes] [rows per process]
// The rate it prints is information only, never a condition.
require __DIR__ . '/../../src/GrugletDB.php';

use GrugletDB\Integrity;
use GrugletDB\LocalStore;

use function GrugletDB\openDatabase;
use function GrugletDB\openSql;

if ($argc === 5 && $argv[1] === '--worker') {
    [, , $path, $worker, $rows] = $argv;
    $db = openSql(new LocalStore($path));
    for ($i = 0; $i < (int) $rows; $i++) {
        $id = (int) $worker * 100000 + $i;
        $db->execute('INSERT INTO t VALUES(?,?)', [$id, "writer $worker row $i"]);
    }
    echo 'done';
    exit(0);
}

$dir = $argv[1] ?? null;
$processes = (int) ($argv[2] ?? 4);
$rows = (int) ($argv[3] ?? 50);
if ($dir === null || $processes < 1 || $processes > 64 || $rows < 1 || $rows > 100000) {
    fwrite(STDERR, "usage: concurrent_writers.php DIRECTORY [processes] [rows per process]\n");
    exit(2);
}
if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
    throw new RuntimeException('Cannot create ' . $dir);
}
$path = $dir . DIRECTORY_SEPARATOR . 'writers-' . bin2hex(random_bytes(8));
openSql(new LocalStore($path))->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, v TEXT NOT NULL)');

$start = hrtime(true);
$running = [];
for ($worker = 1; $worker <= $processes; $worker++) {
    $errors = "$path.writer-$worker.log";
    $process = proc_open(
        [PHP_BINARY, '-n', __FILE__, '--worker', $path, (string) $worker, (string) $rows],
        [1 => ['pipe', 'w'], 2 => ['file', $errors, 'w']],
        $pipes,
    );
    if ($process === false) {
        throw new RuntimeException('Cannot start writer ' . $worker);
    }
    $running[$worker] = [$process, $pipes[1], $errors];
}
$failed = [];
foreach ($running as $worker => [$process, $output, $errors]) {
    $said = stream_get_contents($output);
    fclose($output);
    $status = proc_close($process);
    if ($status !== 0 || $said !== 'done') {
        $failed[] = "writer $worker ended with $status: " . trim($said . ' ' . file_get_contents($errors));
    }
}
$seconds = (hrtime(true) - $start) / 1e9;
if ($failed !== []) {
    throw new RuntimeException("FAIL writers\n" . implode("\n", $failed));
}

$expected = [];
for ($worker = 1; $worker <= $processes; $worker++) {
    for ($i = 0; $i < $rows; $i++) {
        $expected[] = [$worker * 100000 + $i, "writer $worker row $i"];
    }
}
if (openSql(new LocalStore($path))->query('SELECT id,v FROM t ORDER BY id')->rows !== $expected) {
    throw new RuntimeException('FAIL the table does not hold exactly the acknowledged rows');
}
$report = Integrity::check(openDatabase('lsm-o1', new LocalStore($path), 0), true);
if (($report['ok'] ?? false) !== true) {
    throw new RuntimeException('FAIL integrity: ' . json_encode($report));
}
printf("PASS %d writers, %d rows, integrity ok, %.0f inserts/s\n", $processes, $processes * $rows, count($expected) / $seconds);
