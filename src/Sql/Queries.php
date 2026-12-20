<?php

declare(strict_types=1);

namespace GrugletDB\Sql;

use GrugletDB\Transaction;

// Original GrugletDB query composition: derived tables, table-valued functions, common table
// expressions (also recursive ones), compound SELECTs and uncorrelated and correlated subqueries.
//
// Derived tables, CTEs and catalog tables are materialised as in-memory "virtual" tables for the
// duration of the statement. An uncorrelated subquery is evaluated once. A correlated one becomes a
// ['csub', kind, query, refs, left, negated, affinity, owner] node: its outer column references are
// replaced by ["\0outer", owner, n] placeholders, and Evaluator calls back into subqueryHook() once
// per distinct tuple of outer values.
trait Queries {
    private int $correlationSeq = 0;
    private array $subqueryCache = [];

    // $affinities and $collations are those of the output columns of the query: a column of a
    // derived table or CTE keeps the affinity and collating sequence of the expression behind it.
    private function registerVirtual(
        string $name,
        array $columns,
        array $rows,
        array $types,
        array &$bytes,
        array $affinities = [],
        array $collations = []
    ): void {
        $cols = [];
        foreach ($columns as $i => $column) {
            $type = $types[$i] ?? null;
            $cols[] = [
                'name' => strtolower($column),
                'label' => $column,
                'type' => $type ?? '',
                'aff' => $affinities[$i] ?? ($type === null ? null : Values::affinity($type)),
                'collate' => $collations[$i] ?? null
            ];
        }
        $encoded = [];
        foreach ($rows as $row) {
            $encoded[] = $raw = Values::encodeRow($row);
            $bytes[0] += strlen($raw) + 128;
            if ($bytes[0] > 33554432 || count($encoded) > 100000) throw new SqlError('Materialization limit');
        }
        $this->virtual[$name] = [
            'id' => '',
            'table' => $name,
            'pk' => null,
            'cols' => $cols,
            'indexes' => [],
            'virtual' => $encoded
        ];
    }

    private function registerResult(string $name, Result $r, ?array $columns = null): void {
        $columns ??= $r->columns;
        if (count($columns) !== count($r->columns)) throw new SqlError('Column list does not match the query: ' . $name);
        if (count(array_unique(array_map('strtolower', $columns))) !== count($columns))
            throw new SqlError('Duplicate column name in: ' . $name);
        $bytes = [0];
        $this->registerVirtual($name, $columns, $r->rows, $r->declaredTypes, $bytes, $r->affinities, $r->collations);
    }

    private function runSelect(Transaction $t, array $s, array $p, ?int $hint = null): Result {
        if ($s['with']) return $this->withSelect($t, $s, $p);
        $outer = $this->virtual;
        try {
            if ($s['compound']) return $this->compoundSelect($t, $s, $p);
            $s = $this->materializeSources($t, $s, $p);
            $s = $this->resolveSubqueries($t, $s, $p);
            if (
                $s['joins']
                    || $s['group']
                    || $s['having'] !== null
                    || ($s['source'] !== null && $s['source']['alias'] !== $s['table'])
                    || array_filter($s['cols'], fn ($c) => $c[0][0] === 'qstar')
                    || $this->mixedAggregate($s)
            )
                return $this->advancedSelect($t, $s, $p);
            $schema = $s['table'] === null ? null : $this->schema($t, $s['table']);
            $e = $this->evaluator($p, $schema, $s['table']);
            if ($s['where'] !== null) $e->validate($s['where']);
            return $this->select($t, $s, $p, $schema, $e);
        } finally {
            $this->virtual = $outer;
        }
    }

    // An aggregate query that also reads a bare column; the advanced executor gives it SQLite's meaning.
    private function mixedAggregate(array $s): bool {
        $aggregate = false;
        $bare = false;
        foreach ($s['cols'] as [$x]) {
            if ($x[0] === 'star') continue;
            $aggs = [];
            $y = $this->extractAggregates($x, $aggs);
            if ($aggs) {
                $aggregate = true;
                $bare = $bare || !$this->isConstant($this->fillAggregates($y, array_fill(0, count($aggs), null)));
            } else $bare = $bare || !$this->isConstant($x);
        }
        return $aggregate && $bare;
    }

    private function materializeSources(Transaction $t, array $s, array $p): array {
        $fix = function (array $src) use ($t, $p): array {
            if (isset($src['query'])) {
                $this->registerResult($src['table'], $this->runSelect($t, $src['query'], $p));
                unset($src['query']);
            } elseif (isset($src['call'])) {
                [$name, $args] = $src['call'];
                $this->registerResult($src['table'], $this->tableFunction($t, $name, $args, $p));
                unset($src['call']);
            } elseif (
                str_starts_with($src['table'], 'pragma_') && !isset($this->virtual[$src['table']])
                    && $t->get(self::schemaKey($src['table'])) === null
            ) {
                $this->registerResult($src['table'], $this->tableFunction($t, $src['table'], [], $p));
            } elseif (self::isSequenceTable($src['table']) && !isset($this->virtual[$src['table']])) {
                $this->registerResult($src['table'], $this->sequenceResult($t));
            } elseif (
                in_array($src['table'], ['sqlite_master', 'sqlite_schema', 'sqlite_temp_master', 'sqlite_temp_schema'], true)
                    && !isset($this->virtual[$src['table']])
            ) {
                $this->registerResult($src['table'], $this->catalogResult($t, $src['table']));
            }
            return $src;
        };
        if ($s['source'] !== null) {
            $s['source'] = $fix($s['source']);
            $s['table'] = $s['source']['table'];
        }
        foreach ($s['joins'] as &$j) $j = $fix($j);
        unset($j);
        return $s;
    }

    // True when the query reads table $name in any FROM clause, however deeply nested.
    private function readsTable(array $x, string $name): bool {
        if (array_key_exists('table', $x) && array_key_exists('alias', $x) && $x['table'] === $name) return true;
        foreach ($x as $child) if (is_array($child) && $this->readsTable($child, $name)) return true;
        return false;
    }

    // Each common table expression is materialised once, in order; later ones may read
    // earlier ones. A table that reads itself is evaluated recursively. Names shadow stored
    // tables for the duration of the query.
    private function withSelect(Transaction $t, array $s, array $p): Result {
        $outer = $this->virtual;
        try {
            $this->materializeWith($t, $s, $p, $this->recursionHint($s, $p));
            $s['with'] = [];
            return $this->runSelect($t, $s, $p);
        } finally {
            $this->virtual = $outer;
        }
    }

    // Register each CTE of $s as a virtual table. The caller restores $this->virtual.
    private function materializeWith(Transaction $t, array $s, array $p, ?int $hint): void {
        $defined = [];
        $bytes = [0];
        {
            foreach ($s['with'] as [$name, $columns, $query]) {
                if (isset($defined[$name])) throw new SqlError('Duplicate WITH table name: ' . $name);
                $defined[$name] = true;
                $reads = $this->readsTable($query, $name);
                if ($reads && !$this->referencedAfter($s, $name)) {
                    // A recursive table nothing reads is never evaluated.
                    $this->registerVirtual($name, $columns ?? [], [], [], $bytes);
                    continue;
                }
                $r = $reads
                    ? $this->recursiveTable($t, $name, $columns, $query, $p, $hint, $bytes)
                    : $this->runSelect($t, $query, $p);
                $columns ??= $r->columns;
                if (count($columns) !== count($r->columns))
                    throw new SqlError('WITH column list does not match the query: ' . $name);
                if (count(array_unique(array_map('strtolower', $columns))) !== count($columns))
                    throw new SqlError('Duplicate column name in WITH table: ' . $name);
                $this->registerVirtual(
                    $name,
                    $columns,
                    $r->rows,
                    $reads ? [] : $r->declaredTypes,
                    $bytes,
                    $reads ? [] : $r->affinities,
                    $reads ? [] : $r->collations
                );
            }
        }
    }

    // True when the query body, or a CTE defined after $name, reads it.
    private function referencedAfter(array $s, string $name): bool {
        $after = false;
        foreach ($s['with'] as [$other, , $query]) {
            if ($other === $name) {
                $after = true;
                continue;
            }
            if ($after && $this->readsTable($query, $name)) return true;
        }
        return $this->readsTable(array_replace($s, ['with' => []]), $name);
    }

    // An outer "SELECT ... FROM cte LIMIT n" needs at most n + offset rows of a recursive table.
    private function recursionHint(array $s, array $p): ?int {
        if (
            $s['limit'] === null
                || $s['where'] !== null
                || $s['order']
                || $s['group']
                || $s['joins']
                || $s['compound']
                || $s['distinct']
                || $s['having'] !== null
        )
            return null;
        foreach ($s['cols'] as [$x]) if ($this->advIsAgg($x)) return null;
        $const = new Evaluator($p);
        try {
            $const->validate($s['limit']);
            $limit = Values::integerKey($const->value($s['limit']));
            $offset = 0;
            if ($s['offset'] !== null) {
                $const->validate($s['offset']);
                $offset = max(0, Values::integerKey($const->value($s['offset'])));
            }
        } catch (SqlError) {
            return null;
        }
        return $limit < 0 ? null : $limit + $offset;
    }

    // initial-select UNION [ALL] recursive-select: the recursive select reads the rows added by the
    // previous round. The queue is first in, first out unless the query has an ORDER BY.
    private function recursiveTable(
        Transaction $t,
        string $name,
        ?array $columns,
        array $query,
        array $p,
        ?int $hint,
        array &$bytes
    ): Result {
        if (!$query['compound']) throw new SqlError('Circular reference: ' . $name);
        $branches = [[true, array_replace($query, ['compound' => [], 'order' => [], 'limit' => null, 'offset' => null]), 'union']];
        foreach ($query['compound'] as $entry) {
            if (isset($entry[3])) throw new SqlError('CORRESPONDING is not allowed in a recursive query');
            $branches[] = $entry;
        }
        $initial = [];
        $recursive = [];
        $distinct = false;
        foreach ($branches as $i => [$all, $branch, $op]) {
            if ($this->readsTable($branch, $name)) {
                if ($i === 0) throw new SqlError('Circular reference: ' . $name);
                if ($op !== 'union') throw new SqlError('Recursive table ' . $name . ' must use UNION or UNION ALL');
                $recursive[] = $branch;
                $distinct = $distinct || !$all;
            } elseif ($recursive) throw new SqlError('Recursive SELECT must follow the initial SELECTs: ' . $name);
            else $initial[] = [$all, $branch, $op];
        }
        if (!$recursive) throw new SqlError('Circular reference: ' . $name);
        $head = array_shift($initial)[1];
        $init = $this->runSelect($t, array_replace($head, ['compound' => $initial]), $p);
        $names = array_map('strtolower', $columns ?? $init->columns);
        $const = new Evaluator($p);
        $limit = -1;
        $offset = 0;
        foreach (['limit', 'offset'] as $k)
            if ($query[$k] !== null) {
                $const->validate($query[$k]);
                $$k = Values::integerKey($const->value($query[$k]));
            }
        $offset = max(0, $offset);
        $order = [];
        foreach ($query['order'] as [$x, $dir]) {
            $i = null;
            if ($x[0] === 'literal' && $x[1] === 'int') $i = Values::literal('int', $x[2]) - 1;
            elseif ($x[0] === 'col') {
                $found = array_search($x[1], $names, true);
                if ($found !== false) $i = $found;
            }
            if (!is_int($i) || $i < 0 || $i >= count($names))
                throw new SqlError('ORDER BY of a recursive table must name an output column or position');
            $order[] = [$i, $dir];
        }
        $seen = [];
        $queue = [];
        $push = function (array $row) use (&$queue, &$seen, $distinct): void {
            if ($distinct) {
                $key = $this->distinctKey($row);
                if (isset($seen[$key])) return;
                $seen[$key] = true;
            }
            $queue[] = $row;
        };
        foreach ($init->rows as $row) $push($row);
        $out = [];
        $emitted = 0;
        $need = $limit >= 0 ? $limit + $offset : null;
        if ($hint !== null) $need = $need === null ? $hint : min($need, $hint);
        $cmp = function (array $a, array $b) use ($order): int {
            foreach ($order as [$i, $dir]) {
                $c = Values::compare($a[$i], $b[$i]);
                if ($c !== 0) return $c * $dir;
            }
            return 0;
        };
        while ($queue && ($need === null || $emitted < $need)) {
            if ($order) {
                $best = 0;
                foreach ($queue as $i => $row) if ($cmp($row, $queue[$best]) < 0) $best = $i;
                $batch = [$queue[$best]];
                array_splice($queue, $best, 1);
            } else {
                $batch = $queue;
                $queue = [];
            }
            foreach ($batch as $row) {
                $out[] = $row;
                if (++$emitted > 100000) throw new SqlError('Recursive table row limit: ' . $name);
            }
            $this->registerVirtual($name, $names, $batch, [], $bytes);
            foreach ($recursive as $branch) foreach ($this->runSelect($t, $branch, $p)->rows as $row) $push($row);
        }
        $out = array_slice($out, $offset, $limit < 0 ? null : $limit);
        return new Result($names, $out, plan: 'RECURSIVE CTE');
    }

    // The columns two operands of CORRESPONDING share by name (or the BY list); each side is cut down to them,
    // in the order of the left operand (of the BY list when there is one).
    private function correspondingColumns(array $left, array $right, array $by): array {
        $lower = fn (array $names) => array_map(fn ($n) => strtolower((string)$n), $names);
        $l = $lower($left);
        $r = $lower($right);
        $names = $by ? $lower($by) : array_values(array_filter(array_unique($l), fn ($n) => in_array($n, $r, true)));
        if (!$names) throw new SqlError('CORRESPONDING operands have no column in common');
        $li = [];
        $ri = [];
        foreach ($names as $n) {
            $a = array_search($n, $l, true);
            $b = array_search($n, $r, true);
            if ($a === false || $b === false || count(array_keys($l, $n, true)) > 1 || count(array_keys($r, $n, true)) > 1)
                throw new SqlError('CORRESPONDING column is missing or ambiguous: ' . $n);
            $li[] = $a;
            $ri[] = $b;
        }
        return [$li, $ri];
    }

    // UNION, UNION ALL, INTERSECT and EXCEPT have equal precedence and combine from left to right.
    private function compoundSelect(Transaction $t, array $s, array $p): Result {
        $first = array_replace($s, ['compound' => [], 'order' => [], 'limit' => null, 'offset' => null]);
        $r = $this->runSelect($t, $first, $p);
        $columns = $r->columns;
        $types = $r->declaredTypes;
        $colls = $r->collations;
        $collated = $r->collated;
        $affinities = $r->affinities;
        $rows = $r->rows;
        foreach ($s['compound'] as $entry) {
            [$all, $query, $op] = $entry;
            $r = $this->runSelect($t, $query, $p);
            if (isset($entry[3])) {
                [$li, $ri] = $this->correspondingColumns($columns, $r->columns, $entry[3]);
                $pick = fn (array $list, array $at) => array_map(fn ($i) => ($list ?? [])[$i] ?? null, $at);
                $rows = array_map(fn ($row) => $pick($row, $li), $rows);
                foreach (['columns', 'types', 'colls', 'collated', 'affinities'] as $name) $$name = $pick($$name, $li);
                $r = new Result(
                    $pick($r->columns, $ri),
                    array_map(fn ($row) => $pick($row, $ri), $r->rows),
                    declaredTypes: $pick($r->declaredTypes, $ri),
                    collations: $pick($r->collations, $ri),
                    affinities: $pick($r->affinities, $ri),
                    collated: $pick($r->collated, $ri)
                );
            }
            if (count($r->columns) !== count($columns))
                throw new SqlError('SELECTs to the left and right of ' . strtoupper($op) . ' do not have the same number of result columns');
            foreach ($types as $i => $type) if ($type !== ($r->declaredTypes[$i] ?? null)) $types[$i] = null;
            // The collation of a compound column comes from the leftmost branch that has one.
            foreach (array_keys($columns) as $i)
                if (!($collated[$i] ?? false) && ($r->collated[$i] ?? false)) {
                    $colls[$i] = $r->collations[$i] ?? null;
                    $collated[$i] = true;
                }
            if ($op === 'union') {
                // SQLite keeps the last of several equal rows of a UNION (1 UNION 1.0 gives 1.0); when it merges
                // two ordered sides instead, each side keeps its first row and the right one wins a tie.
                if (!$all && $s['order']) {
                    $rows = $this->distinctRows($rows, $colls);
                    $r = new Result($r->columns, $this->distinctRows($r->rows, $colls));
                }
                $rows = array_merge($rows, $r->rows);
                if (!$all) $rows = $this->distinctRows($rows, $colls, true);
            } else {
                $right = [];
                foreach ($r->rows as $row) $right[$this->distinctKey($row, $colls)] = true;
                $kept = [];
                foreach ($rows as $row) {
                    $key = $this->distinctKey($row, $colls);
                    // Like UNION: the last of several equal rows survives, unless an ORDER BY merges sorted sides.
                    if (isset($kept[$key]) && $s['order']) continue;
                    if (isset($right[$key]) === ($op === 'intersect')) $kept[$key] = $row;
                }
                $rows = array_values($kept);
            }
            // Without ORDER BY the rows come back in the order of SQLite's temporary index.
            if (!$all && !$s['order']) $rows = $this->sortRows($rows, $colls);
            if (count($rows) > 100000) throw new SqlError('Compound SELECT result limit');
        }
        $orders = [];
        foreach ($s['order'] as [$x, $dir]) {
            $i = null;
            $coll = null;
            if ($x[0] === 'collate') {
                $coll = Values::collation($x[2]);
                $x = $x[1];
            }
            if ($x[0] === 'literal' && $x[1] === 'int') $i = Values::literal('int', $x[2]) - 1;
            elseif ($x[0] === 'col') {
                $found = array_search($x[1], array_map('strtolower', $columns), true);
                if ($found !== false) $i = $found;
            }
            if (!is_int($i) || $i < 0 || $i >= count($columns))
                throw new SqlError('ORDER BY term does not match any column in the result set');
            $orders[] = [$i, $dir, $coll ?? ($colls[$i] ?? null)];
        }
        if ($orders)
            usort($rows, function ($a, $b) use ($orders) {
                foreach ($orders as [$i, $dir, $coll]) {
                    $c = Values::compareWith($a[$i], $b[$i], $coll);
                    if ($c !== 0) return $c * $dir;
                }
                return 0;
            });
        $const = new Evaluator($p);
        $limit = -1;
        $offset = 0;
        foreach (['limit', 'offset'] as $name)
            if ($s[$name] !== null) {
                $const->validate($s[$name]);
                $$name = Values::integerKey($const->value($s[$name]));
            }
        return new Result(
            $columns,
            array_slice($rows, max(0, $offset), $limit < 0 ? null : $limit),
            plan: 'COMPOUND SELECT',
            declaredTypes: $types,
            collations: $colls,
            affinities: $affinities,
            collated: $collated
        );
    }

    private function sortRows(array $rows, array $colls): array {
        usort($rows, function ($a, $b) use ($colls) {
            foreach ($a as $i => $v) {
                $c = Values::compareWith($v, $b[$i], $colls[$i] ?? null);
                if ($c !== 0) return $c;
            }
            return 0;
        });
        return $rows;
    }

    private function distinctRows(array $rows, array $colls = [], bool $lastWins = false): array {
        $unique = [];
        foreach ($rows as $row) {
            $key = $this->distinctKey($row, $colls);
            if ($lastWins) $unique[$key] = $row;
            else $unique[$key] ??= $row;
        }
        return array_values($unique);
    }

    // ---- subqueries -------------------------------------------------------------------------

    private function resolveSubqueries(Transaction $t, array $s, array $p): array {
        $walk = fn (array $x): array => $this->resolveExpr($t, $x, $p);
        foreach ($s['cols'] as &$c) $c[0] = $walk($c[0]);
        unset($c);
        foreach (['where', 'having', 'limit', 'offset'] as $k) if ($s[$k] !== null) $s[$k] = $walk($s[$k]);
        $s['group'] = array_map($walk, $s['group']);
        foreach ($s['order'] as &$o) $o[0] = $walk($o[0]);
        unset($o);
        foreach ($s['joins'] as &$j) if ($j['on'] !== null) $j['on'] = $walk($j['on']);
        unset($j);
        return $s;
    }

    // Subqueries of one expression of a statement that is about to run.
    private function resolveExpr(Transaction $t, array $x, array $p): array {
        if (!in_array($x[0], ['subquery', 'inquery'], true))
            return $this->advChildren($x, fn (array $y): array => $this->resolveExpr($t, $y, $p));
        [$q, $refs, $owner] = $this->correlateSub($t, $x[2], $p, []);
        $left = $x[0] === 'inquery' ? $this->resolveExpr($t, $x[1], $p) : null;
        if ($refs) return $this->correlatedNode($t, $x, $q, $refs, $left, $owner);
        return $this->materializeSubquery($t, $x, $q, $left, $p);
    }

    private function correlatedNode(Transaction $t, array $x, array $q, array $refs, ?array $left, int $owner): array {
        $kind = $x[0] === 'inquery' ? 'in' : $x[1];
        $node = ['csub', $kind, $q, $refs, $left, $kind === 'in' ? $x[3] : false, $this->subqueryAffinity($q, $t), $owner];
        if (isset($x[4])) $node[8] = $x[4];
        return $node;
    }

    // The affinity of the first column of a subquery: a CAST or a plain column of one of its tables.
    private function subqueryAffinity(array $q, ?Transaction $t = null): ?string {
        $expr = $q['cols'][0][0] ?? null;
        if ($expr === null) return null;
        return match ($expr[0]) {
            'cast' => Values::affinity($expr[2]),
            'resolved' => $expr[2],
            'col', 'qualified' => $t === null ? null : $this->sourceColumnAffinity($t, $q, $expr),
            default => null
        };
    }

    private function sourceColumnAffinity(Transaction $t, array $q, array $expr): ?string {
        $sources = [];
        if ($q['table'] !== null) $sources[] = [$q['source']['alias'] ?? $q['table'], $q['table']];
        foreach ($q['joins'] as $j) $sources[] = [$j['alias'], $j['table']];
        $name = $expr[0] === 'col' ? $expr[1] : $expr[2];
        foreach ($sources as [$alias, $table]) {
            if ($expr[0] === 'qualified' && $expr[1] !== $alias) continue;
            try {
                $schema = $this->schema($t, $table);
            } catch (SqlError) {
                continue;
            }
            foreach ($schema['cols'] as $c) if ($c['name'] === $name) return $c['aff'] ?? null;
        }
        return null;
    }

    // A subquery without outer references runs once, on the same snapshot.
    private function materializeSubquery(Transaction $t, array $x, array $q, ?array $left, array $p): array {
        $kind = $x[0] === 'inquery' ? 'in' : $x[1];
        $q['subqueryCap'] = true;
        if ($kind !== 'in') {
            $e = new Evaluator($p);
            $limit = -1;
            if ($q['limit'] !== null) {
                $e->validate($q['limit']);
                $limit = Values::integerKey($e->value($q['limit']));
            }
            if (!$q['compound'] || $q['limit'] === null) $q['limit'] = ['lit', $limit === 0 ? 0 : 1];
        }
        $r = $this->runSelect($t, $q, $p);
        if ($kind === 'exists') return ['lit', (int) ($r->rows !== [])];
        if (count($r->columns) !== 1) throw new SqlError('Subquery must return one column');
        $type = $r->declaredTypes[0] ?? null;
        $aff = $this->subqueryAffinity($q) ?? ($type === null ? null : Values::affinity($type));
        if ($kind === 'scalar') return ['resolved', $r->rows[0][0] ?? null, $aff];
        $node = [
            'inselect',
            $left,
            array_map(fn ($row) => ['resolved', $row[0], $aff], $r->rows),
            $x[3],
            $r->collations[0] ?? null,
            ++$this->correlationSeq // names the list, so that the evaluator can keep a hash of it
        ];
        if (isset($x[4])) $node[6] = $x[4];
        return $node;
    }

    private function outerRef(array $x, array &$R): array {
        $key = serialize($x);
        if (!isset($R['index'][$key])) {
            $R['index'][$key] = count($R['list']);
            $R['list'][] = $x;
        }
        return ["\0outer", $R['owner'], $R['index'][$key]];
    }

    // Analyse a subquery found in an expression: [query with outer references replaced by
    // placeholders, outer column references, owner id].
    private function correlateSub(Transaction $t, array $q, array $p, array $ctes): array {
        $R = ['owner' => ++$this->correlationSeq, 'list' => [], 'index' => []];
        $q = $this->correlateInline($t, $q, $p, $ctes, $R);
        return [$q, $R['list'], $R['owner']];
    }

    private function correlateInline(Transaction $t, array $q, array $p, array $ctes, array &$R): array {
        foreach ($q['with'] ?? [] as $i => [$name, $columns, $cq]) {
            $ctes[$name] = $this->scopeColumns($t, $columns, $cq, $ctes + [$name => []]);
            $q['with'][$i] = [$name, $columns, $this->correlateInline($t, $cq, $p, $ctes, $R)];
        }
        $q = $this->correlateLevel($t, $q, $p, $ctes, $R);
        foreach ($q['compound'] as $i => [$all, $branch, $op])
            $q['compound'][$i] = [$all, $this->correlateLevel($t, $branch, $p, $ctes, $R), $op] + array_slice($q['compound'][$i], 3);
        return $q;
    }

    private function correlateLevel(Transaction $t, array $q, array $p, array $ctes, array &$R): array {
        $scope = $this->levelScope($t, $q, $ctes);
        $w = function (array $x) use ($t, $p, $scope, $ctes, &$R): array {
            return $this->correlateExpr($t, $x, $p, $scope, $ctes, $R);
        };
        foreach ($q['cols'] as &$c) $c[0] = $w($c[0]);
        unset($c);
        foreach (['where', 'having', 'limit', 'offset'] as $k) if ($q[$k] !== null) $q[$k] = $w($q[$k]);
        $q['group'] = array_map($w, $q['group']);
        foreach ($q['order'] as &$o) $o[0] = $w($o[0]);
        unset($o);
        foreach ($q['joins'] as &$j) if ($j['on'] !== null) $j['on'] = $w($j['on']);
        unset($j);
        // Derived tables run inline with the query; what they cannot resolve comes from outside it.
        if ($q['source'] !== null && isset($q['source']['query']))
            $q['source']['query'] = $this->correlateInline($t, $q['source']['query'], $p, $ctes, $R);
        foreach ($q['joins'] as &$j)
            if (isset($j['query'])) $j['query'] = $this->correlateInline($t, $j['query'], $p, $ctes, $R);
        unset($j);
        return $q;
    }

    private function correlateExpr(Transaction $t, array $x, array $p, array $scope, array $ctes, array &$R): array {
        if ($x[0] === 'col' || $x[0] === 'qualified') {
            $known = $x[0] === 'col'
                ? isset($scope['bare'][$x[1]])
                : isset($scope['qual'][$x[1] . '.' . $x[2]]);
            return $known ? $x : $this->outerRef($x, $R);
        }
        if (!in_array($x[0], ['subquery', 'inquery'], true))
            return $this->advChildren($x, function (array $y) use ($t, $p, $scope, $ctes, &$R): array {
                return $this->correlateExpr($t, $y, $p, $scope, $ctes, $R);
            });
        [$q, $refs, $owner] = $this->correlateSub($t, $x[2], $p, $ctes);
        $left = $x[0] === 'inquery' ? $this->correlateExpr($t, $x[1], $p, $scope, $ctes, $R) : null;
        if ($refs) {
            foreach ($refs as &$ref) $ref = $this->correlateExpr($t, $ref, $p, $scope, $ctes, $R);
            unset($ref);
            return $this->correlatedNode($t, $x, $q, $refs, $left, $owner);
        }
        // Outside any WITH of the enclosing query an uncorrelated subquery is evaluated now, once.
        if (!$ctes) return $this->materializeSubquery($t, $x, $q, $left, $p);
        return $x[0] === 'inquery'
            ? array_merge(['inquery', $left, $q, $x[3]], isset($x[4]) ? [$x[4]] : [])
            : ['subquery', $x[1], $q];
    }

    // The columns a SELECT level can see: bare names, alias.name pairs and select-list aliases.
    private function levelScope(Transaction $t, array $q, array $ctes): array {
        $bare = [];
        $qual = [];
        $sources = $q['source'] === null ? [] : array_merge([$q['source']], $q['joins']);
        foreach ($sources as $src) {
            [$columns, $rowid] = $this->sourceColumns($t, $src, $ctes);
            foreach ($rowid ? array_merge($columns, ['rowid', '_rowid_', 'oid']) : $columns as $c) {
                $bare[$c] = true;
                $qual[$src['alias'] . '.' . $c] = true;
            }
        }
        foreach ($q['cols'] as [, $alias]) if ($alias !== null) $bare[$alias] = true;
        return ['bare' => $bare, 'qual' => $qual];
    }

    // [column names, has rowid] of one FROM item.
    private function sourceColumns(Transaction $t, array $src, array $ctes): array {
        if (isset($ctes[$src['table']]) && !isset($src['query'])) return [$ctes[$src['table']], false];
        if (isset($src['query'])) return [$this->queryColumns($t, $src['query'], $ctes), false];
        if (isset($src['call'])) return [$this->tableFunctionColumns($src['call'][0]), false];
        try {
            $schema = $this->schema($t, $src['table']);
        } catch (SqlError) {
            return [[], false];
        }
        return [array_column($schema['cols'], 'name'), !isset($schema['virtual'])];
    }

    // Lower case column names of a common table expression, for the lookups.
    private function scopeColumns(Transaction $t, ?array $columns, array $q, array $ctes): array {
        return $columns === null ? $this->queryColumns($t, $q, $ctes) : array_map('strtolower', $columns);
    }

    private function queryColumns(Transaction $t, array $q, array $ctes): array {
        foreach ($q['with'] ?? [] as [$name, $columns, $cq]) $ctes[$name] = $this->scopeColumns($t, $columns, $cq, $ctes + [$name => []]);
        $names = [];
        $sources = $q['source'] === null ? [] : array_merge([$q['source']], $q['joins']);
        foreach ($q['cols'] as [$x, $alias]) {
            if ($x[0] === 'star' || $x[0] === 'qstar') {
                foreach ($sources as $src) {
                    if ($x[0] === 'qstar' && $x[1] !== $src['alias']) continue;
                    array_push($names, ...$this->sourceColumns($t, $src, $ctes)[0]);
                }
            } elseif ($alias !== null) $names[] = $alias;
            elseif ($x[0] === 'col') $names[] = $x[1];
            elseif ($x[0] === 'qualified') $names[] = $x[2];
        }
        return $names;
    }

    private function substitute(array $x, int $owner, array $values, array $affinities, array $collations): array {
        if (($x[0] ?? null) === "\0outer" && $x[1] === $owner) {
            $node = ['resolved', $values[$x[2]], $affinities[$x[2]]];
            if (($collations[$x[2]] ?? null) !== null) $node[] = $collations[$x[2]];
            return $node;
        }
        foreach ($x as $k => $v) if (is_array($v)) $x[$k] = $this->substitute($v, $owner, $values, $affinities, $collations);
        return $x;
    }

    // Statement-scoped hooks: correlated subqueries and the connection state functions.
    private function withHooks(Transaction $t, array $p, callable $work, bool $cache = true): mixed {
        $previous = [Evaluator::$subquery, Evaluator::$context, SqlDate::$now, $this->subqueryCache];
        $this->subqueryCache = [];
        SqlDate::$now = null;
        Evaluator::$context = fn (string $name): int => match ($name) {
            'last_insert_rowid' => $this->lastId,
            'changes' => $this->changes,
            default => $this->totalChanges
        };
        Evaluator::$subquery = function (array $node, array $values, array $affinities, array $collations) use ($t, $p, $cache): array {
            $key = $node[7] . '|' . Values::encodeRow($values);
            if ($cache && isset($this->subqueryCache[$key])) return $this->subqueryCache[$key];
            [, $kind, $q] = $node;
            $q = $this->substitute($q, $node[7], $values, $affinities, $collations);
            if ($kind !== 'in' && $q['limit'] === null && !$q['compound']) $q['limit'] = ['lit', 1];
            $r = $this->runSelect($t, $q, $p);
            if ($kind === 'exists') $out = ['exists', (int) ($r->rows !== []), null];
            else {
                if (count($r->columns) !== 1) throw new SqlError('Subquery must return one column');
                $type = $r->declaredTypes[0] ?? null;
                // A column of the outer row has no declared type here, but it keeps its affinity.
                $aff = $type === null ? ($r->affinities[0] ?? null) : Values::affinity($type);
                $out = $kind === 'scalar'
                    ? ['scalar', $r->rows[0][0] ?? null, $node[6] ?? $aff]
                    : ['in', array_column($r->rows, 0), $aff, $r->collations[0] ?? null];
            }
            if (!$cache) return $out;
            if (count($this->subqueryCache) >= 20000) $this->subqueryCache = [];
            return $this->subqueryCache[$key] = $out;
        };
        try {
            return $work();
        } finally {
            [Evaluator::$subquery, Evaluator::$context, SqlDate::$now, $this->subqueryCache] = $previous;
        }
    }
}
