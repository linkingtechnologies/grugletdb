<?php

declare(strict_types=1);

namespace GrugletDB\Adodb;

// SPDX-License-Identifier: LGPL-3.0-only
// Original GrugletDB code. Writes and reads the documented ADOdb "xmlschema" 0.3 layout
// (<schema version="0.3"><table><field type size><KEY/><NOTNULL/><AUTOINCREMENT/><DEFAULT value/></field>
// <index><col/><UNIQUE/></index></table></schema>) straight from a GrugletDB connection, without the
// ADOdb library.

require_once __DIR__ . '/TypeMap.php';

final class SchemaXml {
    private static function esc(string $s): string {
        return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /** XML for every table of the database (or those starting with $prefix). */
    public static function extract(\GrugletDB\Sql\Connection $c, string $indent = '  ', string $prefix = ''): string {
        $xml = '<?xml version="1.0"?>' . "\n" . '<schema version="0.3">' . "\n";
        $names = $c->tableNames();
        sort($names, SORT_STRING);
        foreach ($names as $table) {
            if ($prefix !== '' && stripos($table, $prefix) !== 0) continue;
            $m = $c->tableMetadata($table);
            $labels = [];
            foreach ($m['columns'] as $col) $labels[$col['name']] = (string) ($col['label'] ?? $col['name']);
            $xml .= $indent . '<table name="' . self::esc($m['name']) . '">' . "\n";
            foreach ($m['columns'] as $col) {
                $declared = (string) ($col['typeText'] ?? $col['type']);
                [, $len] = TypeMap::parse($declared);
                $inKey = in_array($col['name'], $m['primaryKeyColumns'], true);
                $content = [];
                if ($inKey) $content[] = '<KEY/>';
                elseif ($col['notnull']) $content[] = '<NOTNULL/>';
                if ($col['pk'] && ($m['autoincrement'] || $col['autoincrement'] ?? false)) $content[] = '<AUTOINCREMENT/>';
                $default = $col['default'];
                if ($default instanceof \GrugletDB\Sql\Blob) $default = $default->bytes;
                $expr = strtoupper(trim((string) ($col['defaultText'] ?? '')));
                if (isset($col['defaultExpr']) && $expr === 'CURRENT_TIMESTAMP') $content[] = '<DEFTIMESTAMP/>';
                elseif (isset($col['defaultExpr']) && $expr === 'CURRENT_DATE') $content[] = '<DEFDATE/>';
                elseif (($col['defaultText'] ?? null) !== null || $default !== null) {
                    $text = $default !== null ? (string) $default : trim((string) $col['defaultText'], "'");
                    $content[] = '<DEFAULT value="' . self::esc($text) . '"/>';
                }
                $meta = TypeMap::meta($declared);
                $size = $len > 0 && in_array($meta, ['C', 'N'], true) ? ' size="' . $len . '"' : '';
                $head = $indent . $indent . '<field name="' . self::esc((string) ($col['label'] ?? $col['name']))
                    . '" type="' . $meta . '"' . $size;
                $xml .= $content === []
                    ? $head . '/>' . "\n"
                    : $head . '>' . "\n" . implode('', array_map(fn ($x) => $indent . $indent . $indent . $x . "\n", $content))
                        . $indent . $indent . '</field>' . "\n";
            }
            foreach ($m['indexes'] as $idx) {
                if (str_starts_with($idx['name'], 'sqlite_autoindex_')) continue;
                $xml .= $indent . $indent . '<index name="' . self::esc($idx['name']) . '">' . "\n";
                if ($idx['unique']) $xml .= $indent . $indent . $indent . '<UNIQUE/>' . "\n";
                foreach ($idx['columns'] as $col)
                    $xml .= $indent . $indent . $indent . '<col>' . self::esc($labels[$col] ?? (string) $col) . '</col>' . "\n";
                $xml .= $indent . $indent . '</index>' . "\n";
            }
            $xml .= $indent . '</table>' . "\n";
        }
        return $xml . '</schema>' . "\n";
    }

    private static function quote(string $name): string {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    /** CREATE TABLE / CREATE INDEX statements for an xmlschema document. */
    public static function createSql(string $xml): array {
        if (!function_exists('simplexml_load_string')) throw new \GrugletDB\Sql\SqlError('SimpleXML is required to read a schema');
        $previous = libxml_use_internal_errors(true);
        try {
            // No entity loading and no network: the schema is data.
            $doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET);
            if ($doc === false || $doc->getName() !== 'schema') throw new \GrugletDB\Sql\SqlError('Invalid schema document');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $out = [];
        $indexes = [];
        foreach ($doc->table as $table) {
            $tname = (string) $table['name'];
            $cols = [];
            $keys = [];
            $fields = [];
            foreach ($table->field as $field) {
                $keyed = isset($field->KEY);
                if ($keyed) $keys[] = (string) $field['name'];
                $fields[] = $field;
            }
            foreach ($fields as $field) {
                $name = (string) $field['name'];
                $meta = strtoupper((string) $field['type']);
                $type = TypeMap::actual($meta);
                $size = (string) $field['size'];
                if ($size !== '' && in_array($meta, ['C', 'C2', 'N'], true) && preg_match('/\A[0-9]+\z/D', str_replace(',', '', $size)) === 1)
                    $type .= '(' . $size . ')';
                $auto = isset($field->AUTOINCREMENT);
                $sql = self::quote($name) . ' ' . $type;
                if ($auto && count($keys) === 1 && $keys[0] === $name && $meta !== 'C') {
                    $sql = self::quote($name) . ' INTEGER PRIMARY KEY AUTOINCREMENT';
                } else {
                    if (isset($field->KEY) || isset($field->NOTNULL)) $sql .= ' NOT NULL';
                    if (isset($field->DEFTIMESTAMP)) $sql .= ' DEFAULT CURRENT_TIMESTAMP';
                    elseif (isset($field->DEFDATE)) $sql .= ' DEFAULT CURRENT_DATE';
                    elseif (isset($field->DEFAULT)) {
                        $v = (string) $field->DEFAULT['value'];
                        $numeric = in_array($meta, ['I', 'I1', 'I2', 'I4', 'I8', 'N', 'F', 'L', 'R'], true) && is_numeric($v);
                        $sql .= ' DEFAULT ' . ($numeric ? $v : "'" . str_replace("'", "''", $v) . "'");
                    }
                }
                $cols[] = $sql;
            }
            $inline = false;
            foreach ($cols as $c) $inline = $inline || str_contains($c, 'PRIMARY KEY AUTOINCREMENT');
            if (!$inline && $keys) $cols[] = 'PRIMARY KEY (' . implode(', ', array_map([self::class, 'quote'], $keys)) . ')';
            $out[] = 'CREATE TABLE ' . self::quote($tname) . ' (' . implode(', ', $cols) . ')';
            foreach ($table->index as $index) {
                $icols = [];
                foreach ($index->col as $col) $icols[] = self::quote((string) $col);
                if (!$icols) continue;
                $indexes[] = 'CREATE ' . (isset($index->UNIQUE) ? 'UNIQUE ' : '') . 'INDEX ' . self::quote((string) $index['name'])
                    . ' ON ' . self::quote($tname) . ' (' . implode(', ', $icols) . ')';
            }
        }
        return array_merge($out, $indexes);
    }
}
