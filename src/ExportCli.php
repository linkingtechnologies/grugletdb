<?php

declare(strict_types=1);

// SPDX-License-Identifier: LGPL-3.0-only
// export, import and salvage commands of bin/grugletdb.php. python/grugletdb/cli/exportcmd.py is the mirror:
// same arguments, same JSON line on stdout, same exit codes.
require_once __DIR__ . '/Salvage.php';
require_once __DIR__ . '/KeyEnvelope.php';

use GrugletDB\{CanonicalJson, Export, ExportError, Importer, LocalStore, Salvage, StorageBusy};

const EXPORT_USAGE = 'export DATABASE_DIR OUT_DIR [--snapshot=ID | --at=ISO8601]; import EXPORT_DIR NEW_DATABASE_DIR; salvage DATABASE_DIR OUT_DIR';

function exportCliOut(array $r, int $code): int {
    echo CanonicalJson::encode($r) . PHP_EOL;
    return $code;
}

/** Runs export, import or salvage; $argv[1] is the command. Returns the exit code (0 ok, 4 partial salvage, 2 busy, 1 error). */
function exportCli(array $argv): int {
    $op = $argv[1];
    $args = [];
    $snapshot = null;
    $at = null;
    try {
        foreach (array_slice($argv, 2) as $a) {
            if ($op === 'export' && str_starts_with($a, '--snapshot=')) {
                if ($snapshot !== null || $at !== null) throw new InvalidArgumentException('Usage');
                $snapshot = substr($a, 11);
                if (preg_match('/\A[0-9a-f]{64}\z/D', $snapshot) !== 1) throw new InvalidArgumentException('Usage');
            } elseif ($op === 'export' && str_starts_with($a, '--at=')) {
                if ($snapshot !== null || $at !== null) throw new InvalidArgumentException('Usage');
                $at = substr($a, 5);
                Export::isoToMicros($at);
            } elseif (str_starts_with($a, '--')) throw new InvalidArgumentException('Usage');
            else $args[] = $a;
        }
        if (count($args) !== 2) throw new InvalidArgumentException('Usage');
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, 'Usage: php -n bin/grugletdb.php ' . EXPORT_USAGE . PHP_EOL);
        return 1;
    }
    [$src, $dst] = $args;
    try {
        if ($op === 'import') {
            if (!is_file($src . '/' . Export::MANIFEST)) throw new ExportError('Export directory not found');
            $r = Importer::import($src, $dst, GrugletDB\KeyEnvelope::fromEnvironment($dst));
            return exportCliOut(['status' => 'ok'] + $r, 0);
        }
        if (!is_dir($src) || is_link($src) || !is_dir($src . '/objects')) throw new ExportError('Existing store required');
        $enc = GrugletDB\KeyEnvelope::fromEnvironment($src);
        if ($op === 'salvage') {
            [$r, $code] = Salvage::run($src, $dst, $enc);
            return exportCliOut([
                'status' => $r['status'],
                'partial' => $r['partial'],
                'chosen_snapshot' => $r['chosen_snapshot'],
                'tables' => count($r['tables']),
                'rows' => $r['rows'],
                'skipped_snapshots' => count($r['skipped_snapshots']),
                'unreadable_objects' => count($r['unreadable_objects']),
            ], $code);
        }
        if (!is_file($src . '/STORAGE_MODE') || !is_file($src . '/commit.lock')) throw new ExportError('Existing store required');
        $r = Export::exportStore(LocalStore::forInspection($src, $enc), $dst, $snapshot, $at);
        return exportCliOut([
            'status' => 'ok',
            'snapshot' => $r['snapshot'],
            'time_us' => $r['time_us'],
            'tables' => count($r['tables']),
            'rows' => $r['rows'],
            'views' => $r['views'],
        ], 0);
    } catch (StorageBusy $e) {
        return exportCliOut(['status' => 'busy', 'reason' => 'lock_contention'], 2);
    } catch (Throwable $e) {
        $detail = $e->getPrevious()?->getMessage();
        fwrite(STDERR, $e->getMessage() . ($detail !== null ? ': ' . $detail : '') . PHP_EOL);
        return exportCliOut(['status' => 'error', 'error' => $e instanceof ExportError ? $e->getMessage() : 'store_or_configuration_unavailable'], 1);
    }
}
