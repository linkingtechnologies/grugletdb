<?php
declare(strict_types=1);
// Helper of csv_cross.py: `encode FILE` reads typed rows (JSON) and prints each CSV line base64 encoded, one per row;
// `decode FILE` reads CSV and prints the decoded rows as typed JSON. Types: n null, i integer (string), r real (hex of
// the 8 byte big endian double), s text (hex), b blob (hex).
require __DIR__ . '/../../src/Csv.php';
use GrugletDB\{Csv, CsvError};
use GrugletDB\Sql\Blob;

function typed(mixed $v): array {
    if ($v === null) return ['n'];
    if (is_int($v)) return ['i', (string)$v];
    if (is_float($v)) return ['r', bin2hex(pack('E', $v))];
    if ($v instanceof Blob) return ['b', bin2hex($v->bytes)];
    return ['s', bin2hex($v)];
}

function untyped(array $t): mixed {
    return match ($t[0]) {
        'n' => null,
        'i' => (int)$t[1],
        'r' => unpack('E', hex2bin($t[1]))[1],
        'b' => new Blob(hex2bin($t[1])),
        's' => hex2bin($t[1]),
    };
}

$data = file_get_contents($argv[2]);
if ($argv[1] === 'encode') {
    $out = [];
    foreach (json_decode($data, true) as $row) $out[] = base64_encode(Csv::encodeRow(array_map('untyped', $row)));
    echo json_encode($out), "\n";
} else {
    try {
        echo json_encode(['ok' => true, 'rows' => array_map(fn($r) => array_map('typed', $r), Csv::decode($data))]), "\n";
    } catch (CsvError $e) {
        echo json_encode(['ok' => false]), "\n";
    }
}
