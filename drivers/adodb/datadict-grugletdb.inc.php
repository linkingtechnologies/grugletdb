<?php

/**
 * GrugletDB data dictionary for ADOdb 5.x. LGPL-3.0-only. Original GrugletDB code.
 *
 * ADOdb's NewDataDictionary() looks for datadict/datadict-<driver>.inc.php inside the ADOdb tree; to use that
 * entry point copy this file there, or call $db->NewDataDictionary() on the GrugletDB connection.
 * GrugletDB follows SQLite's SQL, with ALTER TABLE ... DROP COLUMN and RENAME COLUMN, so column drops and
 * renames are real statements here (ADOdb's own SQLite dictionary can only return nothing for them).
 * Changing the type of an existing column is not supported by SQLite semantics and returns no statements.
 */
if (!class_exists('ADODB_DataDict')) {
    throw new LogicException('Load adodb-datadict.inc.php before the GrugletDB data dictionary.');
}

require_once __DIR__ . '/TypeMap.php';

class ADODB2_grugletdb extends ADODB_DataDict {
    var $databaseType = 'grugletdb';
    var $seqField = false;
    var $addCol = ' ADD COLUMN';
    var $dropTable = 'DROP TABLE %s';
    var $dropIndex = 'DROP INDEX %s';
    var $renameTable = 'ALTER TABLE %s RENAME TO %s';
    var $dropCol = 'ALTER TABLE %s DROP COLUMN %s';
    var $renameColumn = 'ALTER TABLE %s RENAME COLUMN %s TO %s';

    function MetaType($t, $len = -1, $fieldobj = false) {
        if (is_object($t)) {
            $fieldobj = $t;
            $t = $fieldobj->type;
            $len = $fieldobj->max_length ?? -1;
        }
        return \GrugletDB\Adodb\TypeMap::meta((string) $t, (int) $len);
    }

    function ActualType($meta) {
        $meta = strtoupper((string) $meta);
        if (isset($this->connection->customMetaTypes[$meta]['actual'])) return $this->connection->customMetaTypes[$meta]['actual'];
        return \GrugletDB\Adodb\TypeMap::actual($meta);
    }

    // A database is a directory of objects: there is nothing to create with SQL.
    function CreateDatabase($dbname, $options = false) {
        return [];
    }

    public $blobAllowsDefaultValue = true;
    public $blobAllowsNotNull = true;

    // The returned string must begin with a space.
    function _createSuffix($fname, &$ftype, $fnotnull, $fdefault, $fautoinc, $fconstraint, $funsigned, $fprimary, &$pkey) {
        $suffix = '';
        if ($funsigned && !($fprimary && $fautoinc)) $suffix .= ' UNSIGNED';
        if ($fnotnull) $suffix .= ' NOT NULL';
        if (strlen((string) $fdefault)) $suffix .= " DEFAULT $fdefault";
        if ($fprimary && $fautoinc) {
            $suffix .= ' PRIMARY KEY AUTOINCREMENT';
            array_pop($pkey);
        }
        if ($fconstraint) $suffix .= ' ' . $fconstraint;
        return $suffix;
    }

    function AlterColumnSQL($tabname, $flds, $tableflds = '', $tableoptions = '') {
        if ($this->debug) ADOConnection::outp('AlterColumnSQL not supported: SQLite semantics cannot change a column type');
        return [];
    }

    function DropColumnSQL($tabname, $flds, $tableflds = '', $tableoptions = '') {
        $names = is_array($flds) ? $flds : explode(',', (string) $flds);
        $sql = [];
        foreach ($names as $name) {
            $name = trim((string) $name);
            if ($name === '') continue;
            $sql[] = sprintf($this->dropCol, $this->TableName($tabname), $this->NameQuote($name));
        }
        return $sql;
    }

    function RenameColumnSQL($tabname, $oldcolumn, $newcolumn, $flds = '') {
        return [sprintf(
            $this->renameColumn,
            $this->TableName($tabname),
            $this->NameQuote($oldcolumn),
            $this->NameQuote($newcolumn)
        )];
    }
}
