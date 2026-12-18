<?php

declare(strict_types=1);

namespace GrugletDB\Sql;

use GrugletDB\Codec;
use GrugletDB\Transaction;

// Original GrugletDB sqlite_sequence: the table of the highest rowid ever given to each AUTOINCREMENT table.
// It is not stored as a table: the rows are read from the sequence of every AUTOINCREMENT table, and INSERT,
// UPDATE and DELETE on it set those sequences, which is what a SQLite dump does to restore them.
trait SequenceTable {
    private static function isSequenceTable(?string $name): bool {
        return $name !== null && strtolower($name) === 'sqlite_sequence';
    }

    // The AUTOINCREMENT tables in creation order: [seq-of-creation, schema].
    private function autoincrementTables(Transaction $t): array {
        $list = [];
        foreach ($t->range('sql:s:', 'sql:s;') as $raw) {
            $schema = Codec::decode($raw);
            if ($schema['autoincrement'] ?? false) $list[] = [(float) ($schema['seq'] ?? 0), $schema];
        }
        usort($list, fn ($a, $b) => $a[0] <=> $b[0]);
        return $list;
    }

    private function sequenceResult(Transaction $t): Result {
        $rows = [];
        foreach ($this->autoincrementTables($t) as [, $schema]) {
            $v = $t->get(self::sequenceKey($schema));
            if ($v !== null) $rows[] = [self::shown($schema, 'table'), (int) $v];
        }
        return new Result(['name', 'seq'], $rows, declaredTypes: ['', '']);
    }

    private function sequenceWrite(Transaction $t, array $s, array $p): Result {
        $byName = [];
        foreach ($this->autoincrementTables($t) as [, $schema]) $byName[strtolower($schema['table'])] = $schema;
        $const = new Evaluator($p);
        $count = 0;
        $store = function (mixed $name, mixed $seq) use ($t, $byName): void {
            $schema = $byName[strtolower((string) $name)] ?? null;
            // A row for a table that has no AUTOINCREMENT has no effect.
            if ($schema === null) return;
            $n = Values::integerKey($seq);
            if ($n === null) throw new SqlError('datatype mismatch');
            $t->put(self::sequenceKey($schema), (string) max(0, $n));
        };
        if ($s['op'] === 'insert') {
            if ($s['query'] !== null) throw new SqlError('INSERT ... SELECT into sqlite_sequence is unsupported');
            $cols = $s['cols'] === null ? ['name', 'seq'] : array_map('strtolower', $s['cols']);
            foreach ($cols as $c) if (!in_array($c, ['name', 'seq'], true)) throw new SqlError('table sqlite_sequence has no column named ' . $c);
            foreach ($s['rows'] as $row) {
                if (count($row) !== count($cols)) throw new SqlError('Column count does not match');
                $given = ['name' => null, 'seq' => null];
                foreach ($cols as $i => $c) $given[$c] = $const->value($row[$i]);
                $store($given['name'], $given['seq']);
                $count++;
            }
            return new Result(affected: $count);
        }
        $e = new Evaluator($p, ['name' => 'BLOB', 'seq' => 'BLOB'], 'sqlite_sequence');
        $where = $s['where'] ?? null;
        if ($where !== null) $e->validate($where);
        foreach ($this->sequenceResult($t)->rows as [$name, $seq]) {
            if ($where !== null && Values::truth($e->value($where, ['name' => $name, 'seq' => $seq])) !== 1) continue;
            $schema = $byName[strtolower($name)];
            if ($s['op'] === 'delete') {
                $t->delete(self::sequenceKey($schema));
            } else {
                $given = ['name' => $name, 'seq' => $seq];
                foreach ($s['sets'] as [$n, $expr]) {
                    $n = strtolower($n);
                    if (!isset($given[$n])) throw new SqlError('no such column: ' . $n);
                    $e->validate($expr);
                    $given[$n] = $e->value($expr, ['name' => $name, 'seq' => $seq]);
                }
                if (strtolower((string) $given['name']) !== strtolower($name)) $t->delete(self::sequenceKey($schema));
                $store($given['name'], $given['seq']);
            }
            $count++;
        }
        return new Result(affected: $count);
    }
}
