<?php
declare(strict_types=1);
// PHP side of keyenvelope_cross.py.
// Usage: keyenvelope_php.php wrap <hexmaster> <hexkek> | unwrap <hexenvelope> <hexkek>
//        | migrate <source> <sourcekeyfile> <destination> <destkeyfile> [snapshot] | from-files <envelope> <kek>
//        | from-env <store> [prefix]
require __DIR__ . '/../../src/Sql.php';
require __DIR__ . '/../../src/Integrity.php';
require __DIR__ . '/../../src/KeyEnvelope.php';
require __DIR__ . '/../../src/DomainMigration.php';
use GrugletDB\{Aes256Gcm, DomainMigration, KeyEnvelope, LocalStore, StorageError};
use function GrugletDB\openDatabase;

try {
    switch ($argv[1]) {
        case 'wrap':
            echo bin2hex(KeyEnvelope::wrap(hex2bin($argv[2]), hex2bin($argv[3]))), "\n";
            break;
        case 'unwrap':
            echo bin2hex(KeyEnvelope::unwrap(hex2bin($argv[2]), hex2bin($argv[3]))), "\n";
            break;
        case 'migrate':
            $src = new LocalStore($argv[2], encryption: Aes256Gcm::fromKeyFile($argv[3]));
            $dst = new LocalStore($argv[4], encryption: Aes256Gcm::fromKeyFile($argv[5]));
            $r = DomainMigration::copy(openDatabase('lsm-o1', $src, 0), $dst, $argv[6] ?? null, true);
            unset($r['elapsed_ms'], $r['source_integrity']['seconds'], $r['destination_integrity']['seconds']);
            echo json_encode($r), "\n";
            break;
        case 'from-files':
            echo KeyEnvelope::fromFiles($argv[2], $argv[3])->domain(), "\n";
            break;
        case 'from-env':
            echo KeyEnvelope::fromEnvironment($argv[2], $argv[3] ?? 'GRUGLETDB_')?->domain() ?? 'none', "\n";
            break;
        default:
            throw new InvalidArgumentException('mode');
    }
} catch (Throwable $e) {
    echo 'ERROR ', $e->getMessage(), "\n";
    exit(1);
}
