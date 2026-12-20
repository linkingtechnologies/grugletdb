<?php

declare(strict_types=1);

namespace GrugletDB;

require_once __DIR__ . '/Sql/Connection.php';

// SQL users never handle snapshot ids, so old history is collected automatically.
// Pass $collectEvery = 0 to keep every snapshot, for example for incremental backups.
function openSql(
    ObjectStore&CommitStore $store,
    string $engine = 'lsm-o1',
    int $compactThreshold = 32,
    int $collectEvery = 256,
    int $retain = 64,
    ?Sql\SqlDialect $dialect = null,
    ?string $journal = null,
    bool $journalSync = false
): Sql\Connection {
    return new Sql\Connection(openDatabase($engine, $store, $compactThreshold, $collectEvery, $retain, $journal, $journalSync), $dialect);
}

