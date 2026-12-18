<?php

declare(strict_types=1);

require __DIR__ . '/../src/KeyEnvelope.php';

use GrugletDB\KeyEnvelope;

try {
    $args = array_slice($argv, 2);
    $cmd = $argv[1] ?? '';
    switch ($cmd) {
        case 'create':
        case 'wrap':
            if (count($args) !== ($cmd === 'create' ? 2 : 3))
                throw new InvalidArgumentException('create ENVELOPE KEK | wrap ENVELOPE KEK RAW_MASTER');
            KeyEnvelope::create($args[0], $args[1], $args[2] ?? null);
            break;
        case 'rotate':
            if (count($args) !== 3) throw new InvalidArgumentException('rotate ENVELOPE OLD_KEK NEW_KEK');
            KeyEnvelope::rotate(...$args);
            break;
        case 'verify':
            if (count($args) !== 2) throw new InvalidArgumentException('verify ENVELOPE KEK');
            KeyEnvelope::fromFiles(...$args);
            break;
        default:
            throw new InvalidArgumentException(
                'Commands: create, wrap, rotate, verify. All paths must be outside database/archive. Offline administration only.'
            );
    }
    echo "OK\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
