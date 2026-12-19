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
        $t->put(self::viewKey($name), Codec::encode([
            'name' => $name,
            'label' => $s['label'],
            'cols' => $s['cols'],
            'body' => $s['body'],
            'sql' => 'CREATE VIEW ' . $s['text'],
            'seq' => $this->nextSequence($t)
        ]));
        return new Result();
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
