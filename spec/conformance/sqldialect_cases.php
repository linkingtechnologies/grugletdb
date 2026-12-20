<?php
declare(strict_types=1);
// Cases for sqldialect_cross.py: MySQLDialect::compile on every statement of tests/sql/cases/*.sql, on hand-written
// MySQL-subset statements and on mutated variants (including characters the subset rejects).
// Each case is {"sql": hex, "ast": ...} or {"sql": hex, "err": message}. Usage: php sqldialect_cases.php [mutations]
require __DIR__ . '/../../src/Sql.php';

use GrugletDB\Sql\{MySQLDialect, Sql92Dialect, SqlError};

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
$sql92 = ($argv[2] ?? '') === 'sql92';
if ($sql92) {
    $statements = array_merge([
        'START TRANSACTION', 'COMMIT WORK', 'ROLLBACK WORK', 'BEGIN WORK', 'START WORK', 'SET TRANSACTION READ ONLY',
        'SELECT CHAR_LENGTH(a), CHARACTER_LENGTH(a), OCTET_LENGTH(a) FROM t', 'SELECT CHAR_LENGTH() FROM t',
        'SELECT SUBSTRING(a FROM 2 FOR 3) FROM t', 'SELECT SUBSTRING(a FROM 2) FROM t',
        'SELECT SUBSTRING(a, 2, 3) FROM t', 'SELECT SUBSTRING(a FROM) FROM t', 'SELECT SUBSTRING(FROM 1) FROM t',
        "SELECT TRIM(BOTH ' ' FROM a), TRIM(LEADING 'x' FROM a), TRIM(TRAILING FROM a), TRIM(' ' FROM a), TRIM(a) FROM t",
        'SELECT TRIM(BOTH FROM) FROM t', "SELECT POSITION('n' IN a) FROM t", 'SELECT POSITION(a) FROM t',
        'SELECT POSITION(SUBSTRING(a FROM 1 FOR 2) IN b) FROM t', 'SELECT TRIM(SUBSTRING(a FROM 1) ) FROM t',
        'SELECT SUBSTRING(a FROM (SELECT 1)) FROM t', 'SELECT SUBSTRING(a FROM 1', 'SELECT TRIM(',
        "SELECT * FROM t WHERE d = DATE '2020-01-05'", "SELECT DATE '2020-13-01'", "SELECT DATE '2020-1-5'",
        "SELECT TIME '10:00:00', TIME '25:00:00', TIME '10:00:00.5'", "SELECT TIMESTAMP '2020-01-05 10:00:00'",
        "SELECT TIMESTAMP '2020-01-05T10:00:00'", 'SELECT DATE FROM t', 'CREATE TABLE x(d DATE, t TIME, s TIMESTAMP)',
        'SELECT a FROM t WHERE a = ANY (SELECT b FROM u)', 'SELECT a FROM t WHERE a = SOME (SELECT b FROM u)',
        'SELECT a FROM t WHERE a <> ALL (SELECT b FROM u)', 'SELECT a FROM t WHERE a != ALL (SELECT b FROM u)',
        'SELECT a FROM t WHERE a > ALL (SELECT b FROM u)', 'SELECT a FROM t WHERE a = ALL (SELECT b FROM u)',
        'SELECT a FROM t WHERE a <> ANY (SELECT b FROM u)', 'SELECT a FROM t WHERE a < SOME (SELECT b FROM u)',
        'SELECT a FROM t FETCH FIRST ROW ONLY', 'SELECT a FROM t FETCH FIRST 5 ROWS ONLY',
        'SELECT a FROM t WHERE a >= ANY (SELECT b FROM u WHERE u.c = t.a)', 'SELECT a FROM t WHERE NOT a < ALL (SELECT b FROM u)',
        'SELECT a > ALL (SELECT b FROM u) FROM t', 'SELECT a FROM t WHERE a > ALL (1, 2)', 'SELECT a FROM t WHERE a > ALL (b)',
        'SELECT a FROM t WHERE (a, b) > ALL (SELECT a, b FROM u)', 'SELECT a FROM t WHERE a > ALL SELECT b FROM u',
        'SELECT a FROM t WHERE a == ALL (SELECT b FROM u)', 'SELECT a FROM t WHERE a > ALL (SELECT b FROM u) AND a < ANY (SELECT b FROM u)',
        'CREATE VIEW v AS SELECT a FROM t WHERE a > ALL (SELECT b FROM u)', 'DROP INDEX i CASCADE', 'DROP SCHEMA s CASCADE',
        'DROP TABLE IF EXISTS t CASCADE', 'DROP VIEW v CASCADE', 'DROP TABLE t CASCADE x',
        'SELECT a FROM t FETCH NEXT 2 ROWS ONLY;', 'SELECT a FROM t ORDER BY a FETCH FIRST ? ROWS ONLY',
        'SELECT a FROM t FETCH FIRST 5 ROWS', 'SELECT a FROM t FETCH 5', 'SELECT a FROM t FETCH FIRST 5 ROWS ONLY x',
        'SELECT a FROM (SELECT a FROM t FETCH FIRST 1 ROWS ONLY)', 'DROP TABLE t RESTRICT', 'DROP TABLE t CASCADE',
        'DROP VIEW v RESTRICT', 'DROP TABLE t', 'CREATE SCHEMA s', 'CREATE DOMAIN d AS INTEGER',
        'CREATE ASSERTION a CHECK (1=1)', 'GRANT SELECT ON t TO PUBLIC', 'REVOKE SELECT ON t FROM PUBLIC',
        'DECLARE c CURSOR FOR SELECT 1', 'SELECT * FROM t NATURAL JOIN u', 'SELECT * FROM t JOIN u USING (a)',
        'SELECT * FROM t NATURAL LEFT JOIN u', 'SELECT * FROM t NATURAL LEFT OUTER JOIN u JOIN v USING (a, b)',
        'SELECT * FROM t LEFT JOIN u USING (a) WHERE a = 1', 'SELECT * FROM t JOIN u USING a', 'SELECT * FROM t JOIN u USING ()',
        'SELECT * FROM t JOIN u USING (a, A)', 'SELECT * FROM t NATURAL CROSS JOIN u', 'SELECT * FROM t CROSS JOIN u USING (a)',
        'SELECT * FROM t NATURAL JOIN u ON t.a = u.a', 'SELECT * FROM t NATURAL, u', 'SELECT * FROM t NATURAL u',
        'CREATE VIEW v AS SELECT * FROM t NATURAL JOIN u', 'INSERT INTO x SELECT * FROM t JOIN u USING (a)',
        'SELECT a FROM t NATURAL JOIN u WHERE a > ALL (SELECT b FROM w)', 'SELECT * FROM t RIGHT JOIN u USING (a)',
        'SELECT * FROM t RIGHT JOIN u ON t.a = u.a', 'SELECT * FROM t FULL OUTER JOIN u ON t.a = u.a LEFT JOIN v ON u.a = v.a',
        'SELECT * FROM t NATURAL FULL JOIN u', 'SELECT * FROM t RIGHT JOIN u USING (a)', 'CREATE VIEW v AS SELECT * FROM t RIGHT JOIN u ON 1',
        'SELECT * FROM t FULL u ON 1', 'SELECT * FROM t UNION CORRESPONDING SELECT * FROM u', 'SELECT * FROM t UNION ALL CORRESPONDING BY (a, b) SELECT * FROM u',
        'SELECT a FROM t INTERSECT CORRESPONDING SELECT a FROM u EXCEPT CORRESPONDING BY (a) SELECT a FROM w',
        'SELECT * FROM t UNION CORRESPONDING BY a SELECT * FROM u', 'SELECT * FROM t UNION CORRESPONDING BY () SELECT * FROM u',
        'CREATE VIEW v AS SELECT * FROM t UNION CORRESPONDING SELECT * FROM u', 'SELECT * FROM t CORRESPONDING SELECT 1',
        'WITH RECURSIVE r(n) AS (SELECT 1 UNION CORRESPONDING SELECT n + 1 FROM r) SELECT * FROM r',
        'SELECT a FROM t UNION CORRESPONDING SELECT a FROM u', 'CREATE TEMPORARY TABLE x(a INT)',
        'INSERT INTO t VALUES (1)', 'INSERT OR REPLACE INTO t VALUES (1)', 'INSERT INTO t VALUES(1) ON CONFLICT DO NOTHING',
        'SELECT "a" FROM "t"', 'SELECT a || b FROM t', 'SELECT CURRENT_DATE, CURRENT_TIME, CURRENT_TIMESTAMP FROM t',
        'SELECT CAST(a AS CHAR(5)), COALESCE(a, 1), NULLIF(a, 1) FROM t',
    ], $statements);
}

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
$dialect = $sql92 ? new Sql92Dialect() : new MySQLDialect();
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
