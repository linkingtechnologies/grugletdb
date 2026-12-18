<?php
// SPDX-License-Identifier: LGPL-3.0-only
// Any notice or warning fails an ADOdb test. Deprecations raised by files outside this repository are ignored:
// they are ADOdb's own, and CI runs ADOdb 5.22.12 on PHP releases newer than it (8.4 deprecates the XML calls
// of its schema parser).
declare(strict_types=1);
error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) return false;
    if ($severity === E_DEPRECATED && !str_starts_with($file, dirname(__DIR__, 2) . DIRECTORY_SEPARATOR)) return true;
    throw new ErrorException($message, 0, $severity, $file, $line);
});
