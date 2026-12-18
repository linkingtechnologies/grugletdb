<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Original GrugletDB implementation. SQLite pragma.c integrity_check/quick_check
// provides the distinction between physical checks and table/index cross-checks.
require_once __DIR__ . '/Sql.php';
require_once __DIR__ . '/Bytes.php';

use GrugletDB\Sql\Values;

final class Integrity {
    private static function requireTrue(bool $ok, string $why): void {
        if (!$ok) throw new StorageError($why);
    }

    private static function id(mixed $v): bool {
        return is_string($v) && preg_match('/\A[0-9a-f]{32}\z/D', $v) === 1;
    }

    private static function suffix(mixed $v): bool {
        return is_string($v) && preg_match('/\A[0-9a-f]{16}\z/D', $v) === 1;
    }

    private static function tuple(array $index, array $row): array {
        $key = '';
        $null = false;
        foreach ($index['cols'] as $i => $c) {
            $v = Values::fold($row[$c], $index['coll'][$i] ?? null);
            $null = $null || $v === null;
            $key .= bin2hex(Sql\OrderedKey::value($v)) . ':';
        }
        return [$key, $null];
    }

    private static function row(array $schema, string $suffix, string $raw): array {
        $values = Values::decodeRow($raw);
        self::requireTrue(count($values) === count($schema['cols']), 'Row arity mismatch');
        $row = array_combine(array_column($schema['cols'], 'name'), $values);
        foreach ($schema['cols'] as $c) {
            $v = $row[$c['name']];
            self::requireTrue(!($c['notnull'] && $v === null), 'NOT NULL violated');
        }
        if ($schema['pk'] !== null)
            self::requireTrue(
                $row[$schema['pk']] === (Bytes::i64(hex2bin($suffix), 0) ^ PHP_INT_MIN),
                'Primary key/ROWID mismatch'
            );
        return $row;
    }

    public static function check(Database $db, bool $sql = true, ?string $snapshot = null): array {
        return $db->objects instanceof FreshReadStore
            ? $db->objects->withFreshReads(fn () => self::checkFresh($db, $sql, $snapshot))
            : self::checkFresh($db, $sql, $snapshot);
    }

    private static function checkFresh(Database $db, bool $sql, ?string $snapshot): array {
        $lease = $db->protect();
        $start = hrtime(true);
        try {
            $head = $snapshot ?? $db->commits->head();
            $state = $db->state($head, true);
            self::requireTrue($db->engine instanceof BinaryLsm, 'Integrity check supports binary engines only');
            if ($head !== null) {
                $m = Codec::decode($db->objects->get($head));
                self::requireTrue(
                    ($m['format'] ?? null) === ManifestMetadata::FORMAT && array_key_exists('parent', $m),
                    'Manifest format'
                );
                if ($m['parent'] !== null) Codec::checkId($m['parent']);
            }
            $physical = $db->engine->verifyState($state);
            // Use a fresh cache for the independent logical verification, never a
            // possibly stale application cache from before an on-disk corruption.
            $engine = new BinaryLsm($db->objects);
            $tables = [];
            $indexes = [];
            $names = [];
            $expected = [];
            $actual = [];
            $guards = [];
            $rowCount = 0;
            $visible = 0;
            $tableNames = [];
            $sequenceChecked = [];
            if ($sql) {
                foreach ($engine->range($state, 'sql:s:', 'sql:s;') as $key => $raw) {
                    $s = Codec::decode($raw);
                    $id = $s['id'] ?? null;
                    $name = $s['table'] ?? null;
                    self::requireTrue(
                        self::id($id) && is_string($name) && $key === 'sql:s:' . bin2hex($name) && !isset($tables[$id]),
                        'Invalid or duplicate table catalog'
                    );
                    self::requireTrue(
                        is_array($s['cols'] ?? null)
                            && array_is_list($s['cols'])
                            && count($s['cols']) > 0
                            && array_key_exists('pk', $s),
                        'Invalid columns'
                    );
                    $cols = [];
                    $pk = null;
                    foreach ($s['cols'] as $c) {
                        $n = $c['name'] ?? null;
                        self::requireTrue(
                            is_string($n)
                                && !isset($cols[$n])
                                && is_string($c['type'] ?? null)
                                && ($c['aff'] ?? null) === Values::affinity($c['type'])
                                && is_bool($c['pk'] ?? null)
                                && is_bool($c['notnull'] ?? null),
                            'Invalid column catalog'
                        );
                        $cols[$n] = true;
                        if ($c['pk']) {
                            self::requireTrue($pk === null, 'Multiple primary keys');
                            $pk = $n;
                        }
                    }
                    self::requireTrue($pk === $s['pk'], 'Primary key catalog mismatch');
                    $tables[$id] = $s;
                    $tableNames[$name] = $id;
                    foreach ($s['indexes'] ?? [] as $idx) {
                        $iid = $idx['id'] ?? null;
                        $in = $idx['name'] ?? null;
                        self::requireTrue(
                            self::id($iid)
                                && !isset($indexes[$iid])
                                && is_string($in)
                                && !isset($names[$in])
                                && is_array($idx['cols'] ?? null)
                                && array_is_list($idx['cols'])
                                && count($idx['cols']) > 0
                                && is_bool($idx['unique'] ?? null)
                                && is_bool($idx['auto'] ?? null),
                            'Invalid index catalog'
                        );
                        foreach ($idx['cols'] as $c) self::requireTrue(isset($cols[$c]), 'Unknown indexed column');
                        $indexes[$iid] = [$id, $idx];
                        $names[$in] = [$name, $idx['auto']];
                        $expected[$iid] = [0, 0];
                        $actual[$iid] = 0;
                        $guards[$iid] = 0;
                    }
                }
            }
            foreach ($tables as $s) {
                foreach ($s['foreign'] ?? [] as $fk) {
                    self::requireTrue(
                        isset($tableNames[$fk['table']])
                            && in_array($fk['column'], array_column($s['cols'], 'name'), true),
                        'Invalid foreign key catalog'
                    );
                    self::requireTrue(
                        $tables[$tableNames[$fk['table']]]['pk'] !== null
                            && $tables[$tableNames[$fk['table']]]['pk'] === $fk['parent'],
                        'Foreign key parent mismatch'
                    );
                }
            }
            foreach ($engine->rows($state) as $key => $raw) {
                $key = (string) $key;
                $visible++;
                if (!$sql) continue;
                if (str_starts_with($key, 'sql:s:')) continue;
                if (str_starts_with($key, 'sql:i:')) {
                    $hex = substr($key, 6);
                    self::requireTrue(ctype_xdigit_compat($hex), 'Invalid index name key');
                    $n = hex2bin($hex);
                    self::requireTrue(
                        isset($names[$n]) && $names[$n] === [$raw, false],
                        'Orphan or invalid index name mapping'
                    );
                    continue;
                }
                if (!str_starts_with($key, 'sql:')) continue; // mixed KV/SQL stores allowed
                $parts = explode(':', $key, 4);
                $kind = $parts[1] ?? '';
                $id = $parts[2] ?? '';
                $tail = $parts[3] ?? '';
                // Catalog counters: creation order of tables and indexes, and PRAGMA user_version.
                if ($kind === 'q' || $kind === 'v' || $kind === 'g') {
                    self::requireTrue(
                        preg_match('/\A-?[0-9]+\z/D', $raw) === 1
                            && ($kind === 'v' ? in_array($id, ['user_version', 'schema_version'], true) : $id === ''),
                        'Invalid catalog counter'
                    );
                    continue;
                }
                if ($kind === 'w') {
                    $v = json_decode($raw, true, 8);
                    self::requireTrue(
                        is_array($v) && is_string($v['name'] ?? null) && $key === 'sql:w:' . bin2hex($v['name'])
                            && is_string($v['body'] ?? null) && is_string($v['sql'] ?? null)
                            && !isset($tableNames[$v['name']]) && (($v['cols'] ?? null) === null || is_array($v['cols'])),
                        'Invalid view catalog'
                    );
                    continue;
                }
                if ($kind === 'a') {
                    self::requireTrue(
                        isset($tables[$id])
                            && ($tables[$id]['autoincrement'] ?? false) === true
                            && $tables[$id]['pk'] !== null
                            && $tail === ''
                            && preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $raw) === 1
                            && (string) (int) $raw === $raw,
                        'Invalid AUTOINCREMENT sequence'
                    );
                    continue;
                }
                if ($kind === 'r') {
                    self::requireTrue(isset($tables[$id]) && self::suffix($tail), 'Orphan row or invalid row key');
                    $schema = $tables[$id];
                    $row = self::row($schema, $tail, $raw);
                    $rowCount++;
                    if (($schema['autoincrement'] ?? false) && !isset($sequenceChecked[$id])) {
                        self::requireTrue(
                            $engine->get($state, 'sql:a:' . $id) !== null,
                            'Missing AUTOINCREMENT sequence'
                        );
                        $sequenceChecked[$id] = true;
                    }
                    $rid = Bytes::i64(hex2bin($tail), 0) ^ PHP_INT_MIN;
                    foreach (['rowid', '_rowid_', 'oid'] as $alias) $row[$alias] = $rid;
                    try {
                        Sql\Connection::checkConstraints($schema, $row);
                        foreach ($schema['foreign'] ?? [] as $fk) {
                            $pid = Sql\Connection::foreignParentId($row[$fk['column']]);
                            if ($pid !== null)
                                self::requireTrue(
                                    $engine->get(
                                        $state,
                                        'sql:r:' . $tableNames[$fk['table']] . ':'
                                            . sprintf('%016x', $pid ^ PHP_INT_MIN)
                                    ) !== null,
                                    'FOREIGN KEY violated'
                                );
                        }
                    } catch (Sql\SqlError $e) {
                        throw new StorageError($e->getMessage(), 0, $e);
                    }
                    foreach ($schema['indexes'] ?? [] as $idx) {
                        $iid = $idx['id'];
                        [, $null] = self::tuple($idx, $row);
                        $expected[$iid][0]++;
                        if ($idx['unique'] && !$null) $expected[$iid][1]++;
                    }
                    continue;
                }
                self::requireTrue(
                    in_array($kind, ['o1', 'u'], true) && isset($indexes[$id]),
                    'Orphan or unknown SQL key'
                );
                [$tid, $idx] = $indexes[$id];
                $suffix = $kind !== 'u' ? substr($tail, -16) : $raw;
                self::requireTrue(self::suffix($suffix), 'Invalid index ROWID');
                $r = $engine->get($state, 'sql:r:' . $tid . ':' . $suffix);
                self::requireTrue($r !== null, 'Dangling index entry');
                $indexedRow = self::row($tables[$tid], $suffix, $r);
                [$tuple, $null] = self::tuple($idx, $indexedRow);
                if ($kind !== 'u') {
                    self::requireTrue($tail === $tuple . $suffix, 'Index tuple mismatch');
                    if ($raw !== '') {
                        $expectedPayload = Values::encodeRow(array_map(fn ($c) => $indexedRow[$c], $idx['cols']));
                        self::requireTrue($raw === $expectedPayload, 'Covering payload mismatch');
                    }
                    $actual[$id]++;
                } else {
                    self::requireTrue($idx['unique'] && !$null && $tail === $tuple, 'Unique guard mismatch');
                    $guards[$id]++;
                }
            }
            foreach ($indexes as $id => [$tid, $idx]) {
                self::requireTrue(
                    $expected[$id] === [$actual[$id], $guards[$id]],
                    'Missing index entry or unique guard'
                );
                if (!$idx['auto'])
                    self::requireTrue(
                        $engine->get($state, 'sql:i:' . bin2hex($idx['name'])) === $tables[$tid]['table'],
                        'Missing index name mapping'
                    );
            }
            return [
                'ok' => true,
                'snapshot' => $head,
                'physical' => $physical,
                'visible_keys' => $visible,
                'sql_checked' => $sql,
                'tables' => count($tables),
                'rows' => $rowCount,
                'indexes' => count($indexes),
                'index_entries' => array_sum($actual),
                'unique_guards' => array_sum($guards),
                'seconds' => (hrtime(true) - $start) / 1e9
            ];
        } finally {
            $lease?->release();
        }
    }
}

// ctype is an optional PHP extension; keep the no-extension core contract.
function ctype_xdigit_compat(string $s): bool {
    return $s !== '' && strlen($s) % 2 === 0 && preg_match('/\A[0-9a-f]+\z/D', $s) === 1;
}

// Legacy PHP type names; native declarations above are authoritative.
