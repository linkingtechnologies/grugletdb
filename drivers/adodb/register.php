<?php

/** Register through ADOdb's documented factory hook; does not modify vendor files. */
require_once __DIR__ . '/adodb-grugletdb.inc.php';

if (!defined('GRUGLETDB_ADODB_REGISTERED')) {
    define('GRUGLETDB_ADODB_REGISTERED', true);
    $previous = $GLOBALS['ADODB_NEWCONNECTION'] ?? null;
    $GLOBALS['ADODB_NEWCONNECTION'] = static function ($driver) use ($previous) {
        if (is_string($driver) && strtolower($driver) === 'grugletdb')
            return new ADODB_grugletdb();
        return is_callable($previous) ? $previous($driver) : null;
    };
}
