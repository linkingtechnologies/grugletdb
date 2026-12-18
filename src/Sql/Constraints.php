<?php

declare(strict_types=1);

namespace GrugletDB\Sql;

use GrugletDB\{Transaction, Codec};

// Original GrugletDB execution logic; parser translations are in Parser.php.
trait Constraints {
    private static function sequenceKey(array $schema): string {
        return 'sql:a:' . $schema['id'];
    }

    private function sequence(Transaction $t, array $schema): int {
        $raw = $t->get(self::sequenceKey($schema));
        if ($raw === null) return 0;
        if (!preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $raw) || (string) (int) $raw !== $raw)
            throw new SqlError('Invalid AUTOINCREMENT sequence');
        return (int) $raw;
    }

    private function advanceSequence(Transaction $t, array $schema, int $id): void {
        $seq = $this->sequence($t, $schema);
        if ($id > $seq || $t->get(self::sequenceKey($schema)) === null)
            $t->put(self::sequenceKey($schema), (string) max($id, $seq));
    }

    private function addConstraints(Transaction $t, array $schema, array $s): array {
        $checks = $s['checks'] ?? [];
        $checkText = $s['checkText'] ?? [];
        $foreign = $s['foreign'] ?? [];
        foreach ($schema['cols'] as $c) {
            array_push($checks, ...($c['checks'] ?? []));
            array_push($checkText, ...($c['checkText'] ?? []));
            array_push($foreign, ...($c['foreign'] ?? []));
        }
        if ($checks && $s['slots'] !== 0) throw new SqlError('Parameters prohibited in CHECK');
        $e = new Evaluator([], $this->affinities($schema), $schema['table']);
        foreach ($checks as $check) $e->validate($check);
        foreach ($foreign as &$fk) {
            if (!in_array($fk['column'], array_column($schema['cols'], 'name'), true))
                throw new SqlError('Unknown foreign key column');
            $fk['explicit'] = $fk['parent'] !== null;
            $parent = $fk['table'] === $schema['table'] ? $schema : $this->schema($t, $fk['table']);
            if ($parent['pk'] === null || ($fk['parent'] !== null && $fk['parent'] !== $parent['pk']))
                throw new SqlError('Foreign key requires INTEGER PRIMARY KEY parent');
            $fk['parent'] = $parent['pk'];
        }
        unset($fk);
        $schema['checks'] = $checks;
        $schema['checkText'] = $checkText;
        $schema['foreign'] = $foreign;
        return $schema;
    }

    public static function checkConstraints(array $schema, array $row): void {
        if (empty($schema['checks'])) return;
        $aff = [];
        foreach ($schema['cols'] as $c) $aff[$c['name']] = $c['aff'];
        foreach (['rowid', '_rowid_', 'oid'] as $n) $aff[$n] = 'INTEGER';
        $e = new Evaluator([], $aff, $schema['table']);
        foreach ($schema['checks'] as $i => $check) {
            $e->validate($check);
            if (Values::truth($e->value($check, $row)) === 0)
                // Catalogs written before the texts were kept report the table.
                throw new SqlError('CHECK constraint failed: ' . ($schema['checkText'][$i] ?? $schema['table']));
        }
    }

    public static function foreignParentId(mixed $v): ?int {
        if ($v === null) return null;
        try {
            return Values::integerKey($v);
        } catch (SqlError $e) {
            throw new SqlError('FOREIGN KEY constraint failed', 0, $e);
        }
    }

    private function foreignSchemas(Transaction $t): iterable {
        foreach ($t->range('sql:s:', 'sql:s;') as $raw) {
            $s = Codec::decode($raw);
            if (!empty($s['foreign'])) yield $s;
        }
    }

    // Per-statement state only. The underlying atomicStatement owns all rollback.
    private array $fkTouched = [], $fkRemoved = [];
    private ?array $fkCatalog = null;
    private int $fkDepth = 0, $fkActions = 0;

    private function resetForeign(): void {
        $this->fkTouched = [];
        $this->fkRemoved = [];
        $this->fkCatalog = null;
        $this->fkDepth = 0;
        $this->fkActions = 0;
    }

    private function touchForeign(array $schema, int $id): void {
        if (!empty($schema['foreign'])) $this->fkTouched[$schema['table']][$id] = true;
    }

    private function referencing(Transaction $t, array $parent): iterable {
        // Range read of catalog protects against a concurrently added FK table.
        $this->fkCatalog ??= iterator_to_array($this->foreignSchemas($t), false);
        foreach ($this->fkCatalog as $child)
            foreach ($child['foreign'] as $fk) if ($fk['table'] === $parent['table']) yield [$child, $fk];
    }

    private function referenceRows(Transaction $t, array $child, array $fk, int $id): iterable {
        $col = $fk['column'];
        $aff = $this->affinities($child)[$col];
        if ($col === $child['pk']) {
            $raw = $t->get(self::rowKey($child, $id));
            if ($raw !== null) yield $id => $this->row($child, $id, $raw);
            return;
        }
        // Only numeric-affinity child columns safely use a typed equality index.
        // TEXT/BLOB can store '01' and 1 as distinct keys with the same parent ID.
        if (in_array($aff, ['INTEGER', 'NUMERIC', 'REAL'], true))
            foreach ($child['indexes'] ?? [] as $idx) {
                if ($idx['cols'][0] !== $col) continue;
                $prefix = $this->indexPrefix($idx) . $this->valueKey($id);
                foreach ($t->range($prefix, self::prefixEnd($prefix)) as $key => $unused) {
                    $rid = self::rowId($key);
                    $raw = $t->get(self::rowKey($child, $rid));
                    if ($raw === null) throw new SqlError('Dangling foreign key index');
                    $row = $this->row($child, $rid, $raw);
                    if (self::foreignParentId($row[$col]) === $id) yield $rid => $row;
                }
                return;
            }
        foreach ($this->rawRows($t, $child) as $rid => $raw) {
            $row = $this->row($child, $rid, $raw);
            if (self::foreignParentId($row[$col]) === $id) yield $rid => $row;
        }
    }

    private function parentChanged(Transaction $t, array $schema, int $old, ?int $new): void {
        if ($schema['pk'] === null || $old === $new) return;
        $this->fkRemoved[$schema['table']][$old] = true;
        if (++$this->fkDepth > 64) throw new SqlError('Foreign key cascade depth limit');
        try {
            foreach ($this->referencing($t, $schema) as [$child, $fk]) {
                $action = $fk['actions'][$new === null ? 'DELETE' : 'UPDATE'] ?? 'NO ACTION';
                if ($action === 'NO ACTION') continue;
                foreach ($this->referenceRows($t, $child, $fk, $old) as $rid => $unused) {
                    // Recursive cascades may have already changed this candidate.
                    $raw = $t->get(self::rowKey($child, $rid));
                    if ($raw === null) continue;
                    $row = $this->row($child, $rid, $raw);
                    if (self::foreignParentId($row[$fk['column']]) !== $old) continue;
                    if (++$this->fkActions > 100000) throw new SqlError('Foreign key cascade work limit');
                    if ($action === 'CASCADE' && $new === null) $this->deleteRow($t, $child, $rid, $row);
                    else {
                        $given = $row;
                        $given[$fk['column']] = $action === 'SET NULL' ? null : $new;
                        $this->replaceRow($t, $child, $rid, $row, $given);
                    }
                }
            }
        } finally {
            $this->fkDepth--;
        }
    }

    private function deleteRow(Transaction $t, array $schema, int $id, array $row): void {
        $this->indexRow($t, $schema, $row, $id, false);
        $t->delete(self::rowKey($schema, $id));
        $this->parentChanged($t, $schema, $id, null);
    }

    private function verifyAffectedForeign(Transaction $t, array $schema, bool $incoming): void {
        // Verify final statement state, including all cascaded writes. Outgoing
        // checks are point reads; incoming checks register an index interval or
        // a full child range, preventing phantoms under OCC/group commit.
        foreach ($this->fkTouched as $name => $ids) {
            $child = $this->schema($t, $name);
            foreach ($ids as $rid => $unused) {
                $raw = $t->get(self::rowKey($child, $rid));
                if ($raw === null) continue;
                $row = $this->row($child, $rid, $raw);
                foreach ($child['foreign'] as $fk) {
                    $parent = $this->schema($t, $fk['table']);
                    if ($parent['pk'] !== $fk['parent']) throw new SqlError('Foreign key mismatch');
                    $pid = self::foreignParentId($row[$fk['column']]);
                    if ($pid !== null && $t->get(self::rowKey($parent, $pid)) === null)
                        throw new SqlError('FOREIGN KEY constraint failed');
                }
            }
        }
        foreach ($this->fkRemoved as $name => $ids) {
            $parent = $this->schema($t, $name);
            foreach ($ids as $id => $unused) {
                if ($t->get(self::rowKey($parent, $id)) !== null) continue;
                foreach ($this->referencing($t, $parent) as [$child, $fk])
                    foreach ($this->referenceRows($t, $child, $fk, $id) as $row)
                        throw new SqlError('FOREIGN KEY constraint failed');
            }
        }
    }

    private function protectForeignDrop(Transaction $t, array $schema): void {
        foreach ($this->foreignSchemas($t) as $child) {
            if ($child['table'] === $schema['table']) continue;
            foreach ($child['foreign'] as $fk)
                if ($fk['table'] === $schema['table']) throw new SqlError('Cannot drop referenced table');
        }
    }

    private function upsertTarget(array $schema, ?array $target): ?array {
        if ($target === null) return null;
        if (
            count($target) === 1
                && ($target[0] === $schema['pk'] || in_array($target[0], ['rowid', '_rowid_', 'oid'], true))
        )
            return ['pk'];
        $cols = $target;
        sort($cols);
        foreach ($schema['indexes'] ?? [] as $idx) {
            $c = $idx['cols'];
            sort($c);
            if ($idx['unique'] && $cols === $c) return ['index', $idx['id']];
        }
        throw new SqlError('ON CONFLICT clause does not match PRIMARY KEY or UNIQUE constraint');
    }

    // ROWIDs of the stored rows that $row would collide with, as array keys.
    private function conflictingRows(Transaction $t, array $schema, array $row, int $id, ?array $target): array {
        $hits = [];
        if (($target === null || $target[0] === 'pk') && $t->get(self::rowKey($schema, $id)) !== null)
            $hits[$id] = true;
        foreach ($schema['indexes'] ?? [] as $idx) {
            if (!$idx['unique'] || ($target !== null && $target !== ['index', $idx['id']])) continue;
            [$tuple, $null] = $this->tuple($idx, $row);
            if ($null) continue;
            $suffix = $t->get('sql:u:' . $idx['id'] . ':' . $tuple);
            if ($suffix !== null) $hits[self::rowId($suffix)] = true;
        }
        return $hits;
    }

    private function upsertConflict(
        Transaction $t,
        array $schema,
        array $row,
        int $id,
        ?array $target,
        bool $ignore = false
    ): ?int {
        $hits = $this->conflictingRows($t, $schema, $row, $id, $target);
        if (!$hits) return null;
        if (count($hits) > 1 && !$ignore) throw new SqlError('Ambiguous UPSERT conflict; specify a target');
        return array_key_first($hits);
    }

    // INSERT OR REPLACE: delete every colliding row, foreign key actions included.
    private function removeConflicting(Transaction $t, array $schema, array $row, int $id): void {
        foreach (array_keys($this->conflictingRows($t, $schema, $row, $id, null)) as $hit) {
            $raw = $t->get(self::rowKey($schema, $hit));
            if ($raw !== null) $this->deleteRow($t, $schema, $hit, $this->row($schema, $hit, $raw));
        }
    }

    // OR REPLACE: a NOT NULL column that would get NULL takes its default instead (it still fails without one).
    private function replaceDefaults(array $schema, array $given): array {
        foreach ($schema['cols'] as $c) {
            $n = $c['name'];
            if ($c['notnull'] && !$c['pk'] && (!array_key_exists($n, $given) || $given[$n] === null)) {
                $d = $this->defaultOf($c);
                if ($d !== null) $given[$n] = $d;
            }
        }
        return $given;
    }

    // UPDATE OR IGNORE / OR REPLACE. False when the row is to be left as it was. With REPLACE the rows that
    // the new values collide with are deleted first, like INSERT OR REPLACE.
    private function resolveUpdateConflict(Transaction $t, array $schema, int $id, array $given, string $mode): bool {
        try {
            $new = Values::integerKey($given[$schema['pk'] ?? 'rowid']);
            $row = $this->row($schema, $new, Values::encodeRow($this->makeRow($schema, $given, $new)));
            self::checkConstraints($schema, $row);
        } catch (SqlError $x) {
            if ($mode === 'ignore' && preg_match('/^(NOT NULL|CHECK|UNIQUE) constraint failed/', $x->getMessage())) return false;
            throw $x;
        }
        $hits = $this->conflictingRows($t, $schema, $row, $new, null);
        unset($hits[$id]);
        if (!$hits) return true;
        if ($mode === 'ignore') return false;
        foreach (array_keys($hits) as $hit) {
            $raw = $t->get(self::rowKey($schema, $hit));
            if ($raw !== null) $this->deleteRow($t, $schema, $hit, $this->row($schema, $hit, $raw));
        }
        return true;
    }

    private function replaceRow(Transaction $t, array $schema, int $id, array $old, array $given): void {
        $new = Values::integerKey($given[$schema['pk'] ?? 'rowid']);
        $newKey = self::rowKey($schema, $new);
        if ($new !== $id && $t->get($newKey) !== null)
            throw new SqlError('UNIQUE constraint failed: ' . self::qualified($schema, $schema['pk'] ?? 'rowid'));
        $raw = Values::encodeRow($this->makeRow($schema, $given, $new));
        $row = $this->row($schema, $new, $raw);
        self::checkConstraints($schema, $row);
        if ($new !== $id) $t->delete(self::rowKey($schema, $id));
        $this->indexRow($t, $schema, $old, $id, false);
        $this->indexRow($t, $schema, $row, $new, true);
        $t->put($newKey, $raw);
        $this->touchForeign($schema, $new);
        $this->parentChanged($t, $schema, $id, $new);
    }
}

// Legacy PHP type names; native declarations above are authoritative.
