<?php

declare(strict_types=1);

require __DIR__ . '/../src/Backup.php';

use GrugletDB\{Aes256Gcm, LocalStore, BackupRepository};
use function GrugletDB\openDatabase;

require_once __DIR__ . '/../src/KeyEnvelope.php';

function store(string $path): LocalStore {
    return new LocalStore($path, encryption: GrugletDB\KeyEnvelope::fromEnvironment($path));
}

function existing(string $path): LocalStore {
    if (!is_file($path . '/HEAD')) throw new InvalidArgumentException('HEAD not found: ' . $path);
    return store($path);
}

function sourceDatabase(string $path): GrugletDB\Database {
    $s = existing($path);
    $head = $s->head();
    $m = $head === null ? null : GrugletDB\Codec::decode($s->get($head));
    return openDatabase('lsm-o1', $s, 0);
}

function fresh(string $path): LocalStore {
    if (file_exists($path) && (!is_dir($path) || (new FilesystemIterator($path))->valid()))
        throw new InvalidArgumentException('Destination must be new or empty');
    return store($path);
}

function timeUs(string $value): int {
    if (!preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/D', $value))
        throw new InvalidArgumentException('Use ISO 8601 timestamp with timezone');
    $d = new DateTimeImmutable($value);
    $err = DateTimeImmutable::getLastErrors();
    if ($err !== false && ($err['warning_count'] || $err['error_count']))
        throw new InvalidArgumentException('Invalid timestamp');
    return (int) $d->format('U') * 1000000 + (int) $d->format('u');
}

try {
    $cmd = $argv[1] ?? '';
    $a = array_slice($argv, 2);
    $n = count($a);
    $result = match ($cmd) {
        'full',
        'incremental' => $n === 2
            ? (new BackupRepository($cmd === 'full' ? fresh($a[1]) : existing($a[1])))->capture(
                sourceDatabase($a[0]),
                $cmd === 'incremental'
            )
            : throw new InvalidArgumentException('SOURCE ARCHIVE required'),
        'list' => $n === 1
            ? (new BackupRepository(existing($a[0])))->entries()
            : throw new InvalidArgumentException('ARCHIVE required'),
        'verify' => $n === 1
            ? (new BackupRepository(existing($a[0])))->verify()
            : throw new InvalidArgumentException('ARCHIVE required'),
        'restore' => $n === 2 || ($n === 4 && in_array($a[2], ['--snapshot', '--at'], true))
            ? (new BackupRepository(existing($a[0])))->restore(
                fresh($a[1]),
                ($a[2] ?? null) === '--snapshot' ? $a[3] : null,
                ($a[2] ?? null) === '--at' ? timeUs($a[3]) : null
            )
            : throw new InvalidArgumentException('ARCHIVE DEST [--snapshot ID|--at ISO8601]'),
        'retain' => $n === 2 && preg_match('/\A[1-9][0-9]*\z/D', $a[1])
            ? ['removed' => (new BackupRepository(existing($a[0])))->retain((int) $a[1])]
            : throw new InvalidArgumentException('ARCHIVE COUNT required'),
        'gc' => $n === 1
            ? (new BackupRepository(existing($a[0])))->collect()
            : throw new InvalidArgumentException('ARCHIVE required'),
        'checkpoint-create' => ($n === 2 || $n === 3)
            ? ['snapshot' => existing($a[0])->createCheckpoint($a[1], $a[2] ?? null)]
            : throw new InvalidArgumentException('DATABASE NAME [SOURCE_CHECKPOINT] required'),
        'checkpoint-list' => $n === 1
            ? existing($a[0])->checkpoints()
            : throw new InvalidArgumentException('DATABASE required'),
        'checkpoint-delete' => $n === 2 ? (function () use ($a) {
            existing($a[0])->deleteCheckpoint($a[1]);
            return ['deleted' => true];
        })() : throw new InvalidArgumentException('DATABASE NAME required'),
        default => throw new InvalidArgumentException(
            'Commands: full, incremental, list, verify, restore, retain, gc, checkpoint-create, checkpoint-list, checkpoint-delete'
        )
    };
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
    if ($result['busy'] ?? false) exit(2);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
