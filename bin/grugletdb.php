<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Environment.php';

if (in_array($argv[1] ?? '', ['health', 'inspect', 'verify', 'verify-quick', 'tx-status'], true)) {
    require __DIR__ . '/operations.php';
    exit;
}

require __DIR__ . '/../src/Integrity.php';

if (in_array($argv[1] ?? '', ['export', 'import', 'salvage'], true)) {
    require __DIR__ . '/../src/ExportCli.php';
    exit(exportCli($argv));
}

if (in_array($argv[1] ?? '', ['journal-verify', 'journal-replay'], true)) {
    require __DIR__ . '/../src/JournalCli.php';
    exit(journalCli($argv));
}

use GrugletDB\LocalStore;
use function GrugletDB\openDatabase;

try {
    if (
        count($argv) < 3
            || !in_array(
                $argv[1],
                ['compact', 'gc', 'stats', 'integrity_check', 'quick_check', 'repack', 'history'],
                true
            )
    )
        throw new InvalidArgumentException(
            'Usage: php -n bin/grugletdb.php compact|gc|stats|integrity_check|quick_check|repack DATABASE_DIR [retained manifests for gc]; or history DATABASE_DIR [LIMIT]; or health|inspect|verify|verify-quick DATABASE_DIR; tx-status DATABASE_DIR TXID; or export DATABASE_DIR OUT_DIR [--snapshot=ID | --at=ISO8601]; import EXPORT_DIR NEW_DATABASE_DIR; salvage DATABASE_DIR OUT_DIR; journal-verify JOURNAL_DIR [DATABASE_DIR]; journal-replay JOURNAL_DIR NEW_DATABASE_DIR [--to-seq=N | --at=ISO8601] [--source=DATABASE_DIR]'
        );
    if (!is_file($argv[2] . '/HEAD')) throw new InvalidArgumentException('Database HEAD not found');
    require_once __DIR__ . '/../src/KeyEnvelope.php';
    $encryption = GrugletDB\KeyEnvelope::fromEnvironment($argv[2]);
    $store = new LocalStore($argv[2], encryption: $encryption, nonBlockingOpen: $argv[1] === 'gc');
    $db = openDatabase('lsm-o1', $store, 0);
    switch ($argv[1]) {
        case 'integrity_check':
        case 'quick_check':
            $result = GrugletDB\Integrity::check($db, $argv[1] === 'integrity_check');
            break;
        case 'repack':
            $result = ['repacked' => $db->compact(1)];
            break;
        case 'compact':
            $result = ['compacted' => $db->compact()];
            break;
        case 'gc':
            $result = $db->collect(isset($argv[3]) ? (int) $argv[3] : 8);
            break;
        case 'history':
            $result = $db->history(isset($argv[3]) ? (int) $argv[3] : 100);
            break;
        case 'stats':
            $t = $db->begin();
            try {
                $result = ['snapshot' => $t->snapshot, 'runs' => count($db->state($t->snapshot)['runs'])];
            } finally {
                $t->rollback();
            }
            break;
    }
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
    if ($result['busy'] ?? false) exit(2);
} catch (GrugletDB\StorageBusy $e) {
    echo json_encode(['busy' => true, 'deleted' => 0, 'bytes' => 0], JSON_THROW_ON_ERROR) . PHP_EOL;
    exit(2);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
