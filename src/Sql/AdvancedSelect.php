<?php

declare(strict_types=1);

namespace GrugletDB\Sql;

use GrugletDB\Transaction;

// Original relational execution. AST is resolved to fully qualified internal
// column keys before evaluation, so duplicate column names cannot shadow.
trait AdvancedSelect {
    // Estimated memory of the joined tables of one statement.
    private const JOIN_BYTES = 50331648;

    private function advChildren(array $x, callable $f): array {
        switch ($x[0]) {
            case 'case':
                if ($x[1] !== null) $x[1] = $f($x[1]);
                $x[2] = array_map(fn ($arm) => [$f($arm[0]), $f($arm[1])], $x[2]);
                if ($x[3] !== null) $x[3] = $f($x[3]);
                break;
            case 'unary':
                $x[2] = $f($x[2]);
                break;
            case 'cast':
                $x[1] = $f($x[1]);
                break;
            case 'binary':
                $x[2] = $f($x[2]);
                $x[3] = $f($x[3]);
                break;
            case 'in':
            case 'inselect':
                $x[1] = $f($x[1]);
                $x[2] = array_map($f, $x[2]);
                break;
            case 'between':
                foreach ([1, 2, 3] as $i) $x[$i] = $f($x[$i]);
                break;
            case 'call':
                $x[2] = array_map($f, $x[2]);
                break;
            case 'collate':
                $x[1] = $f($x[1]);
                break;
            case 'escape':
                foreach ([2, 3, 4] as $i) $x[$i] = $f($x[$i]);
                break;
            case 'csub':
                $x[3] = array_map($f, $x[3]);
                if ($x[4] !== null) $x[4] = $f($x[4]);
                break;
        }
        return $x;
    }

    // Columns of a table joined with USING or NATURAL that stand for the same column of the left side: a bare
    // name no longer reaches them, and * lists them once.
    private array $advHidden = [];

    // The USING / NATURAL columns of a RIGHT or FULL join, which are COALESCE(left, right): a bare name and *
    // read them through this expression, keyed by the left column.
    private array $advMerged = [];

    private function advResolve(array $x, array $scope, array $aliases = [], bool $preferAlias = false): array {
        if ($x[0] === 'qualified') {
            $key = $x[1] . '.' . $x[2];
            if (!array_key_exists($key, $scope)) throw new SqlError('Unknown column: ' . $key);
            return ['col', $key];
        }
        if ($x[0] === 'col') {
            $n = $x[1];
            if ($preferAlias && isset($aliases[$n])) return $aliases[$n];
            $matches = [];
            foreach ($scope as $k => $v)
                if (!isset($this->advHidden[$k]) && substr($k, strpos($k, '.') + 1) === $n) $matches[] = $k;
            if (count($matches) > 1) throw new SqlError('Ambiguous column: ' . $n);
            if ($matches) return isset($this->advMerged[$matches[0]]) ? $this->advResolve($this->advMerged[$matches[0]], $scope) : ['col', $matches[0]];
            if (isset($aliases[$n])) return $aliases[$n];
            throw new SqlError('Unknown column: ' . $n);
        }
        return $this->advChildren($x, fn ($y) => $this->advResolve($y, $scope, $aliases, $preferAlias));
    }

    private function advIsAgg(array $x): bool {
        if (Evaluator::isAggregate($x)) return true;
        $has = false;
        $this->advChildren($x, function ($y) use (&$has) {
            $has = $this->advIsAgg($y) || $has;
            return $y;
        });
        return $has;
    }

    private function advCheck(array $x, Evaluator $e, bool $grouped, array $group): void {
        // Validate nested aggregate arguments independently and reject bare
        // ungrouped columns rather than silently implementing arbitrary rows.
        $walk = function ($x) use (&$walk, $e, $grouped, $group) {
            if (Evaluator::isAggregate($x)) {
                $e->validate($x, true);
                return ['lit', null];
            }
            // A column outside every aggregate and not grouped is a bare column: SQLite takes it from
            // one row of the group.
            return $this->advChildren($x, $walk);
        };
        $e->validate($walk($x));
    }

    // Columns still read outside aggregate calls; a group keeps only these.
    private function advColumns(array $x, array &$out): void {
        if ($x[0] === 'col') $out[$x[1]] = true;
        $this->advChildren($x, function ($y) use (&$out) {
            $this->advColumns($y, $out);
            return $y;
        });
    }

    // The accumulators of a group are slots of one flat array, so that a pivot with 30 aggregates costs
    // hundreds of bytes for each group instead of one PHP array for each aggregate. The first slot of a call
    // holds the row count (count, sum, total, avg), the value so far (min, max) or the text so far
    // (group_concat); sum, total and avg keep their sum in the next one, and DISTINCT adds the values seen.
    private static function aggregateLayout(array $aggs): array {
        $at = [];
        $initial = [];
        foreach ($aggs as $i => $call) {
            $at[$i] = count($initial);
            array_push($initial, ...match ($call[1]) {
                'count' => [0],
                'sum', 'total', 'avg' => [0, 0],
                default => [null]
            });
            if ($call[3] ?? false) $initial[] = null;
        }
        return [$at, $initial];
    }

    // Memory of a value beyond its slot. PHP shares the empty string, which fills most cells of a pivot.
    private static function heapBytes(mixed $v): int {
        return is_string($v) ? ($v === '' ? 0 : 32 + strlen($v)) : ($v instanceof Blob ? 80 + strlen($v->bytes) : 0);
    }

    // Folds one input row into the slots of one aggregate call.
    private function advStep(array &$state, int $at, array $call, array $row, Evaluator $e, int &$bytes): void {
        [, $name, $args] = $call;
        $v = $args[0][0] === 'star' ? 1 : $e->value($args[0], $row);
        if ($v === null) return;
        $coll = $args[0][0] === 'star' ? null : $e->collationOf($args[0]);
        if ($call[3] ?? false) {
            $seen = $at + (in_array($name, ['sum', 'total', 'avg'], true) ? 2 : 1);
            $key = $this->distinctKey([Values::fold($v, $coll)]);
            if (isset($state[$seen][$key])) return;
            $bytes += strlen($key) + ($state[$seen] === null ? 448 : 128);
            $state[$seen][$key] = true;
        }
        if ($name === 'count') {
            $state[$at]++;
        } elseif ($name === 'group_concat') {
            // As in SQLite, the separator belongs to the row it precedes, also after an empty first value,
            // and is NULL-safe.
            if ($state[$at] !== null) {
                $sep = isset($args[1]) ? Values::text($e->value($args[1], $row)) ?? '' : ',';
                $state[$at] .= $sep;
                $bytes += strlen($sep);
            }
            $piece = Values::text($v);
            $state[$at] .= $piece;
            $bytes += strlen($piece);
            if (strlen($state[$at]) > 16777216) throw new SqlError('SQL value byte limit');
        } elseif ($name === 'min' || $name === 'max') {
            if ($state[$at] === null || Values::compareWith($v, $state[$at], $coll) * ($name === 'min' ? 1 : -1) < 0) {
                $bytes += self::heapBytes($v) - self::heapBytes($state[$at]);
                $state[$at] = $v;
            }
        } else {
            $num = Values::number($v, true);
            // As in SQLite, a sum over a BLOB or over text that is not a number is REAL.
            if ($v instanceof Blob || (is_string($v) && Values::number($v) === null)) $num = (float) $num;
            $next = $state[$at + 1] + $num;
            if ($name === 'sum' && is_int($state[$at + 1]) && is_int($num) && is_float($next))
                throw new SqlError('Integer overflow in sum');
            $state[$at]++;
            $state[$at + 1] = $next;
        }
    }

    private function advFinal(string $name, array $state, int $at): mixed {
        return Values::normalize(match ($name) {
            'sum' => $state[$at] ? $state[$at + 1] : null,
            'total' => (float) $state[$at + 1],
            'avg' => $state[$at] ? (float) ($state[$at + 1] / $state[$at]) : null,
            'count',
            'group_concat',
            'min',
            'max' => $state[$at]
        });
    }

    private function advRow(array $row, string $alias): array {
        $out = [];
        foreach ($row as $k => $v) $out[$alias . '.' . $k] = $v;
        return $out;
    }

    private function advScope(array $schema, string $alias): array {
        return $this->advRow($this->affinities($schema), $alias);
    }

    private function advCollations(array $schema, string $alias): array {
        return $this->advRow($this->collations($schema), $alias);
    }

    // Only simple, deterministic predicates are moved. In particular do not move
    // calls, subqueries, arithmetic that can raise, or outer-join filters.
    // Boolean subtrees move as a unit; never split OR into individual filters.
    private function advMovable(array $x): bool {
        $atom = fn ($v) => in_array($v[0], ['col', 'literal', 'lit', 'param'], true);
        if ($x[0] === 'binary' && in_array($x[1], ['AND', 'OR'], true))
            return $this->advMovable($x[2]) && $this->advMovable($x[3]);
        if ($x[0] === 'unary' && $x[1] === 'NOT') return $this->advMovable($x[2]);
        if ($x[0] === 'binary' && in_array($x[1], ['=', '==', '!=', '<>', '<', '<=', '>', '>=', 'IS', 'IS NOT'], true))
            return $atom($x[2]) && $atom($x[3]);
        if ($x[0] === 'in')
            return $atom($x[1]) && !array_filter($x[2], fn ($v) => !$atom($v));
        if ($x[0] === 'between')
            return $atom($x[1]) && $atom($x[2]) && $atom($x[3]);
        return false;
    }

    private function advAnd(?array $a, array $b): array {
        return $a === null ? $b : ['binary', 'AND', $a, $b];
    }

    // Translate a resolved single-table predicate to the local evaluator's keys.
    private function advLocal(?array $where, array $scope, string $alias): ?array {
        $out = null;
        foreach ($this->terms($where) as $term) {
            $cols = [];
            $this->advColumns($term, $cols);
            if (!$cols || array_diff_key($cols, $scope)) continue;
            $walk = function (array $x) use (&$walk, $alias) {
                if ($x[0] === 'col') return ['col', substr($x[1], strlen($alias) + 1)];
                return $this->advChildren($x, $walk);
            };
            $out = $this->advAnd($out, $walk($term));
        }
        return $out;
    }

    // Greedy, bounded plan for comma joins only. Prefer a local equality on a
    // primary key, then a constrained source; once started prefer connected
    // equality edges over disconnected Cartesian products. Every moved term
    // remains in the final WHERE, and column resolution is never reordered.
    private function advCommaPlan(array $first, array $joins, array $schemas, array $where): array {
        $remaining = [];
        foreach (array_merge([$first], $joins) as $source)
            $remaining[$source['alias']] = $source;
        $terms = [];
        foreach ($this->terms($where) as $term) {
            $cols = [];
            $this->advColumns($term, $cols);
            if ($cols) $terms[] = [$term, $cols];
        }
        $scope = [];
        $ordered = [];
        while ($remaining) {
            $best = null;
            $bestScore = -1;
            foreach ($remaining as $alias => $source) {
                $schema = $schemas[$alias];
                $right = $this->advScope($schema, $alias);
                $available = $scope + $right;
                $score = 0;
                foreach ($terms as [$term, $cols]) {
                    // Nothing is joined yet: start from the side that holds the foreign key, so the other side is
                    // reached by primary-key point reads.
                    if (
                        !$scope && count($cols) === 2 && array_intersect_key($cols, $right) && array_diff_key($cols, $right)
                        && $term[0] === 'binary' && in_array($term[1], ['=', '=='], true)
                        && $term[2][0] === 'col' && $term[3][0] === 'col'
                    ) {
                        $isPk = [];
                        foreach ($cols as $k => $unused)
                            $isPk[(int) array_key_exists($k, $right)] = $k === substr($k, 0, (int) strrpos($k, '.')) . '.' . ($schemas[substr($k, 0, (int) strrpos($k, '.'))]['pk'] ?? "\0");
                        if (!$isPk[1] && $isPk[0]) $score += 5;
                    }
                    if (!array_intersect_key($cols, $right) || array_diff_key($cols, $available)) continue;
                    $local = !array_diff_key($cols, $right);
                    if ($local) {
                        $score += 10;
                        if ($term[0] === 'binary' && in_array($term[1], ['=', '=='], true)) {
                            foreach ([$term[2], $term[3]] as $operand)
                                if ($operand[0] === 'col' && $operand[1] === $alias . '.' . $schema['pk'])
                                    $score += 100;
                        }
                    } elseif ($term[0] === 'binary' && in_array($term[1], ['=', '=='], true)) {
                        $score += 1000;
                    }
                }
                if ($score > $bestScore) {
                    $best = $alias;
                    $bestScore = $score;
                }
            }
            $source = $remaining[$best];
            unset($remaining[$best]);
            $right = $this->advScope($schemas[$best], $best);
            $available = $scope + $right;
            $on = null;
            foreach ($terms as [$term, $cols])
                if (array_intersect_key($cols, $right) && !array_diff_key($cols, $available))
                    $on = $this->advAnd($on, $term);
            $source['on'] = $on;
            $source['kind'] = 'inner';
            $ordered[] = $source;
            $scope = $available;
        }
        return [array_shift($ordered), $ordered];
    }

    private function advSource(
        Transaction $t,
        ?array $first,
        array $schemas,
        array $joins,
        array $p,
        ?array $where,
        array $needed = [],
        bool $commaPlan = false
    ): iterable {
        if ($first === null) {
            yield [];
            return;
        }
        if ($commaPlan) [$first, $joins] = $this->advCommaPlan($first, $joins, $schemas, $where);
        $alias = $first['alias'];
        $schema = $schemas[$alias];
        $scope = $this->advScope($schema, $alias);
        // Only push AND terms whose resolved columns belong to the first
        // (preserved) source. Keep the complete WHERE as a residual predicate.
        $localWhere = null;
        foreach ($this->terms($where) as $term) {
            $valid = true;
            $hasColumn = false;
            $walk = function (array $x) use (&$walk, &$valid, &$hasColumn, $scope, $alias) {
                if ($x[0] === 'col') {
                    $hasColumn = true;
                    if (!array_key_exists($x[1], $scope)) {
                        $valid = false;
                        return $x;
                    }
                    return ['col', substr($x[1], strlen($alias) + 1)];
                }
                return $this->advChildren($x, $walk);
            };
            $local = $walk($term);
            if ($valid && $hasColumn)
                $localWhere = $localWhere === null ? $local : ['binary', 'AND', $localWhere, $local];
        }
        $localEval = $this->evaluator($p, $schema, $schema['table']);
        $collScope = $this->advCollations($schema, $alias);
        $rows = (function () use ($t, $schema, $alias, $localEval, $localWhere, $commaPlan) {
            foreach ($this->candidates($t, $schema, $localEval, $localWhere) as $row) {
                if ($commaPlan && $localWhere !== null && Values::truth($localEval->value($localWhere, $row)) !== 1) continue;
                yield $this->advRow($row, $alias);
            }
        })();
        $plan = [];
        foreach ($joins as $j) {
            $right = $j['alias'];
            $rs = $schemas[$right];
            $ra = $this->advScope($rs, $right);
            $previous = $scope;
            $scope += $ra;
            $collScope += $this->advCollations($rs, $right);
            $eval = new Evaluator($p, $scope, null, false, $collScope);
            $on = $j['on'] === null ? null : ($commaPlan ? $j['on'] : $this->advResolve($j['on'], $scope));
            if ($on !== null) {
                $eval->validate($on);
                $this->advColumns($on, $needed);
            }
            $plan[] = [$rs, $right, $ra, $previous, $on, $eval, $j['kind'], $collScope];
        }
        // Built after all ON conditions are known: a joined table keeps only the columns the statement
        // reads, and all of them share one memory budget.
        $used = 0;
        $wideWork = 0;
        $wide = count($plan) > 8;
        foreach ($plan as [$rs, $right, $ra, $previous, $on, $eval, $kind, $colls])
            $rows = $this->advJoin($t, $rows, $rs, $right, $ra, $previous, $on, $eval, $kind, $p, $colls, $needed, $used, $commaPlan, $wide, $wideWork);
        yield from $rows;
    }

    // The equality terms of an ON condition that pair an expression on the joined table with one on the
    // tables before it: the keys of a hash join. Each is [joined, earlier, joined-is-first, affinity of the
    // first operand, affinity of the second, collation].
    private function advHashTerms(?array $on, array $rightScope, array $leftScope, Evaluator $e): array {
        $out = [];
        foreach ($this->terms($on) as $term) {
            if ($term[0] !== 'binary' || !in_array($term[1], ['=', '=='], true) || $this->advVolatile($term)) continue;
            foreach ([[$term[2], $term[3], true], [$term[3], $term[2], false]] as [$right, $left, $rightFirst]) {
                $rc = $lc = [];
                $this->advColumns($right, $rc);
                $this->advColumns($left, $lc);
                if (!$rc || !$lc || array_diff_key($rc, $rightScope) || array_diff_key($lc, $leftScope)) continue;
                $out[] = [$right, $left, $rightFirst, $e->exprAffinity($term[2]), $e->exprAffinity($term[3]),
                    $e->collationOf($term[2], $term[3])];
                break;
            }
        }
        return $out;
    }

    // Expressions that must be evaluated for every pair of rows.
    private function advVolatile(array $x): bool {
        if ($x[0] === 'csub' || ($x[0] === 'call' && in_array($x[1], ['random', 'randomblob'], true))) return true;
        $volatile = false;
        $this->advChildren($x, function ($y) use (&$volatile) {
            $volatile = $this->advVolatile($y) || $volatile;
            return $y;
        });
        return $volatile;
    }

    // Values that compare equal under their ON term give equal keys, after the same affinity conversion and
    // collating sequence. Null when a NULL, which equals nothing, is involved.
    private function advHashKey(array $terms, array $row, bool $joined, Evaluator $e): ?string {
        $values = [];
        foreach ($terms as [$right, $left, $rightFirst, $aa, $ba, $collation]) {
            $v = $e->value($joined ? $right : $left, $row);
            $first = $joined === $rightFirst;
            [$a, $b] = Values::compareAffinity($first ? $v : null, $first ? null : $v, $aa, $ba);
            $v = $first ? $a : $b;
            if ($v === null) return null;
            $values[] = Values::fold($v, $collation);
        }
        return $this->distinctKey($values);
    }

    private function advJoin(
        Transaction $t, iterable $left, array $schema, string $alias, array $rightScope, array $leftScope, ?array $on,
        Evaluator $e, string $kind, array $p, array $collScope, array $needed, int &$used, bool $commaPlan, bool $wide, int &$wideWork
    ): iterable {
        $local = $this->evaluator($p, $schema, $schema['table']);
        $localWhere = $commaPlan ? $this->advLocal($on, $rightScope, $alias) : null;
        $probes = [];
        // Select equality terms within AND, not OR. Compare like affinities;
        // preserve the full ON predicate including non-indexable conditions.
        foreach ($this->terms($on) as $term) {
            if ($term[0] !== 'binary' || !in_array($term[1], ['=', '=='], true)) continue;
            foreach ([[$term[2], $term[3]], [$term[3], $term[2]]] as [$a, $b]) {
                if ($a[0] !== 'col'
                    || $b[0] !== 'col'
                    || !isset($rightScope[$a[1]], $leftScope[$b[1]])
                    || $rightScope[$a[1]] !== $leftScope[$b[1]]
                    || (($collScope[$a[1]] ?? null) ?: null) !== (($collScope[$b[1]] ?? null) ?: null)) // false is "none"
                    continue;
                $col = substr($a[1], strlen($alias) + 1);
                $probes[$col] ??= $b[1];
                break;
            }
        }
        $indexed = false;
        foreach (array_keys($probes) as $col) {
            $indexed = $indexed || $col === $schema['pk'] || in_array($col, ['rowid', '_rowid_', 'oid'], true);
            foreach ($schema['indexes'] ?? [] as $idx) $indexed = $indexed || $idx['cols'][0] === $col;
        }
        // RIGHT and FULL joins must see which joined rows nothing matched, so they always read the table once.
        $outer = in_array($kind, ['right', 'full'], true);
        if (!$indexed || $outer) $probes = [];
        // Without a usable index the joined table is read once, hashed on the equality terms if there are any.
        $hash = $probes ? [] : $this->advHashTerms($on, $rightScope, $leftScope, $e);
        $keep = [];
        foreach (array_keys($rightScope) as $key)
            if (isset($needed[$key])) $keep[substr($key, strlen($alias) + 1)] = $key;
        $direct = count($probes) === 1 && !isset($schema['virtual'])
            && (array_key_first($probes) === $schema['pk'] || in_array(array_key_first($probes), ['rowid', '_rowid_', 'oid'], true))
            ? array_key_first($probes) : null;
        $build = null;
        $work = 0;
        $count = 0;
        $nulls = array_fill_keys(array_keys($rightScope), null);
        $leftNulls = array_fill_keys(array_keys($leftScope), null);
        $orphans = [];
        $hit = [];
        $materialize = function () use (
            &$build, &$orphans, &$count, &$used, &$hash, $t, $schema, $commaPlan, $local, $localWhere, $keep, $outer, $e
        ): void {
            $build = [];
            $buildRows = $commaPlan
                ? $this->candidates($t, $schema, $local, $localWhere)
                : (function () use ($t, $schema) {
                    foreach ($this->rawRows($t, $schema) as $id => $raw) yield $this->row($schema, $id, $raw);
                })();
            foreach ($buildRows as $row) {
                if ($localWhere !== null && Values::truth($local->value($localWhere, $row)) !== 1) continue;
                $r = [];
                $bytes = 400; // the PHP array and its place in the list
                foreach ($keep as $col => $key) {
                    $v = $r[$key] = $row[$col];
                    $bytes += self::materializedValueBytes($v);
                }
                $k = '';
                if ($hash) {
                    $k = $this->advHashKey($hash, $r, true, $e);
                    if ($k === null) {
                        // Never matches, but a RIGHT or FULL join still returns it.
                        if ($outer) $orphans[] = $r;
                        continue;
                    }
                    if (!isset($build[$k])) $bytes += 100 + strlen($k);
                }
                if (++$count > 100000 || ($used += $bytes) > self::JOIN_BYTES)
                    throw new SqlError('JOIN materialization limit');
                $build[$k][$count] = $r;
            }
        };
        // Probing an index costs a lookup per left row. Once many rows have been probed, read the table once
        // and hash it instead, unless it is too big to hold: then keep probing.
        $switchTerms = $probes && $direct === null && !$outer ? $this->advHashTerms($on, $rightScope, $leftScope, $e) : [];
        $probed = 0;
        foreach ($left as $l) {
            if ($wide && ++$wideWork > 10000000) throw new SqlError('JOIN total work limit');
            $matched = false;
            if ($probes && $switchTerms && ++$probed > 32) {
                [$savedUsed, $savedCount] = [$used, $count];
                $hash = $switchTerms;
                try {
                    $materialize();
                    $probes = [];
                } catch (SqlError $x) {
                    if ($x->getMessage() !== 'JOIN materialization limit') throw $x;
                    [$used, $count, $build, $hash] = [$savedUsed, $savedCount, null, []];
                }
                $switchTerms = [];
            }
            if ($probes) {
                $predicate = $localWhere;
                $missing = false;
                foreach ($probes as $col => $leftKey) {
                    $v = $l[$leftKey];
                    if ($v === null) {
                        $missing = true;
                        break;
                    }
                    $term = ['binary', '=', ['col', $col], ['lit', $v]];
                    $predicate = $predicate === null ? $term : ['binary', 'AND', $predicate, $term];
                }
                if ($missing) $candidates = [];
                elseif ($direct !== null) {
                    // A lone primary-key probe is a point read; skip the access planning.
                    $id = Values::apply($l[$probes[$direct]], 'INTEGER');
                    $raw = is_int($id) ? $t->get(self::rowKey($schema, $id)) : null;
                    $candidates = $raw === null ? [] : [$id => $this->row($schema, $id, $raw)];
                } else $candidates = $this->candidates($t, $schema, $local, $predicate);
            } else {
                if ($build === null) $materialize();
                $k = '';
                if ($hash && $build) $k = $this->advHashKey($hash, $l, false, $e);
                $candidates = $k === null ? [] : $build[$k] ?? [];
            }
            foreach ($candidates as $n => $r) {
                if ($wide && ++$wideWork > 10000000) throw new SqlError('JOIN total work limit');
                if (++$work > 10000000) throw new SqlError('JOIN work limit');
                $joined = $l + ($probes ? $this->advRow($r, $alias) : $r);
                if ($on === null || Values::truth($e->value($on, $joined)) === 1) {
                    $matched = true;
                    if ($outer) $hit[$n] = true;
                    yield $joined;
                }
            }
            if (!$matched && ($kind === 'left' || $kind === 'full')) yield $l + $nulls;
        }
        if ($outer) {
            // The joined rows that no left row matched come back with NULL for every earlier table.
            if ($build === null) {
                foreach ($this->rawRows($t, $schema) as $id => $raw) {
                    $row = $this->row($schema, $id, $raw);
                    $r = [];
                    foreach ($keep as $col => $key) $r[$key] = $row[$col];
                    $orphans[] = $r;
                }
            } else {
                foreach ($build as $rows)
                    foreach ($rows as $n => $r) if (!isset($hit[$n])) $orphans[] = $r;
            }
            foreach ($orphans as $r) yield $leftNulls + $r;
        }
    }

    // Turns each USING / NATURAL join into an equality ON condition and works out the hidden right-hand
    // columns and the order of * (merged columns, then the rest of the left side, then the rest of the right).
    private function advUsing(array &$s, array $schemas): array {
        if (!array_filter($s['joins'], fn ($j) => isset($j['using']) || isset($j['natural']))) return [[], null];
        $hidden = [];
        $left = [];
        $first = $s['source']['alias'];
        foreach ($schemas[$first]['cols'] as $c) $left[] = [$first, $c['name'], $c['label'] ?? $c['name']];
        foreach ($s['joins'] as $i => $j) {
            $alias = $j['alias'];
            $right = [];
            foreach ($schemas[$alias]['cols'] as $c) $right[] = [$alias, $c['name'], $c['label'] ?? $c['name']];
            if (!isset($j['using']) && !isset($j['natural'])) {
                $left = array_merge($left, $right);
                continue;
            }
            $lookup = fn (array $list, string $n) => array_keys(array_filter($list, fn ($e) => strtolower($e[1]) === strtolower($n)));
            $names = $j['using'] ?? [];
            if (isset($j['natural']))
                foreach ($left as $e)
                    if ($lookup($right, $e[1]) && !in_array(strtolower($e[1]), array_map('strtolower', $names), true)) $names[] = $e[1];
            $on = null;
            $merged = [];
            $gone = [];
            foreach ($names as $n) {
                $l = $lookup($left, $n);
                $r = $lookup($right, $n);
                if (count($l) > 1) throw new SqlError('Ambiguous column: ' . $n);
                if (!$l || !$r) throw new SqlError('Unknown column in USING: ' . $n);
                $le = $left[$l[0]];
                $re = $right[$r[0]];
                $lk = $le[0] . '.' . $le[1];
                $lq = $this->advMerged[$lk] ?? ['qualified', $le[0], $le[1]];
                $on = $this->advAnd($on, ['binary', '=', $lq, ['qualified', $re[0], $re[1]]]);
                if (in_array($j['kind'], ['right', 'full'], true))
                    $this->advMerged[$lk] = ['call', 'coalesce', [$lq, ['qualified', $re[0], $re[1]]]];
                $hidden[$re[0] . '.' . $re[1]] = true;
                $merged[] = $le;
                $gone[$l[0]] = true;
                $gone['r' . $r[0]] = true;
            }
            $s['joins'][$i]['on'] = $on;
            unset($s['joins'][$i]['using'], $s['joins'][$i]['natural']);
            $rest = [];
            foreach ($left as $k => $e) if (!isset($gone[$k])) $rest[] = $e;
            foreach ($right as $k => $e) if (!isset($gone['r' . $k])) $rest[] = $e;
            $left = array_merge($merged, $rest);
        }
        return [$hidden, $left];
    }

    private function advancedSelect(Transaction $t, array $s, array $p): Result {
        $schemas = [];
        $scope = [];
        $collScope = [];
        $sources = $s['source'] === null ? [] : array_merge([$s['source']], $s['joins']);
        $this->advHidden = [];
        $this->advMerged = [];
        foreach ($sources as $src) {
            $alias = $src['alias'];
            if (str_contains($alias, '.') || isset($schemas[$alias]))
                throw new SqlError('Unsupported or duplicate table alias');
            $schema = $schemas[$alias] = $this->schema($t, $src['table']);
            $scope += $this->advScope($schema, $alias);
            $collScope += $this->advCollations($schema, $alias);
        }
        [$hidden, $starOrder] = $this->advUsing($s, $schemas);
        $this->advHidden = $hidden;
        $seen = [];
        $seenColl = [];
        foreach ($s['source'] === null ? [] : array_merge([$s['source']], $s['joins']) as $src) {
            $seen += $this->advScope($schemas[$src['alias']], $src['alias']);
            $seenColl += $this->advCollations($schemas[$src['alias']], $src['alias']);
            if (isset($src['on']) && $src['on'] !== null)
                (new Evaluator($p, $seen, null, false, $seenColl))->validate($this->advResolve($src['on'], $seen));
        }
        $e = new Evaluator($p, $scope, null, false, $collScope);
        $exprs = [];
        $columns = [];
        $aliases = [];
        foreach ($s['cols'] as [$x, $alias, $text, $spelled]) {
            if (in_array($x[0], ['star', 'qstar'], true)) {
                if ($alias !== null || !$schemas) throw new SqlError('Invalid star');
                if ($x[0] === 'star' && $starOrder !== null) {
                    foreach ($starOrder as [$a, $n, $label]) {
                        $columns[] = $label;
                        $exprs[] = isset($this->advMerged[$a . '.' . $n]) ? $this->advResolve($this->advMerged[$a . '.' . $n], $scope) : ['col', $a . '.' . $n];
                    }
                    continue;
                }
                $tables = $x[0] === 'star'
                    ? $schemas
                    : [$x[1] => $schemas[$x[1]] ?? throw new SqlError('Unknown table')];
                foreach ($tables as $a => $sc)
                    foreach ($sc['cols'] as $c) {
                        $columns[] = $c['label'] ?? $c['name'];
                        $exprs[] = ['col', $a . '.' . $c['name']];
                    }
                continue;
            }
            $columns[] = $spelled ?? $alias ?? $this->label($x, $text, $schemas);
            $exprs[] = $resolved = $this->advResolve($x, $scope);
            if ($alias !== null) $aliases[$alias] = $resolved;
        }
        $where = $s['where'] === null ? null : $this->advResolve($s['where'], $scope);
        if ($where !== null) $e->validate($where);
        $group = [];
        foreach ($s['group'] as $x) {
            if ($x[0] === 'literal' && $x[1] === 'int') {
                $n = Values::literal('int', $x[2]);
                $x = $exprs[$n - 1] ?? throw new SqlError('GROUP BY position out of range');
            } else $x = $this->advResolve($x, $scope, $aliases);
            $e->validate($x);
            $group[] = $x;
        }
        $having = $s['having'] === null ? null : $this->advResolve($s['having'], $scope, $aliases);
        $orders = [];
        foreach ($s['order'] as [$x, $dir]) {
            if ($x[0] === 'literal' && $x[1] === 'int') {
                $n = Values::literal('int', $x[2]);
                $x = $exprs[$n - 1] ?? throw new SqlError('ORDER BY position out of range');
            } else $x = $this->advResolve($x, $scope, $aliases, true);
            $orders[] = [$x, $dir];
        }
        $all = array_merge($exprs, $having === null ? [] : [$having], array_column($orders, 0));
        $grouped = (bool) $group;
        foreach ($all as $x) $grouped = $grouped || $this->advIsAgg($x);
        if ($having !== null && !$grouped) throw new SqlError('HAVING requires aggregation');
        foreach ($all as $x) $this->advCheck($x, $e, $grouped, $group);
        // Every column the statement reads outside the ON conditions.
        $needed = [];
        foreach (array_merge($all, $where === null ? [] : [$where], $group) as $x) $this->advColumns($x, $needed);
        // Aggregate calls become ['agg', n] placeholders. Groups accumulate them row
        // by row, so memory follows the number of groups and not the number of rows.
        $aggs = [];
        $keep = [];
        if ($grouped) {
            foreach ($exprs as &$x) $x = $this->extractAggregates($x, $aggs);
            unset($x);
            if ($having !== null) $having = $this->extractAggregates($having, $aggs);
            foreach ($orders as &$o) $o[0] = $this->extractAggregates($o[0], $aggs);
            unset($o);
            foreach (array_merge($exprs, $having === null ? [] : [$having], array_column($orders, 0)) as $x)
                $this->advColumns($x, $keep);
        }
        $const = new Evaluator($p);
        $limit = -1;
        $offset = 0;
        foreach (['limit', 'offset'] as $name)
            if ($s[$name] !== null) {
                $const->validate($s[$name]);
                $$name = Values::integerKey($const->value($s[$name]));
            }
        $offset = max(0, $offset);
        $out = [];
        $seen = [];
        $groups = [];
        $count = 0;
        $groupBytes = 0;
        $outputBytes = 0;
        $orderColl = array_map(fn ($o) => $e->collationOf($o[0]), $orders);
        $outColl = array_map(fn ($x) => $e->collationOf($x), $exprs);
        // With one min() or max() aggregate, bare columns come from the row that holds the extreme value.
        // The other aggregates (count, sum ...) do not change that.
        // The same call written twice (in the select list and in ORDER BY) is one aggregate.
        $extremes = [];
        foreach ($aggs as $i => $call)
            if (in_array($call[1], ['min', 'max'], true)) $extremes[serialize($call)] ??= $i;
        $extreme = count($extremes) === 1;
        $extremeAt = $extreme ? reset($extremes) : 0;
        $groupColl = array_map(fn ($x) => $e->collationOf($x), $group);
        [$at, $initial] = self::aggregateLayout($aggs);
        // An ordered page keeps only the rows up to its end.
        $topN = $orders && $limit > 0 && $limit + $offset <= 10000
            ? new TopN($limit + $offset, array_map(fn ($o) => [null, null, $o[1]], $orders))
            : null;
        $emit = function (array $source, array $states) use (
            &$out, &$seen, &$outputBytes, $s, $e, $exprs, $orders, $having, $aggs, $at, $topN, $orderColl, $outColl
        ) {
            $values = [];
            foreach ($aggs as $i => $call) $values[$i] = $this->advFinal($call[1], $states, $at[$i]);
            $value = fn (array $x) => $e->value($aggs ? $this->fillAggregates($x, $values) : $x, $source);
            if ($having !== null && Values::truth($value($having)) !== 1) return;
            $row = array_map($value, $exprs);
            if ($s['distinct']) {
                $key = $this->distinctKey($row, $outColl);
                if (isset($seen[$key])) return;
                $seen[$key] = true;
            }
            $keys = [];
            foreach ($orders as $i => $o) $keys[] = Values::fold($value($o[0]), $orderColl[$i]);
            $bytes = 400 + 24 * (count($row) + count($keys));
            foreach ($row as $v) $bytes += self::heapBytes($v);
            foreach ($keys as $v) $bytes += self::heapBytes($v);
            if ($topN !== null) {
                $topN->add($row, $keys, $bytes);
                return;
            }
            if (($outputBytes += $bytes) > 33554432) throw new SqlError('Advanced SELECT result budget');
            $out[] = [$row, $keys];
        };
        // Reordering can change which row supplies bare aggregate columns or an
        // unordered LIMIT. Keep those, explicit joins and complex/volatile
        // predicates on the existing execution path.
        $commaPlan = $where !== null && !$grouped && $limit < 0 && $offset === 0
            && $s['joins'] && !array_filter($s['joins'], fn ($j) => !($j['comma'] ?? false))
            && !array_filter($this->terms($where), fn ($term) => !$this->advMovable($term))
            && !array_filter($all, fn ($x) => $this->advVolatile($x));
        // All-inner explicit joins are the same query as a comma join with the ON terms moved into WHERE, so they
        // get the same greedy plan (a selective filter or a primary-key equality can start the join).
        if (
            !$commaPlan && $s['joins'] && !$hidden && $limit < 0 && $offset === 0
            && !array_filter($s['joins'], fn ($j) => $j['kind'] !== 'inner')
            && !array_filter($all, fn ($x) => $this->advVolatile($x))
        ) {
            $groupCols = [];
            foreach ($group as $x) if ($x[0] === 'col') $groupCols[$x[1]] = true;
            if (!$grouped || !array_diff_key($keep, $groupCols)) {
                $promoted = $where;
                $prefix = [];
                foreach ($sources as $i => $src) {
                    $prefix += $this->advScope($schemas[$src['alias']], $src['alias']);
                    if ($i > 0 && $src['on'] !== null) $promoted = $this->advAnd($promoted, $this->advResolve($src['on'], $prefix));
                }
                if ($promoted !== null && !array_filter($this->terms($promoted), fn ($term) => !$this->advMovable($term))) {
                    $where = $promoted;
                    foreach ($s['joins'] as &$j) {
                        $j['comma'] = true;
                        $j['on'] = null;
                    }
                    unset($j);
                    $this->advColumns($where, $needed);
                    $commaPlan = true;
                }
            }
        }
        if (count($s['joins']) > 8 && !$commaPlan) throw new SqlError('JOIN limit: wide join requires optimized comma plan');
        if ($limit !== 0) {
            $this->advHidden = $hidden;
            // A WHERE term cannot be pushed down to the first table when a later RIGHT or FULL join returns rows without it.
            $pushed = array_filter($s['joins'], fn ($j) => in_array($j['kind'], ['right', 'full'], true)) ? null : $where;
            foreach ($this->advSource($t, $s['source'], $schemas, $s['joins'], $p, $pushed, $needed, $commaPlan) as $row) {
                if ($where !== null && Values::truth($e->value($where, $row)) !== 1) continue;
                if ($grouped) {
                    $keyValues = [];
                    foreach ($group as $i => $x) $keyValues[] = Values::fold($e->value($x, $row), $groupColl[$i]);
                    $key = $this->distinctKey($keyValues);
                    if (!isset($groups[$key])) {
                        // The first row of a group supplies its grouped columns.
                        $first = array_intersect_key($row, $keep);
                        // The entry and its two arrays, then the columns and the accumulator slots.
                        $groupBytes += strlen($key) + 600 + 48 * count($first) + 24 * count($initial);
                        foreach ($first as $v) $groupBytes += self::heapBytes($v);
                        $groups[$key] = [$first, $initial];
                    }
                    $before = $extreme ? $groups[$key][1][$at[$extremeAt]] : null;
                    foreach ($aggs as $i => $call) $this->advStep($groups[$key][1], $at[$i], $call, $row, $e, $groupBytes);
                    if ($extreme && $groups[$key][1][$at[$extremeAt]] !== $before) $groups[$key][0] = array_intersect_key($row, $keep);
                    if ($groupBytes > 33554432) throw new SqlError('GROUP BY memory budget');
                } else {
                    if (++$count > 100000) throw new SqlError('Advanced SELECT row limit');
                    $emit($row, []);
                    if (!$orders && $limit >= 0 && count($out) >= $limit + $offset) break;
                }
            }
            if ($grouped) {
                if (!$group && !$groups) $groups = [[[], $initial]];
                foreach ($groups as &$done) {
                    [$first, $states] = $done;
                    $done = null; // released as the result grows
                    $emit($first, $states);
                    if (!$orders && $limit >= 0 && count($out) >= $limit + $offset) break;
                }
                unset($done);
            }
        }
        if ($topN !== null) $out = $topN->sorted();
        elseif ($orders)
            usort($out, function ($a, $b) use ($orders) {
                foreach ($orders as $i => $o) {
                    $c = Values::compare($a[1][$i], $b[1][$i]);
                    if ($c !== 0) return $c * $o[1];
                }
                return 0;
            });
        $types = [];
        foreach ($schemas as $alias => $schema)
            foreach ($schema['cols'] as $c) $types[$alias . '.' . $c['name']] = $c['typeText'] ?? $c['type'];
        return new Result(
            $columns,
            array_column(array_slice($out, $offset, $limit < 0 ? null : $limit), 0),
            plan: ($s['joins'] ? 'JOIN (indexed equality, hash or nested loop)' : 'SCAN') . ($grouped ? ' + GROUP' : ''),
            declaredTypes: array_map(fn ($x) => $x[0] === 'col' ? ($types[$x[1]] ?? null) : null, $exprs),
            collations: $outColl,
            collated: array_map(fn ($x) => $e->decidesCollation($x), $exprs),
            affinities: array_map(fn ($x) => $e->exprAffinity($x), $exprs)
        );
    }
}

// Legacy PHP type names; native declarations above are authoritative.
