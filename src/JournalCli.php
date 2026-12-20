<?php

declare(strict_types=1);

// SPDX-License-Identifier: LGPL-3.0-only
// journal-verify and journal-replay commands of bin/grugletdb.php. python/grugletdb/cli/journalcmd.py is the mirror:
// same arguments, same JSON line on stdout, same exit codes (0 ok, 4 gaps, 1 error or mismatch, 2 busy).
require_once __DIR__ . '/JournalTools.php';
require_once __DIR__ . '/KeyEnvelope.php';

use GrugletDB\{CanonicalJson, Export, StorageBusy};

const JOURNAL_USAGE = 'journal-verify JOURNAL_DIR [DATABASE_DIR]; journal-replay JOURNAL_DIR NEW_DATABASE_DIR [--to-seq=N | --at=ISO8601] [--source=DATABASE_DIR]';

function journalCli(array $argv): int {
    $op = $argv[1];
    $args = [];
    $toSeq = null;
    $at = null;
    $source = null;
    try {
        foreach (array_slice($argv, 2) as $a) {
            if ($op === 'journal-replay' && str_starts_with($a, '--to-seq=')) {
                if ($toSeq !== null || $at !== null || preg_match('/\A[0-9]{1,15}\z/D', substr($a, 9)) !== 1) throw new InvalidArgumentException('Usage');
                $toSeq = (int) substr($a, 9);
            } elseif ($op === 'journal-replay' && str_starts_with($a, '--at=')) {
                if ($toSeq !== null || $at !== null) throw new InvalidArgumentException('Usage');
                $at = substr($a, 5);
                Export::isoToMicros($at);
            } elseif ($op === 'journal-replay' && str_starts_with($a, '--source=')) {
                if ($source !== null || strlen($a) === 9) throw new InvalidArgumentException('Usage');
                $source = substr($a, 9);
            } elseif (str_starts_with($a, '--')) throw new InvalidArgumentException('Usage');
            else $args[] = $a;
        }
        if ($op === 'journal-verify' ? (count($args) < 1 || count($args) > 2) : count($args) !== 2) throw new InvalidArgumentException('Usage');
    } catch (InvalidArgumentException) {
        fwrite(STDERR, 'Usage: php -n bin/grugletdb.php ' . JOURNAL_USAGE . PHP_EOL);
        return 1;
    }
    try {
        if (!is_file($args[0] . '/commits.csv') || !is_file($args[0] . '/journal.json')) throw new GrugletDB\JournalError('Journal directory not found');
        if ($op === 'journal-verify') {
            $enc = isset($args[1]) ? GrugletDB\KeyEnvelope::fromEnvironment($args[1]) : null;
            [$r, $code] = GrugletDB\JournalTools::verify($args[0], $args[1] ?? null, $enc);
        } else {
            $enc = GrugletDB\KeyEnvelope::fromEnvironment($args[1]);
            [$r, $code] = GrugletDB\JournalTools::replay($args[0], $args[1], $toSeq, $at, $source, $enc);
        }
        echo CanonicalJson::encode($r) . PHP_EOL;
        return $code;
    } catch (StorageBusy) {
        echo CanonicalJson::encode(['status' => 'busy', 'reason' => 'lock_contention']) . PHP_EOL;
        return 2;
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage() . PHP_EOL);
        echo CanonicalJson::encode(['status' => 'error', 'error' => $e instanceof GrugletDB\JournalError || $e instanceof GrugletDB\ExportError ? $e->getMessage() : 'store_or_configuration_unavailable']) . PHP_EOL;
        return 1;
    }
}
