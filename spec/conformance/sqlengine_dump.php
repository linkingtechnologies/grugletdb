<?php
declare(strict_types=1);

// SPDX-License-Identifier: LGPL-3.0-only
// Opens existing LocalStore directories (<root>/<id>) with openSql and runs read statements on each.
// Usage: php sqlengine_dump.php ROOT [ENGINE] < [{"id":..., "steps":[sql,...]}]
// Prints [{"id":..., "steps":[{status:'ok', columns, rows (Values::tag), affected} | {status:'error', class, message}]}].
require __DIR__ . '/../../src/Sql.php';

use GrugletDB\LocalStore;
use GrugletDB\Sql\Values;
use function GrugletDB\openSql;

$root = $argv[1] ?? throw new InvalidArgumentException('store root required');
$engine = $argv[2] ?? (getenv('GRUGLETDB_TEST_ENGINE') ?: 'lsm-o1');
$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$out = [];
foreach ($input as $case) {
    $db = openSql(new LocalStore($root . '/' . $case['id']), $engine);
    $steps = [];
    foreach ($case['steps'] as $sql) {
        try {
            $r = $db->execute($sql, []);
            $steps[] = [
                'status' => 'ok',
                'columns' => array_values($r->columns),
                'rows' => array_map(fn($row) => array_map(Values::tag(...), $row), $r->rows),
                'affected' => $r->affected,
            ];
        } catch (Throwable $e) {
            $steps[] = ['status' => 'error', 'class' => get_class($e), 'message' => $e->getMessage()];
        }
    }
    if ($db->inTransaction()) {
        $db->rollback();
    }
    $out[] = ['id' => $case['id'], 'steps' => $steps];
}
echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
