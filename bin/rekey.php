<?php

declare(strict_types=1);

require __DIR__ . '/../src/DomainMigration.php';
require __DIR__ . '/../src/KeyEnvelope.php';

use GrugletDB\{DomainMigration, KeyEnvelope, LocalStore, StorageError};
use function GrugletDB\openDatabase;

try {
    if (count($argv) < 3 || count($argv) > 5)
        throw new InvalidArgumentException('Usage: rekey.php SOURCE NEW_DESTINATION [--snapshot=ID] [--kv]');
    $source = realpath($argv[1]);
    $parent = realpath(dirname($argv[2]));
    $base = basename($argv[2]);
    if ($source === false || !is_file($source . '/HEAD') || $parent === false || in_array($base, ['.', '..', ''], true))
        throw new StorageError('Invalid source or destination parent');
    $destination = $parent . '/' . $base;
    if (
        $destination === $source
            || str_starts_with($destination, $source . '/')
            || file_exists($destination)
            || is_link($destination)
    )
        throw new StorageError('Destination must be a new directory outside the source');
    $snapshot = null;
    $sql = true;
    foreach (array_slice($argv, 3) as $arg) {
        if ($arg === '--kv') $sql = false;
        elseif (str_starts_with($arg, '--snapshot=')) {
            $snapshot = substr($arg, 11);
            GrugletDB\Codec::checkId($snapshot);
        } else throw new InvalidArgumentException('Unknown option');
    }
    $src = KeyEnvelope::fromEnvironment($source, 'GRUGLETDB_SRC_');
    $dst = KeyEnvelope::fromEnvironment($destination, 'GRUGLETDB_DST_');
    if ($dst === null) throw new StorageError('Destination key configuration required');
    // Reserve a new directory; never reuse an incomplete migration automatically.
    if (!mkdir($destination, 0700)) throw new StorageError('Cannot reserve new destination directory');
    $store = new LocalStore($source, encryption: $src);
    $head = $store->head();
    if ($head === null) throw new StorageError('Empty source');
    $manifest = GrugletDB\Codec::decode($store->get($head));
    $db = openDatabase('lsm-o1', $store, 0);
    $result = DomainMigration::copy($db, new LocalStore($destination, encryption: $dst), $snapshot, $sql);
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(
        STDERR,
        $e->getMessage() . PHP_EOL . 'Do not cut over. Inspect destination if created; preserve source and both keys.'
            . PHP_EOL
    );
    exit(1);
}
