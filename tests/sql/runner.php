<?php

declare(strict_types=1);

// SPDX-License-Identifier: LGPL-3.0-only
// Reads a JSON list of SQL statements on stdin and writes one JSON outcome per statement. A statement is a
// string, or [sql, parameters]. --durable syncs a local store, --encrypted encrypts it with a fixed test key.
// With --reopen every statement runs on a database that is closed and reopened afterwards,
// and the SELECT statements of the script run again on the reopened store.
require __DIR__ . '/../../src/GrugletDB.php';

$stream = in_array('--stream', $argv, true);
$dir = $stream ? null : ($argv[1] ?? null);
$reopen = in_array('--reopen', $argv, true);
$durable = in_array('--durable', $argv, true);
$key = in_array('--encrypted', $argv, true) ? new GrugletDB\Aes256Gcm(str_repeat('k', 32)) : null;
$open = static function () use ($dir, $durable, $key) {
    $store = $dir ? new GrugletDB\LocalStore($dir, $durable, encryption: $key) : new GrugletDB\MemoryStore();
    return GrugletDB\openSql($store, 'lsm-o1', 8, 16, 4);
};
$run = static function ($db, string|array $statement): array {
    [$sql, $params] = is_array($statement) ? $statement : [$statement, []];
    try {
        $r = $db->execute($sql, $params);
        $rows = array_map(static fn($row) => array_map(
            static fn($v) => $v instanceof GrugletDB\Sql\Blob
                ? ['blob' => bin2hex($v->bytes)]
                : (is_float($v) && !is_finite($v) ? ['special' => is_nan($v) ? 'nan' : ($v > 0 ? 'inf' : '-inf')] : $v),
            $row
        ), $r->rows);
        return ['columns' => $r->columns, 'rows' => $rows, 'affected' => $r->affected];
    } catch (GrugletDB\Sql\SqlError $e) {
        return ['error' => $e->getMessage()];
    } catch (Throwable $e) {
        // An engine defect, not a SQL error: the harness reports it even when SQLite also fails.
        return ['error' => get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine(), 'internal' => true];
    }
};
// Optional interactive JSON-lines protocol; the legacy batch API is unchanged.
if ($stream) {
    $db = $open();
    while (($line = fgets(STDIN)) !== false) {
        $statement = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        $start = hrtime(true);
        $result = $run($db, $statement);
        $result['seconds'] = (hrtime(true) - $start) / 1e9;
        echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
        fflush(STDOUT);
    }
    exit(0);
}
$statements = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$db = $open();
$out = [];
foreach ($statements as $i => $sql) {
    // In reopen mode the connection is replaced before each statement, so every statement
    // sees only what earlier statements persisted.
    // (an open transaction stays on its connection: closing it would be a rollback)
    if ($reopen && $i > 0 && !$db->inTransaction()) {
        $db = $open();
    }
    $out[] = $run($db, $sql);
}
echo json_encode($out, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
