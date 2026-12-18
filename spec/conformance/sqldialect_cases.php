<?php
declare(strict_types=1);
// Cases for sqldialect_cross.py: MySQLDialect::compile on every statement of tests/sql/cases/*.sql, on hand-written
// MySQL-subset statements and on mutated variants (including characters the subset rejects).
// Each case is {"sql": hex, "ast": ...} or {"sql": hex, "err": message}. Usage: php sqldialect_cases.php [mutations]
require __DIR__ . '/../../src/Sql.php';

use GrugletDB\Sql\{MySQLDialect, SqlError};

mt_srand(777);
$mutations = (int) ($argv[1] ?? 4);
$statements = [
    'START TRANSACTION', 'start  transaction', '/* a */ START /* b */ TRANSACTION', 'START TRANSACTION READ ONLY',
    'START TRANSACTION; SELECT 1', 'START', 'START WORK', "SELECT 'START TRANSACTION'", 'COMMIT', 'ROLLBACK',
    'INSERT IGNORE INTO t VALUES(1,2)', 'INSERT OR IGNORE INTO t VALUES(1,2)', 'UPDATE OR FAIL t SET a=1',
    'INSERT INTO t VALUES(1,2) ON DUPLICATE KEY UPDATE v=3', 'INSERT INTO t VALUES(1) ON CONFLICT DO NOTHING',
    'CREATE TABLE x(id INT AUTO_INCREMENT)', 'CREATE TABLE x(id INT UNSIGNED)', 'SELECT 1 || 2', 'SELECT "a"',
    "SELECT 'a\\b'", 'SELECT 1--2', 'SELECT 1-- c', "SELECT 1--\tc", 'SELECT 1 --', 'SELECT 1 # c', 'SELECT :x',
    'SELECT ?2', 'SELECT ?', 'SELECT $a', 'SELECT @a', '/*! SELECT 1 */ SELECT 2', 'SELECT /*+ hint */ 1',
    'SELECT 1 /* unterminated', "SELECT 'unterminated", 'SELECT `unterminated', 'SELECT [a] FROM t',
    'SELECT `a``b` FROM `t`', "SELECT 'a''b'", 'REPLACE INTO t VALUES(1,2)', 'SELECT 1 DIV 2', 'SELECT 1 MOD 2',
    'SELECT a REGEXP b', 'SELECT 1 XOR 0', 'SELECT * FROM t STRAIGHT_JOIN u', 'SELECT SQL_CALC_FOUND_ROWS 1',
    'SELECT ignore FROM t', 'SELECT `ignore` FROM t', "SELECT 'ignore'", 'SELECT 1; SELECT 2', 'SELECT 1;', '',
    '   ', '-- c', '/* c */', 'PRAGMA table_info(t)', 'EXPLAIN SELECT 1', 'WITH c AS (SELECT 1) SELECT * FROM c',
    "SELECT \x00", 'SELECT é', 'SELECT 1 /* é */', "SELECT '\xff'", 'select x from t limit ?,?',
    'SELECT a FROM t WHERE b=? AND c=?', 'BEGIN', 'SAVEPOINT s', 'RELEASE s', 'ROLLBACK TO s', 'DROP TABLE t',
    'ALTER TABLE t ADD c', 'VACUUM', 'ANALYZE t', str_repeat('SELECT 1 ', 3) . str_repeat('+1 ', 40),
];
foreach (glob(__DIR__ . '/../../tests/sql/cases/*.sql') as $file) {
    foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '--')) continue;
        $statements[] = $line;
    }
}
$alphabet = ["'", '`', '"', '[', '#', '\\', '-', '/', '*', '!', '+', '|', '?', ':', '$', '@', ' ', "\n", ';', '(', ')', '1', 'x'];
$variants = [];
foreach ($statements as $sql) {
    $variants[$sql] = true;
    $n = strlen($sql);
    for ($k = 0; $k < $mutations && $n > 2; $k++) {
        $variants[substr($sql, 0, mt_rand(1, $n - 1))] = true;
        $at = mt_rand(0, $n - 1);
        $variants[substr($sql, 0, $at) . $alphabet[mt_rand(0, count($alphabet) - 1)] . substr($sql, $at + 1)] = true;
        $variants[substr($sql, 0, $at) . $alphabet[mt_rand(0, count($alphabet) - 1)] . substr($sql, $at)] = true;
    }
}
$dialect = new MySQLDialect();
$cases = [];
foreach (array_keys($variants) as $sql) {
    $sql = (string) $sql;
    try {
        $cases[] = ['sql' => bin2hex($sql), 'ast' => $dialect->compile($sql)];
    } catch (SqlError $e) {
        $cases[] = ['sql' => bin2hex($sql), 'err' => $e->getMessage()];
    }
}
echo json_encode(['cases' => $cases], JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
