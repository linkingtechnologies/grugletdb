<?php

declare(strict_types=1);

namespace GrugletDB\Sql;

use GrugletDB\{Codec, Transaction};

// Original GrugletDB views: CREATE VIEW / DROP VIEW. A view is stored as the text of its SELECT under
// sql:w:<hex name>. When a statement reads one, the view is added to the statement's WITH list, so
// that it is materialised once per statement, like a common table expression, and may be read anywhere
// in the statement, subqueries included. Views are read-only.
trait Views {
    private array $viewAst = [];

    private static function viewKey(string $name): string {
        return 'sql:w:' . bin2hex($name);
    }

    private function createView(Transaction $t, array $s): Result {
        $name = $s['name'];
        if (str_starts_with($name, 'sqlite_')) throw new SqlError('Reserved table name');
        if (
            $t->get(self::schemaKey($name)) !== null || $t->get(self::indexName($name)) !== null
                || $t->get(self::viewKey($name)) !== null
        ) {
            if ($s['if']) return new Result();
            throw new SqlError('Table already exists: ' . $name);
        }
        $check = $s['check'] ?? false;
        if ($check) $this->viewShape($t, (new Parser($s['body']))->parse(), $s['cols'], $name);
        $t->put(self::viewKey($name), Codec::encode([
            'name' => $name,
            'label' => $s['label'],
            'cols' => $s['cols'],
            'body' => $s['body'],
            'sql' => 'CREATE VIEW ' . $s['text'],
            'seq' => $this->nextSequence($t)
        ] + ($check ? ['check' => true] : [])));
        return new Result();
    }

    // The base table, the view columns ([name, expression over the base table]) and the predicate of a view that
    // can be written through: one real table, no join, grouping, DISTINCT, compound, WITH or LIMIT.
    private function viewShape(Transaction $t, array $q, ?array $names, string $view): array {
        $src = $q['source'] ?? null;
        if (
            ($q['op'] ?? null) !== 'select' || $src === null || isset($src['query']) || isset($src['call'])
                || $q['joins'] || $q['group'] || $q['having'] !== null || $q['distinct'] || $q['compound'] || $q['with']
                || $q['limit'] !== null || $q['offset'] !== null || ($q['slots'] ?? 0) > 0
                || $t->get(self::schemaKey($src['table'])) === null
        )
            throw new SqlError('View is not updatable: ' . $view);
        $base = $this->schema($t, $src['table']);
        $alias = $src['alias'];
        $norm = function (array $x) use (&$norm, $alias): array {
            if ($x[0] === 'qualified') return $x[1] === $alias ? ['col', $x[2]] : $x;
            return $this->advChildren($x, $norm);
        };
        $list = [];
        foreach ($q['cols'] as [$e, $as]) {
            if ($e[0] === 'qstar') throw new SqlError('View is not updatable: ' . $view);
            if ($e[0] === 'star') {
                foreach ($base['cols'] as $c) $list[] = [$c['name'], ['col', $c['name']]];
                continue;
            }
            $e = $norm($e);
            $list[] = [$as ?? ($e[0] === 'col' ? $e[1] : null), $e];
        }
        if ($names !== null) {
            if (count($names) !== count($list)) throw new SqlError('View column count mismatch: ' . $view);
            foreach ($names as $i => $n) $list[$i][0] = strtolower($n);
        }
        return [$src['table'], $list, $q['where'] === null ? null : $norm($q['where'])];
    }

    // INSERT, UPDATE and DELETE on a view (dialect statements): the same statement on its base table.
    private function viewWrite(Transaction $t, array $s): array {
        $name = $s['table'];
        $v = json_decode($t->get(self::viewKey($name)), true, 8, JSON_THROW_ON_ERROR);
        $q = $this->viewAst[$v['body']] ??= (new Parser($v['body']))->parse();
        [$table, $list, $where] = $this->viewShape($t, $q, $v['cols'], $name);
        $map = [];
        $identity = true;
        foreach ($list as [$n, $e]) {
            if ($n === null) continue;
            $map[$n] = $e;
            if ($e !== ['col', $n]) $identity = false;
        }
        $hasQuery = function (array $x) use (&$hasQuery): bool {
            if (isset($x['op'])) return true;
            foreach ($x as $c) if (is_array($c) && $hasQuery($c)) return true;
            return false;
        };
        $sub = function (array $x) use (&$sub, $map, $name, $identity, $hasQuery): array {
            if ($x[0] === 'qualified' && $x[1] === $name) $x = ['col', $x[2]];
            if ($x[0] === 'col') return $map[$x[1]] ?? throw new SqlError('No such column: ' . $x[1]);
            if (!$identity && $hasQuery($x)) throw new SqlError('View is not updatable: subquery over a renamed or computed column');
            return $this->advChildren($x, $sub);
        };
        $target = function (string $n) use ($map): string {
            $e = $map[strtolower($n)] ?? throw new SqlError('No such column: ' . $n);
            if ($e[0] !== 'col') throw new SqlError('Column is not updatable: ' . $n);
            return $e[1];
        };
        $s['table'] = $table;
        if ($s['op'] === 'insert') {
            if (($s['upsert'] ?? null) !== null || $s['replace']) throw new SqlError('View is not updatable: conflict clause');
            $s['cols'] = array_map($target, $s['cols'] ?? array_values(array_filter(array_column($list, 0), 'is_string')));
        } else {
            if ($s['op'] === 'update') foreach ($s['sets'] as $i => [$n, $expr]) $s['sets'][$i] = [$target($n), $sub($expr)];
            $user = $s['where'] === null ? null : $sub($s['where']);
            $s['where'] = $where === null ? $user : ($user === null ? $where : ['binary', 'AND', $where, $user]);
        }
        if (($v['check'] ?? false) && $where !== null && $s['op'] !== 'delete') $s['viewCheck'] = $where;
        return $s;
    }

    private function dropView(Transaction $t, array $s): Result {
        $key = self::viewKey($s['name']);
        if ($t->get($key) === null) {
            if ($s['if']) return new Result();
            throw new SqlError('No such view: ' . $s['name']);
        }
        $this->dropDependents($t, $s, $s['name'], 'view');
        $t->delete($key);
        return new Result();
    }

    // Views that read $name, directly or through other views.
    private function dependentViews(Transaction $t, string $name): array {
        $reads = [];
        foreach ($t->range('sql:w:', 'sql:w;') as $raw) {
            $v = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            $ast = $this->viewAst[$v['body']] ??= (new Parser($v['body']))->parse();
            $names = [];
            $this->sourceNames($ast, $names);
            foreach (array_column($ast['with'] ?? [], 0) as $w) unset($names[$w]);
            $reads[(string) $v['name']] = $names;
        }
        $found = [$name => true];
        $out = [];
        do {
            $grew = false;
            foreach ($reads as $view => $names)
                if (!isset($found[$view]) && array_intersect_key($names, $found)) {
                    $found[$view] = true;
                    $out[] = (string) $view;
                    $grew = true;
                }
        } while ($grew);
        return $out;
    }

    // DROP ... RESTRICT refuses while a view reads the object; DROP ... CASCADE drops those views as well.
    private function dropDependents(Transaction $t, array $s, string $name, string $what): void {
        $mode = $s['mode'] ?? null;
        if ($mode === null) return;
        $views = $this->dependentViews($t, $name);
        if ($mode === 'restrict') {
            if ($views) throw new SqlError('Cannot drop ' . $what . ' ' . $name . ': view ' . $views[0] . ' depends on it');
            return;
        }
        foreach ($views as $view) $t->delete(self::viewKey($view));
    }

    // [name, columns, sql text, creation order, name as written] of each view.
    private function viewList(Transaction $t): array {
        $views = [];
        foreach ($t->range('sql:w:', 'sql:w;') as $raw) {
            $v = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            $views[] = [$v['name'], $v['cols'], $v['sql'], (float) $v['seq'], $v['label'] ?? $v['name']];
        }
        return $views;
    }

    // Names read in the FROM clauses of a statement, however deeply nested.
    private function sourceNames(array $x, array &$names): void {
        if (isset($x['table'], $x['alias']) && is_string($x['table'])) $names[$x['table']] = true;
        foreach ($x as $child) if (is_array($child)) $this->sourceNames($child, $names);
    }

    // Adds the views that the statement reads, and those they read, in front of its WITH list.
    private function expandViews(Transaction $t, array $s): array {
        $names = [];
        $this->sourceNames($s, $names);
        if (!$names) return $s;
        $entries = [];
        $this->viewEntries($t, array_keys($names), array_flip(array_column($s['with'] ?? [], 0)), $entries, [], 0);
        if ($entries) $s['with'] = array_merge(array_values($entries), $s['with'] ?? []);
        return $s;
    }

    private function viewEntries(Transaction $t, array $names, array $shadow, array &$entries, array $path, int $depth): void {
        foreach ($names as $name) {
            if (isset($shadow[$name]) || isset($entries[$name]) || isset($this->virtual[$name])) continue;
            $raw = $t->get(self::viewKey($name));
            if ($raw === null) continue;
            if (in_array($name, $path, true)) throw new SqlError('View ' . $name . ' is circularly defined');
            if ($depth >= 16) throw new SqlError('View nesting limit');
            $v = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            $ast = $this->viewAst[$v['body']] ??= (new Parser($v['body']))->parse();
            if (($ast['op'] ?? null) !== 'select') throw new SqlError('Invalid view: ' . $name);
            $inner = [];
            $this->sourceNames($ast, $inner);
            $own = $shadow + array_flip(array_column($ast['with'] ?? [], 0));
            $this->viewEntries($t, array_keys($inner), $own, $entries, [...$path, $name], $depth + 1);
            $entries[$name] = [$name, $v['cols'], $ast];
        }
    }

    // Tokens of $sql that name table $table: after FROM or JOIN, in the rest of a FROM list, or before a dot.
    private function tableTokens(string $sql, string $table): callable {
        return function (array $tokens, int $i) use ($table): bool {
            if (!self::isName($tokens[$i], $table)) return false;
            $prev = $i > 0 ? strtoupper($tokens[$i - 1][1]) : '';
            if ($prev === '.') return false;
            if (in_array($prev, ['FROM', 'JOIN'], true)) return true;
            if (isset($tokens[$i + 1]) && $tokens[$i + 1][1] === '.') return true;
            if ($prev !== ',') return false;
            for ($k = $i - 1; $k >= 0; $k--) {
                $word = strtoupper($tokens[$k][1]);
                if (in_array($word, ['FROM', 'JOIN'], true)) return true;
                if (in_array($word, ['SELECT', 'WHERE', 'GROUP', 'HAVING', 'ORDER', 'ON', 'LIMIT', 'WITH', 'UNION', 'EXCEPT', 'INTERSECT'], true))
                    return false;
            }
            return false;
        };
    }

    // ALTER TABLE ... RENAME TO: the views that read the table follow its new name.
    private function renameInViews(Transaction $t, string $old, string $new): void {
        foreach ($t->range('sql:w:', 'sql:w;') as $key => $raw) {
            $v = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            $body = $this->renameTokens($v['body'], $this->tableTokens($v['body'], $old), $new);
            if ($body === $v['body']) continue;
            $v['sql'] = $this->renameTokens($v['sql'], $this->tableTokens($v['sql'], $old), $new);
            $v['body'] = $body;
            $t->put((string) $key, Codec::encode($v));
        }
    }

    // RENAME COLUMN would need the columns of each view rewritten; refuse instead of leaving a view broken.
    private function checkViewsBeforeColumnRename(Transaction $t, string $table): void {
        foreach ($t->range('sql:w:', 'sql:w;') as $raw) {
            $v = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            foreach ($this->tokens($v['body']) as $tok)
                if (self::isName($tok, $table)) throw new SqlError('RENAME COLUMN is not supported while a view reads the table: ' . $v['name']);
        }
    }

    // PRAGMA table_info of a view: the columns of its query.
    private function viewInfo(Transaction $t, string $name): array {
        if ($t->get(self::viewKey($name)) === null) return [];
        $q = $this->expandViews($t, (new Parser('SELECT * FROM "' . str_replace('"', '""', $name) . '" LIMIT 0'))->parse());
        $outer = $this->virtual;
        try {
            $r = $this->runSelect($t, $q, []);
        } finally {
            $this->virtual = $outer;
        }
        $rows = [];
        foreach ($r->columns as $i => $column) $rows[] = [$i, $column, $r->declaredTypes[$i] ?? '', 0, null, 0];
        return $rows;
    }
}
