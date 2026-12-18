<?php
declare(strict_types=1);
// Emits parser cases for the Python port: every statement of tests/sql/cases/*.sql, plus truncated and
// byte-mutated variants for the error paths. Each case is {"sql": hex, "ast": ...} or {"sql": hex, "err": message}.
// Usage: php sqlparse_cases.php [mutations per statement]
require __DIR__ . '/../../src/Sql.php';

use GrugletDB\Sql\{Parser, SqlError};

mt_srand(424242);
$mutations = (int) ($argv[1] ?? 3);
$statements = [];
foreach (glob(__DIR__ . '/../../tests/sql/cases/*.sql') as $file) {
    foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '--')) continue;
        $statements[$line] = true;
    }
}
$statements = array_keys($statements);
$variants = [];
foreach ($statements as $sql) {
    $variants[$sql] = true;
    $n = strlen($sql);
    for ($k = 0; $k < $mutations && $n > 2; $k++) {
        $cut = mt_rand(1, $n - 1);
        $variants[substr($sql, 0, $cut)] = true;
        $at = mt_rand(0, $n - 1);
        $variants[substr($sql, 0, $at) . substr("(),'\"x1.e+-*/ ", mt_rand(0, 12), 1) . substr($sql, $at + 1)] = true;
    }
}
$cases = [];
foreach (array_keys($variants) as $sql) {
    $sql = (string) $sql;
    try {
        $ast = (new Parser($sql))->parse();
        $cases[] = ['sql' => bin2hex($sql), 'ast' => $ast];
    } catch (SqlError $e) {
        $cases[] = ['sql' => bin2hex($sql), 'err' => $e->getMessage()];
    }
}
echo json_encode(['cases' => $cases], JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
