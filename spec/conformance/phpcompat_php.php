<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
// PHP side of phpcompat_cross.py: reads {"b64":[...],"expiry":[...],"json":[...],"runs":[[run, allowPacked]...]} on stdin.
require __DIR__ . '/../../src/Storage.php';
require __DIR__ . '/../../src/RunDescriptor.php';
use GrugletDB\{RunDescriptor, StorageError};

$in = json_decode(stream_get_contents(STDIN), true);
$out = ['b64' => [], 'expiry' => [], 'json' => [], 'runs' => []];
foreach ($in['b64'] as $s) {
    $r = base64_decode($s, true);
    $out['b64'][] = $r === false ? null : bin2hex($r);
}
foreach ($in['expiry'] as $s) {
    try {
        $d = new DateTimeImmutable($s);
        $e = DateTimeImmutable::getLastErrors();
        if ($e !== false && ($e['warning_count'] || $e['error_count'])) throw new RuntimeException();
        $out['expiry'][] = $d->getTimestamp();
    } catch (Throwable) {
        $out['expiry'][] = null;
    }
}
foreach ($in['json'] as $s) {
    try {
        json_decode($s, true, 32, JSON_THROW_ON_ERROR);
        $out['json'][] = true;
    } catch (JsonException) {
        $out['json'][] = false;
    }
}
foreach ($in['runs'] as [$run, $packed]) {
    try {
        $out['runs'][] = ['ok', json_encode(RunDescriptor::fromArray($run, $packed)->toArray(), JSON_UNESCAPED_SLASHES)];
    } catch (StorageError $e) {
        $out['runs'][] = ['err', $e->getMessage()];
    }
}
echo json_encode($out, JSON_UNESCAPED_SLASHES), "\n";
