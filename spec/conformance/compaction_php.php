<?php
declare(strict_types=1);
// Helper of compaction_cross.py: CompactionPolicy::select/selectAdaptive for run-count lists given as JSON in argv[1].
require __DIR__ . '/../../src/CompactionPolicy.php';
use GrugletDB\CompactionPolicy;

$out = [];
foreach (json_decode($argv[1], true) as $counts) {
    $runs = array_map(static fn(int $c): array => ['count' => $c], $counts);
    $row = ['select' => CompactionPolicy::select($runs)];
    $row['adaptive'] = count($runs) >= 8 ? CompactionPolicy::selectAdaptive($runs, 8) : null;
    $out[] = $row;
}
echo json_encode($out), "\n";
