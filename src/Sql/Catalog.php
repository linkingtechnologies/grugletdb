<?php

declare(strict_types=1);

namespace GrugletDB\Sql;

use GrugletDB\{Transaction, Codec};

// Original GrugletDB schema introspection and schema change: PRAGMA, sqlite_master, the table-valued
// pragma_*() functions, ALTER TABLE RENAME / RENAME COLUMN / DROP COLUMN and CREATE TABLE AS SELECT.
// Results follow SQLite 3.40's layouts; tests/sql/differential.py compares them with SQLite.
trait Catalog {
    private const PRAGMA_COLUMNS = [
        'table_info' => ['cid', 'name', 'type', 'notnull', 'dflt_value', 'pk'],
        'table_xinfo' => ['cid', 'name', 'type', 'notnull', 'dflt_value', 'pk', 'hidden'],
        'index_list' => ['seq', 'name', 'unique', 'origin', 'partial'],
        'index_info' => ['seqno', 'cid', 'name'],
        'index_xinfo' => ['seqno', 'cid', 'name', 'desc', 'coll', 'key'],
        'foreign_key_list' => ['id', 'seq', 'table', 'from', 'to', 'on_update', 'on_delete', 'match'],
        'table_list' => ['schema', 'name', 'type', 'ncol', 'wr', 'strict'],
        'database_list' => ['seq', 'name', 'file'],
        'collation_list' => ['seq', 'name']
    ];

    private function tableFunctionColumns(string $name): array {
        if ($name === 'grugletdb_history') return self::HISTORY_COLUMNS;
        $pragma = str_starts_with($name, 'pragma_') ? substr($name, 7) : '';
        if (in_array($pragma, ['user_version', 'schema_version', 'foreign_keys', 'encoding', 'page_size', 'journal_mode'], true))
            return [$pragma];
        return self::PRAGMA_COLUMNS[$pragma] ?? throw new SqlError('No such table-valued function: ' . $name);
    }

    private const HISTORY_COLUMNS = ['snapshot', 'parent', 'time_us', 'time', 'tx'];

    private function tableFunction(Transaction $t, string $name, array $args, array $p): Result {
        $this->tableFunctionColumns($name);
        $const = new Evaluator($p);
        $values = [];
        foreach ($args as $x) {
            $const->validate($x);
            $values[] = $const->value($x);
        }
        if ($name === 'grugletdb_history') {
            if (count($values) > 1) throw new SqlError('grugletdb_history takes at most one argument: the number of snapshots');
            $limit = isset($values[0]) ? Values::integerKey($values[0]) : 100;
            if ($limit === null || $limit < 1) throw new SqlError('grugletdb_history limit must be a positive integer');
            $rows = array_map(fn ($h) => [$h['snapshot'], $h['parent'], $h['time_us'], $h['time'], $h['tx']],
                $this->storage->history($limit));
            return new Result(self::HISTORY_COLUMNS, $rows, declaredTypes: ['TEXT', 'TEXT', 'INTEGER', 'TEXT', 'TEXT']);
        }
        $arg = isset($values[0]) ? Values::text($values[0]) : null;
        return $this->pragmaResult($t, substr($name, 7), $arg === null ? null : strtolower($arg), null);
    }

    private function pragma(Transaction $t, array $s): Result {
        $arg = $s['arg'] ?? null;
        return $this->pragmaResult($t, strtolower($s['name']), $arg === null ? null : strtolower((string) $arg), $s['value'] ?? null);
    }

    private function tableOrNull(Transaction $t, ?string $name): ?array {
        if ($name === null) return null;
        $raw = $t->get(self::schemaKey($name));
        return $raw === null ? null : Codec::decode($raw);
    }

    // The defining position of a column in the primary key, 0 when it is not part of it.
    private function primaryPosition(array $schema, string $column): int {
        $list = $schema['primaryKey'] ?? ($schema['pk'] === null ? [] : [$schema['pk']]);
        $at = array_search($column, $list, true);
        return $at === false ? 0 : $at + 1;
    }

    private function pragmaResult(Transaction $t, string $name, ?string $arg, mixed $value): Result {
        $columns = self::PRAGMA_COLUMNS[$name] ?? null;
        $rows = [];
        switch ($name) {
            case 'table_info':
            case 'table_xinfo':
                $schema = $this->tableOrNull($t, $arg);
                if ($schema === null && self::isSequenceTable($arg)) {
                    $rows = [[0, 'name', '', 0, null, 0], [1, 'seq', '', 0, null, 0]];
                    if ($name === 'table_xinfo') foreach ($rows as &$row) $row[] = 0;
                    unset($row);
                    break;
                }
                if ($schema === null && $arg !== null) {
                    $rows = $this->viewInfo($t, $arg);
                    if ($name === 'table_xinfo') foreach ($rows as &$row) $row[] = 0;
                    unset($row);
                    break;
                }
                foreach ($schema['cols'] ?? [] as $i => $c) {
                    $row = [
                        $i,
                        $c['label'] ?? $c['name'],
                        $c['typeText'] ?? $c['type'],
                        (int) $c['notnull'],
                        $c['defaultText'] ?? $this->defaultSql($c),
                        $this->primaryPosition($schema, $c['name'])
                    ];
                    if ($name === 'table_xinfo') $row[] = 0;
                    $rows[] = $row;
                }
                break;
            case 'index_list':
                $schema = $this->tableOrNull($t, $arg);
                $list = array_reverse($schema['indexes'] ?? []);
                $primary = $schema['primaryKey'] ?? null;
                foreach ($list as $i => $idx) {
                    $origin = !$idx['auto'] ? 'c' : (($primary !== null && $this->sameColumns($idx['cols'], $primary)) ? 'pk' : 'u');
                    $rows[] = [$i, self::shown($idx, 'name'), (int) $idx['unique'], $origin, 0];
                }
                break;
            case 'index_info':
            case 'index_xinfo':
                $table = $arg === null ? null : $t->get(self::indexName($arg));
                $schema = $table === null ? $this->autoIndexOwner($t, $arg) : $this->tableOrNull($t, $table);
                foreach ($schema['indexes'] ?? [] as $idx) {
                    if ($idx['name'] !== $arg) continue;
                    $names = array_column($schema['cols'], 'name');
                    foreach ($idx['cols'] as $i => $col) {
                        $cid = array_search($col, $names, true);
                        $label = $schema['cols'][$cid]['label'] ?? $col;
                        $rows[] = $name === 'index_info'
                            ? [$i, $cid, $label]
                            : [$i, $cid, $label, 0, $idx['coll'][$i] ?? 'BINARY', 1];
                    }
                    if ($name === 'index_xinfo') $rows[] = [count($idx['cols']), -1, null, 0, 'BINARY', 0];
                }
                break;
            case 'foreign_key_list':
                $schema = $this->tableOrNull($t, $arg);
                $foreign = array_reverse($schema['foreign'] ?? []);
                $labels = array_column($schema['cols'] ?? [], 'label', 'name');
                foreach ($foreign as $i => $fk)
                    $rows[] = [
                        $i,
                        0,
                        self::shown($fk, 'table'),
                        $labels[$fk['column']] ?? $fk['column'],
                        $fk['explicit'] ?? true ? (isset($fk['parent']) ? self::shown($fk, 'parent') : null) : null,
                        $fk['actions']['UPDATE'] ?? 'NO ACTION',
                        $fk['actions']['DELETE'] ?? 'NO ACTION',
                        'NONE'
                    ];
                break;
            case 'table_list':
                $tables = [];
                foreach ($t->range('sql:s:', 'sql:s;') as $raw) $tables[] = Codec::decode($raw);
                usort($tables, fn ($a, $b) => ($b['seq'] ?? 0) <=> ($a['seq'] ?? 0));
                foreach ($tables as $schema) {
                    if ($arg !== null && $arg !== $schema['table']) continue;
                    $rows[] = ['main', self::shown($schema, 'table'), 'table', count($schema['cols']), 0, 0];
                }
                if ($arg === null || $arg === 'sqlite_master' || $arg === 'sqlite_schema') {
                    $rows[] = ['main', 'sqlite_schema', 'table', 5, 0, 0];
                    $rows[] = ['temp', 'sqlite_temp_schema', 'table', 5, 0, 0];
                }
                break;
            case 'database_list':
                $rows[] = [0, 'main', ''];
                break;
            case 'collation_list':
                $rows = [[0, 'RTRIM'], [1, 'NOCASE'], [2, 'BINARY']];
                break;
            case 'user_version':
            case 'schema_version':
                $key = 'sql:v:' . $name;
                if ($value !== null) {
                    $t->put($key, (string) Values::integerKey($value));
                    return new Result();
                }
                $raw = $t->get($key);
                return new Result([$name], [[$raw === null ? 0 : (int) $raw]], plan: 'PRAGMA');
            case 'foreign_keys':
                return new Result(['foreign_keys'], $value === null ? [[1]] : [], plan: 'PRAGMA');
            case 'encoding':
                return new Result(['encoding'], [['UTF-8']], plan: 'PRAGMA');
            case 'integrity_check':
            case 'quick_check':
                return new Result([$name], [['ok']], plan: 'PRAGMA');
            case 'page_size':
                return new Result(['page_size'], $value === null ? [[4096]] : [], plan: 'PRAGMA');
            case 'journal_mode':
                return new Result(['journal_mode'], [['wal']], plan: 'PRAGMA');
            case 'case_sensitive_like':
            case 'recursive_triggers':
            case 'synchronous':
            case 'busy_timeout':
            case 'cache_size':
            case 'temp_store':
            case 'locking_mode':
            case 'automatic_index':
                return new Result();
            default:
                return new Result();
        }
        return new Result($columns ?? [], $rows, plan: 'PRAGMA');
    }

    private function sameColumns(array $a, array $b): bool {
        sort($a);
        sort($b);
        return $a === $b;
    }

    private function autoIndexOwner(Transaction $t, ?string $index): ?array {
        if ($index === null || !preg_match('/\Asqlite_autoindex_(.+)_[0-9]+\z/D', $index, $m)) return null;
        return $this->tableOrNull($t, $m[1]);
    }

    // The default of a column as SQLite prints it in table_info and sqlite_master.
    private function defaultSql(array $c): ?string {
        if (isset($c['defaultExpr'])) return null;
        $v = Values::untag($c['default']);
        return match (true) {
            $v === null => null,
            is_string($v) => "'" . str_replace("'", "''", $v) . "'",
            $v instanceof Blob => "x'" . bin2hex($v->bytes) . "'",
            default => Values::text($v)
        };
    }

    // ---- sqlite_master ----------------------------------------------------------------------

    private function catalogResult(Transaction $t, string $name): Result {
        $columns = ['type', 'name', 'tbl_name', 'rootpage', 'sql'];
        if ($name === 'sqlite_temp_master' || $name === 'sqlite_temp_schema')
            return new Result($columns, [], declaredTypes: ['TEXT', 'TEXT', 'TEXT', 'INT', 'TEXT']);
        $entries = [];
        $firstAuto = null;
        foreach ($t->range('sql:s:', 'sql:s;') as $raw) {
            $schema = Codec::decode($raw);
            $seq = (float) ($schema['seq'] ?? 0);
            if (($schema['autoincrement'] ?? false) && ($firstAuto === null || $seq < $firstAuto)) $firstAuto = $seq;
            $table = self::shown($schema, 'table');
            $entries[] = [$seq, 0, ['table', $table, $table, $schema['sql'] ?? null]];
            foreach ($schema['indexes'] ?? [] as $i => $idx) {
                $entries[] = $idx['auto']
                    ? [$seq, $i + 1, ['index', self::shown($idx, 'name'), $table, null]]
                    : [(float) ($idx['seq'] ?? 0), 0, ['index', self::shown($idx, 'name'), $table, $idx['sql'] ?? null]];
            }
        }
        // The table of AUTOINCREMENT sequences exists from the first AUTOINCREMENT table on, as in SQLite.
        $marker = $t->get('sql:g');
        if ($marker !== null) $firstAuto = (float) $marker;
        if ($firstAuto !== null) $entries[] = [$firstAuto, 0.5, ['table', 'sqlite_sequence', 'sqlite_sequence', 'CREATE TABLE sqlite_sequence(name,seq)']];
        foreach ($this->viewList($t) as [, , $sql, $seq, $view]) $entries[] = [$seq, 0, ['view', $view, $view, $sql]];
        usort($entries, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $rows = [];
        $page = 2;
        // A view has no page of its own.
        foreach ($entries as [, , [$type, $n, $table, $sql]]) $rows[] = [$type, $n, $table, $type === 'view' ? 0 : $page++, $sql];
        return new Result($columns, $rows, declaredTypes: ['TEXT', 'TEXT', 'TEXT', 'INT', 'TEXT']);
    }

    // Creation order of tables and indexes, as the rowid of sqlite_master.
    private function nextSequence(Transaction $t): int {
        $raw = $t->get('sql:q');
        $next = $raw === null ? 1 : (int) $raw + 1;
        $t->put('sql:q', (string) $next);
        return $next;
    }

    // ---- SQL text of a table ----------------------------------------------------------------

    private static function quoteName(string $name): string {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    // All tokens of a statement as [kind, text, start, end].
    private function tokens(string $sql): array {
        $lexer = new Lexer($sql);
        $out = [];
        while (($tok = $lexer->scan())[0] !== 'eof') $out[] = $tok;
        return $out;
    }

    private static function isName(array $tok, string $name): bool {
        return in_array($tok[0], ['word', 'ident'], true) && strtolower($tok[1]) === $name;
    }

    // Replace the identifier tokens of $sql chosen by $pick with the quoted new name.
    // Table names are always quoted; a column name only when it was quoted or is not a plain word.
    private function renameTokens(string $sql, callable $pick, string $new, bool $always = true): string {
        $tokens = $this->tokens($sql);
        $out = '';
        $at = 0;
        foreach ($tokens as $i => $tok) {
            if (!$pick($tokens, $i)) continue;
            $bare = !$always && $tok[0] === 'word' && preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/D', $new) === 1;
            $out .= substr($sql, $at, $tok[2] - $at) . ($bare ? $new : self::quoteName($new));
            $at = $tok[3];
        }
        return $out . substr($sql, $at);
    }

    // Tokens naming a table: the one after CREATE TABLE / ON, and the ones after REFERENCES.
    private function renameTableSql(string $sql, string $old, string $new): string {
        return $this->renameTokens($sql, function (array $tokens, int $i) use ($old): bool {
            if (!self::isName($tokens[$i], $old) || $i === 0) return false;
            $before = strtoupper($tokens[$i - 1][1]);
            return in_array($before, ['TABLE', 'ON', 'REFERENCES'], true)
                || ($before === 'EXISTS' && $i > 1);
        }, $new);
    }

    // Column definitions of a CREATE TABLE text: [name, start, end] of each top-level item.
    private function columnSpans(string $sql): array {
        $tokens = $this->tokens($sql);
        $open = null;
        foreach ($tokens as $i => $tok) if ($tok[1] === '(' && $tok[0] === 'op') {
            $open = $i;
            break;
        }
        if ($open === null) throw new SqlError('Unsupported table definition');
        $spans = [];
        $depth = 0;
        $start = null;
        $first = null;
        $count = count($tokens);
        for ($i = $open + 1; $i < $count; $i++) {
            $tok = $tokens[$i];
            if ($tok[0] === 'op' && $tok[1] === '(') $depth++;
            if ($tok[0] === 'op' && $tok[1] === ')') {
                if ($depth === 0) {
                    if ($start !== null) $spans[] = [strtolower($first[1]), $start, $tokens[$i - 1][3]];
                    return [$spans, $tok[2]];
                }
                $depth--;
            }
            if ($depth === 0 && $tok[0] === 'op' && $tok[1] === ',') {
                $spans[] = [strtolower($first[1]), $start, $tokens[$i - 1][3], $tok[2], $tok[3]];
                $start = null;
                continue;
            }
            if ($start === null) {
                $start = $tok[2];
                $first = $tok;
            }
        }
        throw new SqlError('Unsupported table definition');
    }

    // ---- ALTER TABLE ------------------------------------------------------------------------

    private function alterRename(Transaction $t, array $s): Result {
        $old = $s['table'];
        $new = $s['to'];
        $label = $s['label'];
        $schema = $this->schema($t, $old);
        if (str_starts_with($new, 'sqlite_')) throw new SqlError('Reserved table name');
        if ($old === $new) throw new SqlError('There is already another table or index with this name: ' . $new);
        if ($t->get(self::schemaKey($new)) !== null || $t->get(self::indexName($new)) !== null)
            throw new SqlError('There is already another table or index with this name: ' . $new);
        $this->protectRename($t, $old, $new);
        $this->renameInViews($t, $old, $label);
        // Other tables that reference this one follow the new name.
        foreach ($this->foreignSchemas($t) as $child) {
            $changed = false;
            foreach ($child['foreign'] as &$fk) if ($fk['table'] === $old) {
                $fk['table'] = $new;
                $fk['label'] = $label;
                $changed = true;
            }
            unset($fk);
            if (!$changed || $child['table'] === $old) continue;
            if (isset($child['sql'])) $child['sql'] = $this->renameTableSql($child['sql'], $old, $label);
            $t->put(self::schemaKey($child['table']), Codec::encode($child));
        }
        foreach ($schema['foreign'] ?? [] as $i => $fk) if ($fk['table'] === $old) {
            $schema['foreign'][$i]['table'] = $new;
            $schema['foreign'][$i]['label'] = $label;
        }
        if (isset($schema['sql'])) $schema['sql'] = $this->renameTableSql($schema['sql'], $old, $label);
        $schema['table'] = $new;
        $schema['label'] = $label;
        foreach ($schema['indexes'] ?? [] as $i => $idx) {
            if ($idx['auto']) {
                $number = preg_replace('/\A.*_/', '', $idx['name']);
                $schema['indexes'][$i]['name'] = 'sqlite_autoindex_' . $new . '_' . $number;
                $schema['indexes'][$i]['label'] = 'sqlite_autoindex_' . $label . '_' . $number;
            } else {
                $t->put(self::indexName($idx['name']), $new);
                if (isset($idx['sql'])) $schema['indexes'][$i]['sql'] = $this->renameTableSql($idx['sql'], $old, $label);
            }
        }
        unset($schema['planner_stats']);
        $t->delete(self::schemaKey($old));
        $t->put(self::schemaKey($new), Codec::encode($schema));
        return new Result();
    }

    private function protectRename(Transaction $t, string $old, string $new): void {
        foreach ($this->virtual as $name => $unused) if ($name === $new) throw new SqlError('Name is in use');
    }

    private function mapColumnNames(array $x, string $from, string $to): array {
        if ($x[0] === 'col' && $x[1] === $from) return ['col', $to];
        if ($x[0] === 'qualified' && $x[2] === $from) return ['qualified', $x[1], $to];
        return $this->advChildren($x, fn ($y) => $this->mapColumnNames($y, $from, $to));
    }

    private function columnPosition(array $schema, string $name): int {
        $at = array_search($name, array_column($schema['cols'], 'name'), true);
        if ($at === false) throw new SqlError('No such column: ' . $name);
        return $at;
    }

    private function alterRenameColumn(Transaction $t, array $s): Result {
        $schema = $this->schema($t, $s['table']);
        $from = $s['from'];
        $to = $s['to'];
        $at = $this->columnPosition($schema, $from);
        $this->checkViewsBeforeColumnRename($t, $s['table']);
        if ($from !== $to && in_array($to, array_column($schema['cols'], 'name'), true))
            throw new SqlError('Duplicate column name: ' . $to);
        if (in_array($to, ['rowid', '_rowid_', 'oid', 'primary', 'unique', 'constraint', 'foreign', 'check', 'true', 'false', 'null'], true))
            throw new SqlError('Unsupported column name: ' . $to);
        $rename = fn (string $n): string => $n === $from ? $to : $n;
        $schema['cols'][$at]['name'] = $to;
        $schema['cols'][$at]['label'] = $s['label'];
        if ($schema['pk'] === $from) $schema['pk'] = $to;
        if (isset($schema['primaryKey'])) $schema['primaryKey'] = array_map($rename, $schema['primaryKey']);
        foreach ($schema['indexes'] ?? [] as $i => $idx) {
            $schema['indexes'][$i]['cols'] = array_map($rename, $idx['cols']);
            if (!$idx['auto'] && isset($idx['sql']))
                $schema['indexes'][$i]['sql'] = $this->renameTokens(
                    $idx['sql'],
                    fn (array $tokens, int $k): bool => self::isName($tokens[$k], $from) && $this->afterOn($tokens, $k),
                    $s['label'],
                    false
                );
        }
        $schema['checks'] = array_map(fn ($c) => $this->mapColumnNames($c, $from, $to), $schema['checks'] ?? []);
        foreach ($schema['checkText'] ?? [] as $i => $text)
            $schema['checkText'][$i] = $this->renameTokens(
                $text,
                fn (array $tokens, int $k): bool => self::isName($tokens[$k], $from),
                $s['label'],
                false
            );
        foreach ($schema['cols'] as $i => $c)
            $schema['cols'][$i]['checks'] = array_map(fn ($x) => $this->mapColumnNames($x, $from, $to), $c['checks'] ?? []);
        foreach ($schema['foreign'] ?? [] as $i => $fk) {
            if ($fk['column'] === $from) $schema['foreign'][$i]['column'] = $to;
            if ($fk['table'] === $schema['table'] && $fk['parent'] === $from) {
                $schema['foreign'][$i]['parent'] = $to;
                $schema['foreign'][$i]['parentLabel'] = $s['label'];
            }
        }
        if (isset($schema['sql'])) {
            $skip = $this->referenceTokens($this->tokens($schema['sql']), $schema['table']);
            $schema['sql'] = $this->renameTokens(
                $schema['sql'],
                fn (array $tokens, int $k): bool => self::isName($tokens[$k], $from)
                    && !isset($skip[$k])
                    && !($k > 0 && $tokens[$k - 1][1] === '.')
                    && $k > 3,
                $s['label'],
                false
            );
        }
        // Foreign keys of other tables that point at this column.
        foreach ($this->foreignSchemas($t) as $child) {
            if ($child['table'] === $schema['table']) continue;
            $changed = false;
            foreach ($child['foreign'] as $i => $fk)
                if ($fk['table'] === $schema['table'] && $fk['parent'] === $from) {
                    $child['foreign'][$i]['parent'] = $to;
                    $child['foreign'][$i]['parentLabel'] = $s['label'];
                    $changed = true;
                }
            if (!$changed) continue;
            if (isset($child['sql']))
                $child['sql'] = $this->renameTokens(
                    $child['sql'],
                    fn (array $tokens, int $k): bool => self::isName($tokens[$k], $from)
                        && $k >= 3
                        && $tokens[$k - 1][1] === '('
                        && self::isName($tokens[$k - 2], $schema['table'])
                        && strtoupper($tokens[$k - 3][1]) === 'REFERENCES',
                    $s['label'],
                    false
                );
            $t->put(self::schemaKey($child['table']), Codec::encode($child));
        }
        unset($schema['planner_stats']);
        $t->put(self::schemaKey($schema['table']), Codec::encode($schema));
        return new Result();
    }

    // Token positions after REFERENCES that name another table or one of its columns.
    // The column list of a reference to this very table is not skipped: it follows a rename.
    private function referenceTokens(array $tokens, string $self): array {
        $skip = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if ($tokens[$i][0] !== 'word' || strtoupper($tokens[$i][1]) !== 'REFERENCES' || !isset($tokens[$i + 1])) continue;
            $skip[$i + 1] = true;
            if (self::isName($tokens[$i + 1], $self)) continue;
            if (($tokens[$i + 2][1] ?? '') !== '(') continue;
            for ($k = $i + 3; $k < $count && $tokens[$k][1] !== ')'; $k++) $skip[$k] = true;
        }
        return $skip;
    }

    private function afterOn(array $tokens, int $k): bool {
        for ($i = 0; $i < $k; $i++) if (strtoupper($tokens[$i][1]) === 'ON' && $tokens[$i][0] === 'word') return true;
        return false;
    }

    private function mentions(array $x, string $column): bool {
        if (($x[0] === 'col' && $x[1] === $column) || ($x[0] === 'qualified' && $x[2] === $column)) return true;
        $hit = false;
        $this->advChildren($x, function ($y) use (&$hit, $column) {
            $hit = $hit || $this->mentions($y, $column);
            return $y;
        });
        return $hit;
    }

    private function alterDrop(Transaction $t, array $s): Result {
        $schema = $this->schema($t, $s['table']);
        $name = $s['column'];
        $at = $this->columnPosition($schema, $name);
        $why = null;
        if (count($schema['cols']) === 1) $why = 'no other columns exist';
        elseif ($schema['pk'] === $name || in_array($name, $schema['primaryKey'] ?? [], true)) $why = 'PRIMARY KEY';
        elseif ($schema['cols'][$at]['unique'] ?? false) $why = 'UNIQUE';
        foreach ($schema['indexes'] ?? [] as $idx) if (in_array($name, $idx['cols'], true)) $why ??= $idx['auto'] ? 'UNIQUE' : 'indexed';
        foreach ($schema['checks'] ?? [] as $check) if ($this->mentions($check, $name)) $why ??= 'used in a CHECK constraint';
        foreach ($schema['cols'] as $c) foreach ($c['checks'] ?? [] as $check)
            if ($this->mentions($check, $name)) $why ??= 'used in a CHECK constraint';
        foreach ($this->foreignSchemas($t) as $child)
            foreach ($child['foreign'] as $fk)
                if ($fk['table'] === $schema['table'] && $fk['parent'] === $name) $why ??= 'referenced by a FOREIGN KEY';
        if ($why !== null) throw new SqlError('Cannot drop column "' . $name . '": ' . $why);
        // Rows are positional: rewrite them without the column.
        foreach ($this->rawRows($t, $schema) as $id => $raw) {
            $values = Values::decodeRow($raw);
            array_splice($values, $at, 1);
            $t->put(self::rowKey($schema, $id), Values::encodeRow($values));
        }
        if (isset($schema['sql'])) {
            [$spans] = $this->columnSpans($schema['sql']);
            foreach ($spans as $k => $span) {
                if ($span[0] !== $name && $span[0] !== self::unquoted($schema['cols'][$at]['label'] ?? $name)) continue;
                $text = $schema['sql'];
                if (isset($span[3])) $text = substr($text, 0, $span[1]) . substr($text, $spans[$k + 1][1]);
                elseif ($k > 0) $text = substr($text, 0, $spans[$k - 1][2]) . substr($text, $span[2]);
                $schema['sql'] = $text;
                break;
            }
        }
        // A foreign key owned by the dropped column goes with it.
        $schema['foreign'] = array_values(array_filter($schema['foreign'] ?? [], fn ($fk) => $fk['column'] !== $name));
        $schema['cols'][$at]['foreign'] = [];
        array_splice($schema['cols'], $at, 1);
        unset($schema['planner_stats']);
        $t->put(self::schemaKey($schema['table']), Codec::encode($schema));
        return new Result();
    }

    private static function unquoted(string $name): string {
        return strtolower($name);
    }

    // ADD COLUMN also extends the stored CREATE TABLE text.
    private function appendColumnSql(array $schema, string $text): string {
        if (!isset($schema['sql'])) return '';
        [$spans, $close] = $this->columnSpans($schema['sql']);
        $end = $close;
        $isColumn = fn (array $span): bool => !in_array($span[0], ['constraint', 'primary', 'unique', 'check', 'foreign'], true);
        $last = null;
        foreach ($spans as $span) if ($isColumn($span)) $last = $span;
        if ($last !== null) $end = $last[2];
        return substr($schema['sql'], 0, $end) . ', ' . $text . substr($schema['sql'], $end);
    }

    // ---- CREATE TABLE AS SELECT -------------------------------------------------------------

    // The column list of the CREATE TABLE text of a CREATE TABLE AS SELECT. SQLite (createTableStmt) breaks it
    // over several lines once the quoted names add up to 50 characters.
    private function ctasColumns(string $table, array $labels, array $defs): string {
        $ident = static fn (string $n): int => strlen($n) + substr_count($n, '"') + 2;
        $n = $ident($table);
        foreach ($labels as $label) $n += $ident($label) + 5;
        return $n < 50 ? '(' . implode(',', $defs) . ')' : "(\n  " . implode(",\n  ", $defs) . "\n)";
    }

    private function createAs(Transaction $t, array $s, array $p): Result {
        $name = $s['table'];
        if (str_starts_with($name, 'sqlite_')) throw new SqlError('Reserved table name');
        if (
            $t->get(self::schemaKey($name)) !== null || $t->get(self::indexName($name)) !== null
                || $t->get(self::viewKey($name)) !== null
        ) {
            if ($s['if']) return new Result();
            throw new SqlError('Table already exists: ' . $name);
        }
        $r = $this->runSelect($t, $s['query'], $p);
        $cols = [];
        $defs = [];
        $used = [];
        foreach ($r->columns as $i => $column) {
            // Repeated names get :1, :2 ... like SQLite.
            $base = $column;
            for ($k = 1; isset($used[strtolower($column)]); $k++) $column = $base . ':' . $k;
            $used[strtolower($column)] = true;
            $n = strtolower($column);
            $aff = $r->affinities[$i] ?? (($r->declaredTypes[$i] ?? null) === null ? null : Values::affinity($r->declaredTypes[$i]));
            $type = match ($aff) {
                'INTEGER' => 'INT',
                'TEXT' => 'TEXT',
                'REAL' => 'REAL',
                'NUMERIC' => 'NUM',
                default => ''
            };
            $cols[] = [
                'name' => $n,
                'label' => $column,
                'type' => $type,
                'typeText' => $type,
                'pk' => false,
                'autoincrement' => false,
                'notnull' => false,
                'unique' => false,
                'primary' => false,
                'default' => ['lit', null],
                'defaultText' => null,
                'checks' => [],
                'foreign' => [],
                'collate' => null
            ];
            $quoted = preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/D', $column) === 1 ? $column : self::quoteName($column);
            $defs[] = $quoted . ($type === '' ? '' : ' ' . $type);
        }
        if (!$cols) throw new SqlError('Table must have at least one column');
        $create = [
            'op' => 'create',
            'table' => $name,
            'label' => $s['label'],
            'cols' => $cols,
            'if' => false,
            'checks' => [],
            'foreign' => [],
            'uniques' => [],
            'primaryKey' => null,
            'ctas' => true,
            'text' => ($s['text'] ?? $name) . $this->ctasColumns($name, array_column($cols, 'label'), $defs)
        ];
        $this->create($t, $create, $p);
        $schema = $this->schema($t, $name);
        $names = array_column($cols, 'name');
        $rows = array_map(fn ($row) => array_map(fn ($v) => ['resolved', $v, null], $row), $r->rows);
        $insert = ['op' => 'insert', 'table' => $name, 'cols' => null, 'rows' => $rows, 'query' => null, 'replace' => false, 'upsert' => null];
        if ($rows) {
            $e = $this->evaluator($p, $schema, $name);
            $this->insert($t, $insert, $p, $schema, $e, $this->affinities($schema));
        }
        return new Result(affected: count($r->rows));
    }
}
