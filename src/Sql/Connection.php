<?php

declare(strict_types=1);

namespace GrugletDB\Sql;

// The SQL connection: runs statements (DDL, DML, SELECT, transactions) over a Database transaction. The traits in this directory hold the parts (queries, constraints, views, catalog, joins).
require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/Dialect.php';
require_once __DIR__ . '/StatementIR.php';
require_once __DIR__ . '/Evaluator.php';
require_once __DIR__ . '/AdvancedSelect.php';
require_once __DIR__ . '/Constraints.php';
require_once __DIR__ . '/PlannerStatistics.php';
require_once __DIR__ . '/Queries.php';
require_once __DIR__ . '/Catalog.php';
require_once __DIR__ . '/Views.php';
require_once __DIR__ . '/SequenceTable.php';
require_once __DIR__ . '/TopN.php';
require_once __DIR__ . '/OrderedKey.php';

use GrugletDB\{Database, Transaction, Codec, Conflict, StorageError};

final class Result {
    private int $position = 0;

    public function __construct(
        public readonly array $columns = [],
        public readonly array $rows = [],
        public readonly int $affected = 0,
        public readonly string $plan = '',
        public readonly array $declaredTypes = [],
        public readonly array $collations = [],
        public readonly array $affinities = [],
        // Output columns whose collating sequence was decided by a column or a COLLATE (BINARY included).
        public readonly array $collated = []
    ) {}

    public function fetch(): array | false {
        return $this->rows[$this->position++] ?? false;
    }

    public function fetchAssoc(): array | false {
        $r = $this->fetch();
        return $r === false ? false : array_combine($this->columns, $r);
    }

    public function fetchAll(): array {
        return $this->rows;
    }
}

final class Statement {
    private StatementIR $ir;

    public function __construct(private Connection $db, string $sql) {
        $this->ir = StatementIR::fromAst($db->compile($sql));
    }

    public function execute(array $params = []): Result {
        return $this->db->executeAst($this->ir->executionAst(), $params);
    }

    public function operation(): string {
        return $this->ir->operation();
    }
}

final class Connection {
    use AdvancedSelect, Constraints, PlannerStatistics, Queries, Catalog, Views, SequenceTable;
    private bool $savepointRoot = false;
    private ?Transaction $tx = null;
    private int $lastId = 0;
    private int $changes = 0;
    private int $totalChanges = 0;
    private array $statementCache = [];

    // Common table expressions of the running statement, as in-memory table schemas.
    private array $virtual = [];
    private const AUTOCOMMIT_RETRIES = 50;
    private const INDEX_PROBES = 1000;   // lookups one IN or OR may expand to
    private const UNION_ROWS = 100000;   // rowids collected from them before the table is scanned instead
    private const SAMPLES = [32, 256, 4096]; // keys counted in turn to tell the lookups of a WHERE apart
    private const CHEAP_LOOKUP = 32;         // a first choice this cheap (8 index entries) is simply taken

    private readonly SqlDialect $dialect;

    public function __construct(private Database $storage, ?SqlDialect $dialect = null) {
        $this->dialect = $dialect ?? new SQLiteDialect();
        if (PHP_INT_SIZE !== 8) throw new SqlError('64-bit PHP required');
    }

    public function __destruct() {
        if ($this->tx !== null) $this->tx->rollback();
    }

    public function dialectName(): string {
        return $this->dialect->name();
    }

    /** Internal frontend boundary; the dialect is trusted application code. */
    public function compile(string $sql): array {
        if (strlen($sql) > 1048576 || str_contains($sql, "\0")) throw new SqlError('Invalid SQL length or NUL');
        return $this->dialect->compile($sql);
    }

    public function prepare(string $sql): Statement {
        return new Statement($this, $sql);
    }

    public function execute(string $sql, array $params = []): Result {
        // Bounded per-connection parsed statement cache; explicit prepare bypasses it.
        if (strlen($sql) > 4096) return $this->prepare($sql)->execute($params);
        if (!isset($this->statementCache[$sql])) {
            if (count($this->statementCache) >= 64) array_shift($this->statementCache);
            $this->statementCache[$sql] = $this->prepare($sql);
        }
        return $this->statementCache[$sql]->execute($params);
    }

    public function query(string $sql, array $params = []): Result {
        return $this->execute($sql, $params);
    }

    public function lastInsertRowId(): int {
        return $this->lastId;
    }

    public function changes(): int {
        return $this->changes;
    }

    // True means found in visible history; false may not rule out an in-flight remote request.
    public function committed(string $transactionId): ?bool {
        return $this->storage->committed($transactionId);
    }

    public function metrics(): array {
        require_once __DIR__ . '/../Operations.php';
        return \GrugletDB\Operations::metrics($this->storage);
    }

    public function prometheusMetrics(): string {
        require_once __DIR__ . '/../Operations.php';
        return \GrugletDB\Operations::prometheus($this->storage);
    }

    /**
     * Run $work($connection) in one transaction and commit it, starting again from
     * a fresh snapshot when a concurrent commit wins. $work may therefore run more
     * than once: keep external side effects out of it. UnknownCommit is never
     * retried, because the first attempt may already have been applied.
     */
    public function transaction(callable $work, int $maxRetries = 50): mixed {
        if ($this->tx !== null) throw new SqlError('Transaction already active');
        if ($maxRetries < 0) throw new \InvalidArgumentException('maxRetries');
        for ($attempt = 0;; $attempt++) {
            $last = $this->lastId;
            $changes = $this->changes;
            $this->beginTransaction();
            $own = $this->tx;
            try {
                $result = $work($this);
                if ($this->tx !== $own) throw new SqlError('The transaction() callback must not end the transaction');
                $this->commit();
                return $result;
            } catch (\Throwable $e) {
                if ($this->tx !== null) $this->rollBack();
                $this->lastId = $last;
                $this->changes = $changes;
                if (!$e instanceof Conflict || $attempt >= $maxRetries) throw $e;
                self::backoff($attempt);
            }
        }
    }

    // Randomised exponential pause, at most 20 ms, so that competing writers spread out.
    private static function backoff(int $attempt): void {
        usleep(random_int(50, min(20000, 100 << min($attempt, 8))));
    }

    public function inTransaction(): bool {
        return $this->tx !== null;
    }

    public function beginTransaction(): void {
        if ($this->tx !== null) throw new SqlError('Transaction already active');
        $this->tx = $this->storage->begin();
    }

    public function commit(): void {
        if ($this->tx === null) throw new SqlError('No active transaction');
        $tx = $this->tx;
        $this->tx = null;
        $this->savepointRoot = false;
        $tx->commit();
    }

    public function rollBack(): void {
        if ($this->tx === null) throw new SqlError('No active transaction');
        $tx = $this->tx;
        $this->tx = null;
        $this->savepointRoot = false;
        $tx->rollback();
    }

    // Schema introspection shares the current transaction snapshot (including uncommitted DDL).
    // Never expose internal storage identifiers through the public catalog API.
    public function tableNames(): array {
        $own = $this->tx === null;
        $t = $this->tx ?? $this->storage->begin();
        try {
            $names = [];
            foreach ($t->range('sql:s:', 'sql:s;') as $raw) {
                $names[] = self::shown(Codec::decode($raw), 'table');
            }
            sort($names, SORT_STRING);
            return $names;
        } finally {
            if ($own) $t->rollback();
        }
    }

    // Tables, views, indexes and references are matched by their lower case name and shown as they were
    // written. Catalogs stored by earlier builds have no label and show the lower case name.
    private static function shown(array $entry, string $key): string {
        return $entry[$key === 'parent' ? 'parentLabel' : 'label'] ?? $entry[$key];
    }

    // table.column as declared, the way SQLite names it in a constraint violation.
    private static function qualified(array $schema, string $column): string {
        foreach ($schema['cols'] as $c) if ($c['name'] === $column) {
            $column = self::shown($c, 'name');
            break;
        }
        return ($schema['label'] ?? $schema['table']) . '.' . $column;
    }

    public function tableMetadata(string $name): array {
        $own = $this->tx === null;
        $t = $this->tx ?? $this->storage->begin();
        try {
            $s = $this->schema($t, strtolower($name));
            $columns = [];
            $indexes = [];
            foreach ($s['cols'] as $c) {
                $c['default'] = Values::untag($c['default']);
                $columns[] = $c;
            }
            foreach ($s['indexes'] ?? [] as $i)
                $indexes[] = ['name' => self::shown($i, 'name'), 'columns' => $i['cols'], 'unique' => $i['unique']];
            return [
                'name' => self::shown($s, 'table'),
                'primaryKey' => $s['pk'],
                'primaryKeyColumns' => $s['primaryKey'] ?? ($s['pk'] === null ? [] : [$s['pk']]),
                'columns' => $columns,
                'indexes' => $indexes,
                'checks' => $s['checks'] ?? [],
                'foreignKeys' => array_map(fn ($f) => ['table' => self::shown($f, 'table')] + $f, $s['foreign'] ?? []),
                'autoincrement' => $s['autoincrement'] ?? false
            ];
        } finally {
            if ($own) $t->rollback();
        }
    }

    private function bind(array $s, array $params): array {
        $out = [];
        $list = array_is_list($params);
        foreach ($params as $key => $v) {
            if (is_int($key)) $i = $list ? $key + 1 : $key;
            else {
                $i = $s['named'][$key] ?? null;
                if ($i === null) {
                    $matches = [];
                    foreach ($s['named'] as $name => $slot) if (substr($name, 1) === $key) $matches[] = $slot;
                    if (count($matches) === 1) $i = $matches[0];
                }
                if ($i === null) throw new SqlError('Unknown bind parameter: ' . $key);
            }
            if ($i < 1 || $i > $s['slots'] || isset($out[$i]) || array_key_exists($i, $out))
                throw new SqlError('Invalid or duplicate bind parameter: ' . $i);
            $out[$i] = SemanticProfile::normalize($v);
        }
        foreach ($s['used'] as $i) if (!array_key_exists($i, $out)) throw new SqlError('Missing bind parameter: ' . $i);
        return $out;
    }

    // Internal entry point for prepared statements. AST is produced by Parser.
    public function executeAst(array $s, array $params): Result {
        $p = $this->bind($s, $params);
        $op = $s['op'];
        if ($op === 'begin') {
            $this->beginTransaction();
            return new Result();
        }
        if ($op === 'commit') {
            $this->commit();
            return new Result();
        }
        if ($op === 'rollback') {
            $this->rollBack();
            return new Result();
        }
        if ($op === 'savepoint') {
            if ($this->tx === null) {
                $this->beginTransaction();
                $this->savepointRoot = true;
            }
            $this->tx->savepoint($s['name']);
            return new Result();
        }
        if ($op === 'rollback_to' || $op === 'release') {
            if ($this->tx === null) throw new SqlError('No active transaction');
            try {
                if ($op === 'rollback_to') $this->tx->rollbackTo($s['name']);
                else $this->tx->releaseSavepoint($s['name']);
            } catch (\LogicException $ex) {
                throw new SqlError($ex->getMessage(), 0, $ex);
            }
            if ($op === 'release' && $this->savepointRoot && $this->tx->savepointCount() === 0) $this->commit();
            return new Result();
        }
        if (isset($s['asof'])) return $this->timeTravel($s, $p);
        if ($this->tx !== null) return $this->statement($this->tx, $s, $p, false);
        // A single autocommit statement that loses a race has had no visible effect,
        // so it is simply executed again on the newer snapshot.
        for ($attempt = 0;; $attempt++) {
            try {
                return $this->statement($this->storage->begin(), $s, $p, true);
            } catch (Conflict $e) {
                if ($attempt >= self::AUTOCOMMIT_RETRIES) throw $e;
                self::backoff($attempt);
            }
        }
    }

    // A statement with FOR SYSTEM_TIME AS OF reads one past snapshot on a transaction of its own: no writer lock,
    // and pending writes of an open transaction are neither seen nor touched. The lease keeps garbage collection
    // away from the blocks of that snapshot from resolving it until the statement ends.
    private function timeTravel(array $s, array $p): Result {
        $clauses = $s['asof'];
        unset($s['asof']);
        $lease = $this->storage->protect();
        try {
            try {
                $snapshots = [];
                foreach ($clauses as $c) $snapshots[$this->storage->resolveSnapshot($c['kind'], $c['value'])] = true;
                if (count($snapshots) > 1)
                    throw new SqlError('FOR SYSTEM_TIME AS OF clauses must resolve to the same snapshot');
                $t = new Transaction($this->storage, array_key_first($snapshots));
            } catch (StorageError $e) {
                throw new SqlError(str_starts_with($e->getMessage(), 'Missing object') ? Database::HISTORY_COLLECTED : $e->getMessage(), 0, $e);
            }
            try {
                return $this->statement($t, $s, $p, true);
            } catch (StorageError $e) {
                if (!str_starts_with($e->getMessage(), 'Missing object')) throw $e;
                throw new SqlError(Database::HISTORY_COLLECTED, 0, $e);
            }
        } finally {
            $lease?->release();
        }
    }

    private function statement(Transaction $t, array $s, array $p, bool $own): Result {
        $op = $s['op'];
        $last = $this->lastId;
        $changes = $this->changes;
        try {
            $r = $t->atomicStatement(fn () => $this->withHooks($t, $p, fn () => $this->run($t, $s, $p), $op === 'select'));
        } catch (\Throwable $e) {
            if ($own) $t->rollback();
            if ($e instanceof SqlError && in_array($op, ['insert', 'update', 'delete'], true)
                    && str_contains($e->getMessage(), 'constraint failed')) {
                // As in SQLite: a write stopped by a constraint changed no rows, and the rowid of the last row
                // it had inserted stays visible although the statement is undone. The exception is a foreign
                // key broken by a single-row INSERT, which SQLite rejects before the row is written.
                $this->changes = 0;
                if ($op === 'insert' && $s['query'] === null && count($s['rows']) === 1
                        && str_starts_with($e->getMessage(), 'FOREIGN KEY'))
                    $this->lastId = $last;
            } else {
                $this->lastId = $last;
                $this->changes = $changes;
            }
            throw $e;
        }
        if ($own) {
            try {
                if (in_array($op, ['select', 'explain'], true)) $t->rollback(); else $t->commit();
            } catch (\Throwable $e) {
                $this->lastId = $last;
                $this->changes = $changes;
                throw $e;
            }
        }
        if (in_array($op, ['insert', 'update', 'delete'], true)) {
            $this->changes = $r->affected;
            $this->totalChanges += $r->affected;
        }
        return $r;
    }

    private static function schemaKey(string $table): string {
        return 'sql:s:' . bin2hex($table);
    }

    private static function prefix(array $schema): string {
        return 'sql:r:' . $schema['id'] . ':';
    }

    private static function rowKey(array $schema, int $id): string {
        return self::prefix($schema) . sprintf('%016x', $id ^ PHP_INT_MIN);
    }

    private static function rowId(string $key): int {
        return unpack('J', hex2bin(substr($key, -16)))[1] ^ PHP_INT_MIN;
    }

    private function schema(Transaction $t, string $name): array {
        if (isset($this->virtual[$name])) return $this->virtual[$name];
        $raw = $t->get(self::schemaKey($name));
        if ($raw === null) throw new SqlError('No such table: ' . $name);
        // Decoded schemas are values, so the same JSON text can share one decoded array.
        if (isset($this->schemaCache[$raw])) return $this->schemaCache[$raw];
        if (count($this->schemaCache) >= 64) $this->schemaCache = [];
        return $this->schemaCache[$raw] = Codec::decode($raw);
    }

    private array $schemaCache = [];

    private function affinities(?array $schema): array {
        if ($schema === null) return [];
        $a = [];
        foreach ($schema['cols'] as $c) $a[$c['name']] = $c['aff'];
        if (!isset($schema['virtual'])) foreach (['rowid', '_rowid_', 'oid'] as $n) $a[$n] = 'INTEGER';
        return $a;
    }

    // Column => collating sequence, for the columns that do not use BINARY. The rowid and its alias (an
    // INTEGER PRIMARY KEY) map to false: SQLite does not see a collating sequence there at all, so the
    // other operand of a comparison, or the other branch of a compound select, may supply one.
    private function collations(?array $schema): array {
        $c = [];
        foreach ($schema['cols'] ?? [] as $col) if (($col['collate'] ?? null) !== null) $c[$col['name']] = Values::collation($col['collate']);
        $c = array_filter($c);
        foreach ($schema['cols'] ?? [] as $col) if ($col['pk'] ?? false) $c[$col['name']] = false;
        if ($schema !== null && !isset($schema['virtual'])) foreach (['rowid', '_rowid_', 'oid'] as $n) $c[$n] ??= false;
        return $c;
    }

    private function evaluator(array $p, ?array $schema, ?string $table): Evaluator {
        return new Evaluator($p, $this->affinities($schema), $table, false, $this->collations($schema));
    }

    private function create(Transaction $t, array $s, array $p): Result {
        $name = $s['table'];
        if (str_starts_with($name, 'sqlite_')) throw new SqlError('Reserved table name');
        $key = self::schemaKey($name);
        if ($t->get(self::indexName($name)) !== null) throw new SqlError('Name already used by index');
        if ($t->get(self::viewKey($name)) !== null) {
            if ($s['if']) return new Result();
            throw new SqlError('View already exists: ' . $name);
        }
        if ($t->get($key) !== null) {
            if ($s['if']) return new Result();
            throw new SqlError('Table already exists: ' . $name);
        }
        $cols = [];
        $pk = null;
        $primary = false;
        $seen = [];
        $e = new Evaluator($p);
        if (count($s['cols']) > 2000) throw new SqlError('Column limit exceeded');
        foreach ($s['cols'] as $c) {
            $n = $c['name'];
            if (
                isset($seen[$n])
                    || in_array(
                        $n,
                        ['rowid', '_rowid_', 'oid']
                            // CREATE TABLE AS names columns after the select list, whatever it says.
                            + (($s['ctas'] ?? false) ? [] : ['primary', 'unique', 'constraint', 'foreign', 'check', 'true', 'false', 'null']),
                        true
                    )
            )
                throw new SqlError('Duplicate or unsupported column name: ' . $n);
            $seen[$n] = true;
            if ($c['pk'] || $c['primary']) {
                if ($primary) throw new SqlError('Multiple primary keys');
                $primary = true;
                if ($c['pk']) $pk = $n;
            }
            $c = $this->prepareDefault($c, $e);
            $c['aff'] = SemanticProfile::affinity($c['type']);
            $c['collate'] = Values::collation($c['collate'] ?? null);
            if ($s['strict'] ?? false) $this->strictColumn($s['label'], $c);
            $cols[] = $c;
        }
        $schema = [
            'id' => bin2hex(random_bytes(16)),
            'table' => $name,
            'label' => $s['label'],
            'pk' => $pk,
            'cols' => $cols,
            'indexes' => [],
            'autoincrement' => in_array(true, array_column($cols, 'autoincrement'), true),
            'sql' => 'CREATE TABLE ' . $s['text'],
            'seq' => $this->nextSequence($t)
        ];
        // sqlite_sequence appears with the first AUTOINCREMENT table and stays for good.
        if ($schema['autoincrement'] && $t->get('sql:g') === null) $t->put('sql:g', (string) $schema['seq']);
        $sets = [];
        foreach ($cols as $c) {
            if (($c['unique'] || $c['primary']) && !$c['pk']) $sets[] = [$c['name']];
            if ($c['primary']) $schema['primaryKey'] = [$c['name']];
        }
        if ($s['primaryKey'] !== null) $schema['primaryKey'] = $s['primaryKey'];
        $indexed = [];
        foreach (array_merge($sets, $s['uniques']) as $set) {
            foreach ($set as $n) if (!isset($seen[$n])) throw new SqlError('Unknown column in table constraint: ' . $n);
            $sorted = $set;
            sort($sorted, SORT_STRING);
            if (count(array_unique($sorted)) !== count($sorted)) throw new SqlError('Duplicate column in constraint');
            // Equivalent constraints share one index, as in SQLite.
            if (isset($indexed[implode("\0", $sorted)])) continue;
            $indexed[implode("\0", $sorted)] = true;
            $byName = array_column($cols, 'collate', 'name');
            $schema['indexes'][] = [
                'id' => bin2hex(random_bytes(16)),
                'name' => 'sqlite_autoindex_' . $name . '_' . (count($schema['indexes']) + 1),
                'label' => 'sqlite_autoindex_' . $s['label'] . '_' . (count($schema['indexes']) + 1),
                'cols' => $set,
                'coll' => array_map(fn ($n) => $byName[$n] ?? null, $set),
                'unique' => true,
                'auto' => true
            ];
        }
        $schema = $this->addConstraints($t, $schema, $s);
        if ($s['strict'] ?? false) $schema['strict'] = true;
        $t->put($key, Codec::encode($schema));
        return new Result();
    }

    // A STRICT table accepts only these declared types; every value written must fit its column.
    private function strictColumn(string $label, array $c): void {
        if ($c['type'] === '') throw new SqlError('missing datatype for ' . $label . '.' . ($c['label'] ?? $c['name']));
        if (!in_array($c['type'], ['INT', 'INTEGER', 'REAL', 'TEXT', 'BLOB', 'ANY'], true))
            throw new SqlError('unknown datatype for ' . $label . '.' . ($c['label'] ?? $c['name']) . ': "' . ($c['typeText'] ?? $c['type']) . '"');
    }

    private function strictValue(string $label, array $c, mixed $v): mixed {
        if ($v === null || $c['type'] === 'ANY') return $v;
        $r = Values::apply($v, $c['aff']);
        $ok = match ($c['type']) {
            'INT', 'INTEGER' => is_int($r),
            'REAL' => is_float($r),
            'TEXT' => is_string($r),
            default => $r instanceof Blob
        };
        if (!$ok)
            throw new SqlError('cannot store ' . strtoupper(Values::type($v)) . ' value in ' . $c['type'] . ' column ' . $label . '.' . ($c['label'] ?? $c['name']));
        return $r;
    }

    private function alterAdd(Transaction $t, array $s, array $p): Result {
        $schema = $this->schema($t, $s['table']);
        $c = $s['column'];
        $n = $c['name'];
        if (
            count($schema['cols']) >= 2000
                || array_key_exists($n, $this->affinities($schema))
                || in_array($n, ['primary', 'unique', 'constraint', 'foreign', 'check', 'true', 'false', 'null'], true)
        )
            throw new SqlError('Duplicate or unsupported column');
        if ($c['pk'] || $c['primary'] || $c['unique'] || $c['autoincrement'] || $c['foreign'] || $c['checks'])
            throw new SqlError('ADD COLUMN supports literal defaults, COLLATE and NOT NULL only');
        $e = new Evaluator($p);
        $c = $this->prepareDefault($c, $e);
        if (isset($c['defaultExpr'])) throw new SqlError('Cannot add a column with a non-constant default');
        $c['aff'] = SemanticProfile::affinity($c['type']);
        $c['collate'] = Values::collation($c['collate'] ?? null);
        if ($schema['strict'] ?? false) $this->strictColumn($schema['label'] ?? $schema['table'], $c);
        $default = Values::apply(Values::untag($c['default']), $c['aff']);
        if ($c['notnull'] && $default === null) throw new SqlError('NOT NULL requires non-NULL default');
        // Keep the existing row format; rewrite atomically. Range dependencies
        // invalidate concurrent row insert/update and schema point read protects writers.
        foreach ($this->rawRows($t, $schema) as $id => $raw) {
            $values = Values::decodeRow($raw);
            $values[] = $default;
            $t->put(self::rowKey($schema, $id), Values::encodeRow($values));
        }
        if (isset($schema['sql'])) $schema['sql'] = $this->appendColumnSql($schema, $s['text']);
        $schema['cols'][] = $c;
        unset($schema['planner_stats']);
        $t->put(self::schemaKey($schema['table']), Codec::encode($schema));
        return new Result();
    }

    // A literal default is stored as a tagged value; any other constant expression, such as
    // CURRENT_TIMESTAMP or datetime('now'), is stored as an expression evaluated at INSERT time.
    private function prepareDefault(array $c, Evaluator $e): array {
        $e->validate($c['default']);
        if ($this->literalDefault($c['default'])) {
            $c['default'] = Values::tag($e->value($c['default']));
            return $c;
        }
        if (!$this->isConstant($c['default'])) throw new SqlError('Default value of column [' . $c['name'] . '] is not constant');
        $c['defaultExpr'] = $c['default'];
        $c['default'] = Values::tag(null);
        return $c;
    }

    private function defaultOf(array $c): mixed {
        if (isset($c['defaultExpr'])) return (new Evaluator([]))->value($c['defaultExpr']);
        return Values::untag($c['default']);
    }

    private function literalDefault(array $e): bool {
        return in_array($e[0], ['lit', 'literal', 'bool'], true)
            || ($e[0] === 'unary' && in_array($e[1], ['+', '-'], true) && $this->literalDefault($e[2]));
    }

    private function row(array $schema, int $id, string $raw): array {
        $values = Values::decodeRow($raw);
        if (count($values) !== count($schema['cols'])) throw new SqlError('Invalid stored row');
        $r = [];
        foreach ($schema['cols'] as $i => $c) $r[$c['name']] = $values[$i];
        if (!isset($schema['virtual'])) foreach (['rowid', '_rowid_', 'oid'] as $n) $r[$n] = $id;
        return $r;
    }

    private function rawRows(Transaction $t, array $schema): iterable {
        if (isset($schema['virtual'])) {
            yield from $schema['virtual'];
            return;
        }
        $pre = self::prefix($schema);
        foreach ($t->range($pre, self::prefixEnd($pre)) as $key => $raw) yield self::rowId($key) => $raw;
    }

    private static function prefixEnd(string $prefix): string {
        // All SQL prefixes end in ASCII ':'; exclusive successor is ';'.
        if (!str_ends_with($prefix, ':')) throw new \LogicException('Invalid SQL prefix');
        return substr($prefix, 0, -1) . ';';
    }

    private static function indexName(string $name): string {
        return 'sql:i:' . bin2hex($name);
    }

    private function indexPrefix(array $idx): string {
        return 'sql:o1:' . $idx['id'] . ':';
    }

    private function valueKey(mixed $v): string {
        // Hex preserves unsigned byte order; colon separates components for ANALYZE.
        return bin2hex(OrderedKey::value($v)) . ':';
    }

    private function tuple(array $idx, array $row): array {
        $key = '';
        $null = false;
        foreach ($idx['cols'] as $i => $name) {
            $v = $row[$name];
            $null = $null || $v === null;
            $key .= $this->valueKey(SemanticProfile::fold($v, $idx['coll'][$i] ?? null));
        }
        return [$key, $null];
    }

    private function changeIndex(Transaction $t, array $schema, array $idx, array $row, int $id, bool $insert): void {
        [$tuple, $null] = $this->tuple($idx, $row);
        $prefix = $this->indexPrefix($idx);
        $suffix = sprintf('%016x', $id ^ PHP_INT_MIN);
        $entry = $prefix . $tuple . $suffix;
        $guard = 'sql:u:' . $idx['id'] . ':' . $tuple;
        if (strlen($entry) > 1048576 || strlen($guard) > 1048576) throw new SqlError('Index key too large');
        if ($insert) {
            if ($idx['unique'] && !$null) {
                $old = $t->get($guard);
                if ($old !== null && $old !== $suffix)
                    throw new SqlError('UNIQUE constraint failed: '
                        . implode(', ', array_map(fn ($c) => self::qualified($schema, $c), $idx['cols'])));
                $t->put($guard, $suffix);
            }
            $t->put($entry, Values::encodeRow(array_map(fn ($c) => $row[$c], $idx['cols'])));
        } else {
            if ($idx['unique'] && !$null) $t->delete($guard);
            $t->delete($entry);
        }
    }

    private function indexRow(Transaction $t, array $schema, array $row, int $id, bool $insert): void {
        foreach ($schema['indexes'] ?? [] as $idx) $this->changeIndex($t, $schema, $idx, $row, $id, $insert);
    }

    private function createIndex(Transaction $t, array $s): Result {
        $name = $s['index'];
        if (str_starts_with($name, 'sqlite_')) throw new SqlError('Reserved index name');
        $key = self::indexName($name);
        if ($t->get($key) !== null) {
            if ($s['if']) return new Result();
            throw new SqlError('Index already exists');
        }
        if ($t->get(self::schemaKey($name)) !== null) throw new SqlError('Name already used by table');
        $schema = $this->schema($t, $s['table']);
        $cols = array_column($schema['cols'], 'name');
        foreach ($s['cols'] as $c) if (!in_array($c, $cols, true)) throw new SqlError('No such index column: ' . $c);
        $byName = array_column($schema['cols'], 'collate', 'name');
        $coll = [];
        foreach ($s['cols'] as $i => $c) $coll[] = Values::collation($s['collations'][$i] ?? null) ?? ($byName[$c] ?? null);
        $idx = [
            'id' => bin2hex(random_bytes(16)),
            'name' => $name,
            'label' => $s['label'],
            'cols' => $s['cols'],
            'coll' => $coll,
            'unique' => $s['unique'],
            'auto' => false,
            'sql' => 'CREATE ' . ($s['unique'] ? 'UNIQUE ' : '') . 'INDEX ' . $s['text'],
            'seq' => $this->nextSequence($t)
        ];
        foreach ($this->rawRows($t, $schema) as $id => $raw)
            $this->changeIndex($t, $schema, $idx, $this->row($schema, $id, $raw), $id, true);
        $schema['indexes'][] = $idx;
        unset($schema['planner_stats']);
        $t->put(self::schemaKey($s['table']), Codec::encode($schema));
        $t->put($key, $s['table']);
        return new Result();
    }

    private function dropIndex(Transaction $t, array $s): Result {
        $key = self::indexName($s['index']);
        $table = $t->get($key);
        if ($table === null) {
            if ($s['if']) return new Result();
            throw new SqlError('No such index');
        }
        $schema = $this->schema($t, $table);
        foreach ($schema['indexes'] ?? [] as $i => $idx)
            if ($idx['name'] === $s['index']) {
                if ($idx['unique'])
                    foreach ($this->foreignSchemas($t) as $child)
                        foreach ($child['foreign'] as $fk)
                            if (self::fkKey($fk) && $fk['table'] === $table && $idx['cols'] === [$fk['parent']])
                                throw new SqlError('Cannot drop index: referenced by a FOREIGN KEY');
                foreach ($this->rawRows($t, $schema) as $id => $raw)
                    $this->changeIndex($t, $schema, $idx, $this->row($schema, $id, $raw), $id, false);
                array_splice($schema['indexes'], $i, 1);
                unset($schema['planner_stats']);
                $t->put(self::schemaKey($table), Codec::encode($schema));
                $t->delete($key);
                return new Result();
            }
        throw new SqlError('Invalid index catalog');
    }

    private function terms(?array $where): array {
        if ($where === null) return [];
        if ($where[0] === 'binary' && $where[1] === 'AND')
            return array_merge($this->terms($where[2]), $this->terms($where[3]));
        return [$where];
    }

    // With a transaction, several possible lookups are told apart by counting what each would read.
    private function access(?array $where, Evaluator $e, array $schema, bool $costBased = false, ?Transaction $t = null): array {
        [$point, $id] = $this->pointKey($where, $e, $schema);
        if ($point) return ['SEARCH INTEGER PRIMARY KEY', $id];
        $prefix = self::prefix($schema);
        $lo = $prefix;
        $hi = self::prefixEnd($prefix);
        $bounded = false;
        $equal = [];
        $inequalities = [];
        $lists = [];
        $alternatives = [];
        $rowids = null;
        $aff = $this->affinities($schema);
        $indexed = array_flip(array_merge(...array_column($schema['indexes'] ?? [], 'cols') ?: [[]]));
        foreach ($this->terms($where) as $term) {
            if ($term[0] === 'binary' && $term[1] === 'OR') $alternatives[] = $term;
            if (($term[0] === 'in' || $term[0] === 'inselect') && !$term[3] && !isset($term[6])) {
                $n = $e->column($term[1]);
                if ($n === null) continue;
                $rowid = $n === $schema['pk'] || in_array($n, ['rowid', '_rowid_', 'oid'], true);
                // Preparing a long list is not free, so only for a column that something can look up.
                if (!$rowid && !isset($indexed[$n])) continue;
                $values = $this->probeValues($term, $e, $aff[$n] ?? null);
                if ($values === null) continue;
                // As in the comparison itself: the left side decides, else the column of an IN (SELECT).
                $coll = $e->collationOf($term[1]);
                if ($term[0] === 'inselect' && !$e->decidesCollation($term[1])) $coll = $term[4] ?? null;
                if (count($term[2]) === 1 && $term[0] === 'in') $coll = $e->collationOf($term[1], $term[2][0]);
                $lists[$n][$coll ?? ''] ??= $values;
                if ($rowid && $rowids === null) {
                    $rowids = [];
                    foreach ($values as $v) {
                        $v = Values::apply($v, 'INTEGER');
                        if (is_int($v)) $rowids[] = ['SEARCH INTEGER PRIMARY KEY', $v];
                    }
                }
                continue;
            }
            $tests = [];
            if ($term[0] === 'binary' && in_array($term[1], ['=', '==', '<', '>', '<=', '>='], true))
                $tests[] = [$term[1], $term[2], $term[3]];
            if ($term[0] === 'between' && !$term[4]) {
                $tests[] = ['>=', $term[1], $term[2]];
                $tests[] = ['<=', $term[1], $term[3]];
            }
            foreach ($tests as [$op, $a, $b]) {
                $n = $e->column($a);
                if ($n === null || !$e->constant($b) || $this->advVolatile($b)) {
                    $n = $e->column($b);
                    if ($n === null || !$e->constant($a) || $this->advVolatile($a)) continue;
                    [$a, $b] = [$b, $a];
                    $op = match ($op) {
                        '<' => '>',
                        '>' => '<',
                        '<=' => '>=',
                        '>=' => '<=',
                        default => $op
                    };
                }
                $v = $e->value($b);
                [, $v] = SemanticProfile::compareAffinity(null, $v, $aff[$n] ?? null, null);
                // A CAST or an outer value of a correlated subquery has its own comparison affinity. A TEXT or
                // untyped column cannot be probed through an index by a numeric operand: SQLite converts the
                // stored text, e.g. '01' = CAST(1 AS INTEGER). Those terms stay residual scans (the same rule as
                // sqlite3IndexAffinityOk()).
                $other = $e->exprAffinity($b);
                $numeric = in_array($other, ['INTEGER', 'REAL', 'NUMERIC'], true);
                $safe = !$numeric || in_array($aff[$n] ?? null, ['INTEGER', 'REAL', 'NUMERIC'], true);
                if (in_array($op, ['=', '=='], true) && $v !== null && $safe)
                    $equal[$n][$e->collationOf($a, $b) ?? ''] = $v;
                if ($safe && $v !== null
                    && in_array($op,['<','>','<=','>='],true)
                    && $e->collationOf($a,$b) === null && $other === null)
                    $inequalities[$n][] = [$op,$this->valueKey($v)];
                if (($n === $schema['pk'] || in_array($n, ['rowid', '_rowid_', 'oid'], true)) && is_int($v)) {
                    $k = self::rowKey($schema, $v);
                    $bounded = true;
                    if ($op === '>' || $op === '>=') {
                        $bound = $op === '>' ? $k . "\0" : $k;
                        if (strcmp($bound, $lo) > 0) $lo = $bound;
                    }
                    if ($op === '<' || $op === '<=') {
                        $bound = $op === '<=' ? $k . "\0" : $k;
                        if (strcmp($bound, $hi) < 0) $hi = $bound;
                    }
                }
            }
        }
        // Selective adaptation of SQLite 3.40.1 whereShortCut() (where.c):
        // ROWID equality first, then a fully constrained unique index, then
        // multi-row paths. Here the unique guard gives the rowid directly.
        $best = null;
        $len = 0;
        $probed = 1;
        $choices = [];
        $unique = null;
        $uniqueList = null;
        $costBest = null;
        $cost = PHP_INT_MAX;
        $unknown = false;
        foreach ($schema['indexes'] ?? [] as $idx) {
            $key = $this->indexPrefix($idx);
            // One probe for each combination of the values the leading columns are compared with.
            $tuples = [''];
            $n = 0;
            $listed = false;
            foreach ($idx['cols'] as $ci => $c) {
                $ic = $idx['coll'][$ci] ?? null;
                if (isset($equal[$c][$ic ?? ''])) $values = [$equal[$c][$ic ?? '']];
                elseif (
                    isset($lists[$c][$ic ?? ''])
                        && count($tuples) * count($lists[$c][$ic ?? '']) <= self::INDEX_PROBES
                ) {
                    $values = $lists[$c][$ic ?? ''];
                    $listed = true;
                } else break;
                $next = [];
                foreach ($tuples as $start)
                    foreach ($values as $v) {
                        $tuple = $start . $this->valueKey(SemanticProfile::fold($v, $ic));
                        $next[$tuple] = $tuple;
                    }
                $tuples = array_values($next);
                $n++;
            }
            $range = !$listed && isset($idx['cols'][$n])
                && ($idx['coll'][$n] ?? null) === null ? ($inequalities[$idx['cols'][$n]] ?? []) : [];
            if ($n === 0 && !$range) continue;
            $full = $n === count($idx['cols']) && $idx['unique'];
            $paths = [];
            foreach ($tuples as $tuple)
                $paths[] = $full
                    ? ['SEARCH UNIQUE INDEX ' . $idx['name'], 'sql:u:' . $idx['id'] . ':' . $tuple, null, 'unique']
                    : ['SEARCH INDEX ' . $idx['name'], $key . $tuple, self::prefixEnd($key . $tuple)];
            $path = $listed
                ? [($full ? 'SEARCH UNIQUE INDEX ' : 'SEARCH INDEX ') . $idx['name'], $paths, null, 'union']
                : $paths[0];
            if ($range) {
                $fixed = $key . $tuples[0];
                // NULL cannot satisfy any ordinary inequality, even an
                // upper-only range. Skip its whole component prefix.
                $lower = self::prefixEnd($fixed . $this->valueKey(null));
                $upper = self::prefixEnd($fixed);
                foreach ($range as [$op,$component]) {
                    $bound = $fixed . $component;
                    if ($op === '>' || $op === '>=') {
                        if ($op === '>') $bound = self::prefixEnd($bound);
                        if (strcmp($bound,$lower)>0) $lower=$bound;
                    } else {
                        if ($op === '<=') $bound=self::prefixEnd($bound);
                        if (strcmp($bound,$upper)<0) $upper=$bound;
                    }
                }
                if (strcmp($lower,$upper)>0) $upper=$lower;
                $path=['SEARCH INDEX '.$idx['name'],$lower,$upper];
                ++$n;
            }
            if ($full && !$listed) $unique ??= $paths[0];
            if ($full && $listed) $uniqueList ??= $path;
            $choices[] = $path;
            if ($n > $len || ($n === $len && count($tuples) < $probed)) {
                $best = $path;
                $len = $n;
                $probed = count($tuples);
            }
            if ($costBased) {
                $estimate = $range ? null : $this->estimatedPrefix($schema, $idx, $n);
                if ($estimate === null) $unknown = true;
                else {
                    $c = (4 * $estimate + 2) * count($tuples);
                    if ($c < $cost) {
                        $cost = $c;
                        $costBest = $path;
                    }
                }
            }
        }
        if ($unique !== null) return $unique;
        if ($rowids !== null) return ['SEARCH INTEGER PRIMARY KEY', $rowids, null, 'union'];
        if ($uniqueList !== null) return $uniqueList;
        $rowRange = $bounded ? ['SEARCH INTEGER PRIMARY KEY RANGE', $lo, $hi] : null;
        if ($rowRange === null && $costBased && !$unknown && $costBest !== null) {
            // Approximate random lookup cost (4) versus sequential scan (1), from the statistics of ANALYZE.
            return $cost < max(1, $schema['planner_stats']['rows']) ? $costBest : ['SCAN', $lo, $hi];
        }
        // Without them the first choice is the ROWID range, else the longest prefix; another one is taken when a
        // count shows that it reads far less.
        // Only for lsm-o1: a remote backend would fetch blocks just to count.
        $first = $rowRange ?? $best;
        if ($t !== null && count($choices) + ($rowRange === null ? 0 : 1) > 1
            && $choices)
            return $this->cheapest($t, $first, $choices);
        if ($first !== null) return $first;
        foreach ($alternatives as $term) {
            $union = $this->unionAccess($term, $e, $schema, $costBased, $t);
            if ($union !== null) return $union;
        }
        return ['SCAN', $lo, $hi];
    }

    // Index statistics gathered when they are needed: the entries each lookup would read are counted, in growing
    // samples, until one of them ends. Another lookup replaces $first only if it costs at most half, so it is never
    // counted further than that. An index entry counts four times a row of a ROWID range, which needs no second
    // read. Nothing is stored, so there is nothing to refresh and nothing that can be out of date.
    private function cheapest(Transaction $t, array $first, array $choices): array {
        foreach (self::SAMPLES as $limit) {
            [$mine, $ended] = $this->sampleCost($t, $first, $limit);
            // A few entries are not worth a second count.
            if ($ended && $mine <= self::CHEAP_LOOKUP) break;
            $best = null;
            $least = intdiv($mine, 2);
            foreach ($choices as $path) {
                if ($path === $first) continue;
                $enough = min($limit, intdiv($least, self::entryCost($path)) + 1);
                [$cost, $whole] = $this->sampleCost($t, $path, $enough);
                if ($whole && ($best === null ? $cost <= $least : $cost < $least)) {
                    $best = $path;
                    $least = $cost;
                }
            }
            if ($best !== null) return $best;
            if ($ended) break;
        }
        return $first;
    }

    private static function entryCost(array $path): int {
        return $path[0] === 'SEARCH INTEGER PRIMARY KEY RANGE' ? 1 : 4;
    }

    // [cost, whether the lookup was counted to its end] of at most $limit entries.
    private function sampleCost(Transaction $t, array $path, int $limit): array {
        $parts = ($path[3] ?? null) === 'union' ? $path[1] : [$path];
        // Seeking costs too: more lookups than the sample holds are not all tried.
        if (count($parts) > $limit) return [self::entryCost($path) * $limit, false];
        $n = 0;
        foreach ($parts as $part) {
            if ($n >= $limit) break;
            $n += $t->estimate($part[1], $part[2], $limit - $n);
        }
        return [self::entryCost($path) * $n, $n < $limit];
    }

    // The values an "x IN (...)" term can match, converted as an index probe needs them (NULL matches nothing);
    // null when the list cannot be probed.
    private function probeValues(array $term, Evaluator $e, ?string $affinity): ?array {
        if (count($term[2]) > 10000) return null;
        $numeric = ['INTEGER', 'REAL', 'NUMERIC'];
        $out = [];
        foreach ($term[2] as $item) {
            if ($term[0] === 'in' && (!$e->constant($item) || $this->advVolatile($item))) return null;
            // As for "=": a numeric value from a subquery converts the text a TEXT column stores.
            if ($term[0] === 'inselect' && !in_array($affinity, $numeric, true)
                && in_array($e->exprAffinity($item), $numeric, true)) return null;
            [, $v] = SemanticProfile::compareAffinity(null, $e->value($item), $affinity, null);
            if ($v !== null) $out[] = $v;
        }
        return $out;
    }

    // An OR whose every branch can be looked up by primary key or index reads the union of those rows, as
    // exprAnalyzeOrTerm() and the MULTI-INDEX OR of SQLite's where.c do; null when one branch needs a scan.
    private function unionAccess(array $term, Evaluator $e, array $schema, bool $costBased, ?Transaction $t): ?array {
        $paths = [];
        $branches = [$term];
        while ($branches) {
            $branch = array_pop($branches);
            if ($branch[0] === 'binary' && $branch[1] === 'OR') {
                array_push($branches, $branch[2], $branch[3]);
                continue;
            }
            if (count($paths) >= self::INDEX_PROBES) return null;
            $path = $this->access($branch, $e, $schema, $costBased, $t);
            if ($path[0] === 'SCAN') return null;
            $paths[] = $path;
        }
        return ['MULTI-INDEX OR', $paths, null, 'union'];
    }

    // The rowids a lookup names. The rows themselves are read, and the WHERE is checked, by the caller.
    private function pathIds(Transaction $t, array $schema, array $path): iterable {
        if (($path[3] ?? null) === 'union') {
            foreach ($path[1] as $part) foreach ($this->pathIds($t, $schema, $part) as $id) yield $id;
        } elseif (($path[3] ?? null) === 'unique') {
            $suffix = $t->get($path[1]);
            if ($suffix === null) return;
            yield self::guardId($suffix);
        } elseif (count($path) === 2) {
            if ($path[1] !== null) yield $path[1];
        } else {
            foreach ($t->range($path[1], $path[2]) as $key => $_) yield self::rowId($key);
        }
    }

    private static function guardId(string $suffix): int {
        if (strlen($suffix) !== 16 || strspn($suffix, '0123456789abcdef') !== 16)
            throw new SqlError('Invalid unique guard');
        return self::rowId($suffix);
    }

    private function pointKey(?array $where, Evaluator $e, array $schema): array {
        if ($where === null) return [false, null];
        if ($where[0] === 'binary' && $where[1] === 'AND') {
            foreach ([$where[2], $where[3]] as $branch) {
                $key = $this->pointKey($branch, $e, $schema);
                if ($key[0]) return $key;
            }
        }
        if ($where[0] === 'binary' && in_array($where[1], ['=', '=='], true)) {
            foreach ([[$where[2], $where[3]], [$where[3], $where[2]]] as [$col, $expr]) {
                $n = $e->column($col);
                if (
                    $n !== null
                        && ($n === $schema['pk'] || in_array($n, ['rowid', '_rowid_', 'oid'], true))
                        && $e->constant($expr)
                        && !$this->advVolatile($expr)
                ) {
                    $v = Values::apply($e->value($expr), 'INTEGER');
                    return [true, is_int($v) ? $v : null];
                }
            }
        }
        return [false, null];
    }

    private function candidates(
        Transaction $t,
        array $schema,
        Evaluator $e,
        ?array $where,
        ?array $access = null,
        bool $reverse = false
    ): iterable {
        if (isset($schema['virtual'])) {
            foreach ($schema['virtual'] as $id => $raw) yield $id => $this->row($schema, $id, $raw);
            return;
        }
        $access ??= $this->access($where, $e, $schema, false, $t);
        if (($access[3] ?? null) === 'union') {
            // Read in rowid order, each row once, as a scan of the table would.
            $ids = [];
            foreach ($this->pathIds($t, $schema, $access) as $id) {
                $ids[$id] = true;
                if (count($ids) > self::UNION_ROWS) break;
            }
            if (count($ids) <= self::UNION_ROWS) {
                if ($reverse) krsort($ids);
                else ksort($ids);
                foreach ($ids as $id => $_) {
                    $raw = $t->get(self::rowKey($schema, $id));
                    if ($raw !== null) yield $id => $this->row($schema, $id, $raw);
                }
                return;
            }
            // Too many rows to collect first: the scan streams them.
            $access = ['SCAN', self::prefix($schema), self::prefixEnd(self::prefix($schema))];
        }
        if (($access[3] ?? null) === 'unique') {
            $suffix = $t->get($access[1]);
            if ($suffix === null) return;
            $id = self::guardId($suffix);
            $raw = $t->get(self::rowKey($schema, $id));
            if ($raw === null) throw new SqlError('Dangling unique guard');
            yield $id => $this->row($schema, $id, $raw);
            return;
        }
        if (count($access) === 2) {
            $id = $access[1];
            if ($id !== null && ($raw = $t->get(self::rowKey($schema, $id))) !== null)
                yield $id => $this->row($schema, $id, $raw);
            return;
        }
        $names = array_column($schema['cols'], 'name');
        $width = count($names);
        $viaIndex = str_starts_with($access[0], 'SEARCH INDEX ');
        foreach ($t->range($access[1], $access[2], $reverse) as $key => $raw) {
            $id = self::rowId($key);
            if ($viaIndex) {
                $raw = $t->get(self::rowKey($schema, $id));
                if ($raw === null) throw new SqlError('Dangling index entry');
            }
            $values = Values::decodeRow($raw);
            if (count($values) !== $width) throw new SqlError('Invalid stored row');
            $r = array_combine($names, $values);
            $r['rowid'] = $r['_rowid_'] = $r['oid'] = $id;
            yield $id => $r;
        }
    }

    private function nextRowId(Transaction $t, array $schema): int {
        $prefix = self::prefix($schema);
        $last = $t->lastInRange($prefix, self::prefixEnd($prefix));
        $max = $last === null ? null : self::rowId($last[0]);
        if ($schema['autoincrement'] ?? false) $max = max(0, $max ?? 0, $this->sequence($t, $schema));
        if ($max === PHP_INT_MAX) throw new SqlError('Automatic ROWID exhausted (random fallback not implemented)');
        return ($max ?? 0) + 1;
    }

    private function targetColumn(string $n, array $schema, array $aff): string {
        if (!array_key_exists($n, $aff)) throw new SqlError('No such column: ' . $n);
        if (in_array($n, ['rowid', '_rowid_', 'oid'], true)) return $schema['pk'] ?? 'rowid';
        return $n;
    }

    private function makeRow(array $schema, array $given, int $id): array {
        $row = [];
        foreach ($schema['cols'] as $c) {
            $n = $c['name'];
            $v = $c['pk'] ? $id : (array_key_exists($n, $given) ? $given[$n] : $this->defaultOf($c));
            $v = ($schema['strict'] ?? false)
                ? $this->strictValue($schema['label'] ?? $schema['table'], $c, $v)
                : Values::apply($v, $c['aff']);
            if ($v === null && $c['notnull'])
                throw new SqlError('NOT NULL constraint failed: ' . self::qualified($schema, $n));
            $row[] = $v;
        }
        return $row;
    }

    private function insert(Transaction $t, array $s, array $p, array $schema, Evaluator $e, array $aff): Result {
        $names = $s['cols'] ?? array_column($schema['cols'], 'name');
        $names = array_map(fn ($n) => $this->targetColumn($n, $schema, $aff), $names);
        if (count(array_unique($names)) !== count($names)) throw new SqlError('Duplicate insert column');
        $const = new Evaluator($p);
        $count = 0;
        $next = null;
        $up = $s['upsert'] ?? null;
        $target = null;
        $sets = [];
        $ue = null;
        if ($up !== null) {
            $target = $this->upsertTarget($schema, $up['target']);
            $ua = $aff;
            foreach ($aff as $n => $a) $ua['excluded.' . $n] = $a;
            $ue = new Evaluator($p, $ua, $schema['table'], true);
            foreach ($up['sets'] as [$n, $ex]) {
                $n = $this->targetColumn($n, $schema, $aff);
                if (isset($sets[$n])) throw new SqlError('Duplicate update column');
                $ue->validate($ex);
                $sets[$n] = $ex;
            }
            if ($up['where'] !== null) $ue->validate($up['where']);
        }
        $rows = $s['rows'];
        if ($s['query'] !== null) {
            // Materialised before the first write, so inserting from the target table terminates.
            $result = $this->runSelect($t, $s['query'], $p);
            if (count($result->columns) !== count($names)) throw new SqlError('Wrong number of values');
            $rows = array_map(fn ($row) => array_map(fn ($v) => ['resolved', $v, null], $row), $result->rows);
        }
        foreach ($rows as $exprs) {
            if (count($exprs) !== count($names)) throw new SqlError('Wrong number of values');
            $vals = [];
            foreach ($exprs as $expr) {
                $const->validate($expr);
                $vals[] = $const->value($expr);
            }
            $given = array_combine($names, $vals);
            $provided = $given[$schema['pk'] ?? 'rowid'] ?? null;
            $id = $provided === null ? ($next ?? $this->nextRowId($t, $schema)) : Values::integerKey($provided);
            if ($provided === null || ($next !== null && $id >= $next)) $next = $id === PHP_INT_MAX ? null : $id + 1;
            $key = self::rowKey($schema, $id);
            if ($s['replace']) $given = $this->replaceDefaults($schema, $given);
            try {
                $raw = Values::encodeRow($this->makeRow($schema, $given, $id));
                $row = $this->row($schema, $id, $raw);
                self::checkConstraints($schema, $row);
                $this->checkView($s, $e, $row);
            } catch (SqlError $x) {
                // OR IGNORE also skips a row that breaks NOT NULL or CHECK.
                if (($s['ignore'] ?? false) && preg_match('/^(NOT NULL|CHECK) constraint failed/', $x->getMessage())) continue;
                throw $x;
            }
            if ($schema['autoincrement'] ?? false) $this->advanceSequence($t, $schema, $id);
            if ($up !== null && ($hit = $this->upsertConflict($t, $schema, $row, $id, $target, !$sets)) !== null) {
                // An ignored insert must not advance the implicit ROWID allocator.
                $next = null;
                if (!$sets) continue;
                $oldRaw = $t->get(self::rowKey($schema, $hit));
                if ($oldRaw === null) throw new SqlError('Dangling UPSERT index');
                $old = $this->row($schema, $hit, $oldRaw);
                $ctx = $old;
                foreach ($row as $n => $v) $ctx['excluded.' . $n] = $v;
                if ($up['where'] !== null && SemanticProfile::truth($ue->value($up['where'], $ctx)) !== 1) continue;
                $given = $old;
                foreach ($sets as $n => $expr) $given[$n] = $ue->value($expr, $ctx);
                $this->replaceRow($t, $schema, $hit, $old, $given);
                $count++;
                continue;
            }
            if ($s['replace']) $this->removeConflicting($t, $schema, $row, $id);
            if ($t->get($key) !== null)
                throw new SqlError('UNIQUE constraint failed: ' . self::qualified($schema, $schema['pk'] ?? 'rowid'));
            $this->indexRow($t, $schema, $row, $id, true);
            $t->put($key, $raw);
            $this->touchForeign($schema, $id);
            $this->lastId = $id;
            $count++;
        }
        $this->verifyAffectedForeign($t, $schema, $up !== null && $sets !== []);
        return new Result(affected: $count, plan: 'INSERT ROWID');
    }

    // WITH CHECK OPTION: a row written through the view must satisfy its predicate.
    private function checkView(array $s, Evaluator $e, array $row): void {
        if (($s['viewCheck'] ?? null) !== null && SemanticProfile::truth($e->value($s['viewCheck'], $row)) !== 1)
            throw new SqlError('CHECK OPTION failed');
    }

    private function run(Transaction $t, array $s, array $p): Result {
        $this->resetForeign();
        $op = $s['op'];
        if (in_array($op, ['select', 'insert', 'update', 'delete', 'create_as'], true)) $s = $this->expandViews($t, $s);
        if (!empty($s['with']) && $op !== 'select') {
            // WITH before INSERT, UPDATE or DELETE: the tables exist while the statement runs.
            $outer = $this->virtual;
            try {
                $this->materializeWith($t, $s, $p, null);
                $s['with'] = [];
                return $this->run($t, $s, $p);
            } finally {
                $this->virtual = $outer;
            }
        }
        if ($op === 'explain') {
            // Explain never executes a subquery or scans table rows.
            if (
                $s['joins']
                    || $s['group']
                    || $s['having'] !== null
                    || $s['compound']
                    || $s['with']
                    || ($s['source'] !== null && $s['source']['alias'] !== $s['table'])
                    || array_filter($s['cols'], fn ($c) => $c[0][0] === 'qstar')
            )
                throw new SqlError('EXPLAIN supports simple SELECT only');
            $stack = [$s];
            while ($stack) {
                $node = array_pop($stack);
                if (in_array($node[0] ?? null, ['subquery', 'inquery'], true))
                    throw new SqlError('EXPLAIN subqueries unsupported');
                foreach ($node as $child) if (is_array($child)) $stack[] = $child;
            }
            $schema = $s['table'] === null ? null : $this->schema($t, $s['table']);
            $e = new Evaluator($p, $this->affinities($schema), $s['table']);
            if ($s['where'] !== null) $e->validate($s['where']);
            return $this->select($t, $s, $p, $schema, $e, true);
        }
        if (in_array($op, ['insert', 'update', 'delete'], true) && self::isSequenceTable($s['table'] ?? null)) return $this->sequenceWrite($t, $s, $p);
        if (($s['view'] ?? false) && in_array($op, ['insert', 'update', 'delete'], true) && $t->get(self::viewKey($s['table'])) !== null)
            $s = $this->viewWrite($t, $s);
        if ($op === 'create_view') return $this->createView($t, $s);
        if ($op === 'drop_view') return $this->dropView($t, $s);
        if ($op === 'analyze') return $this->analyzeTable($t, $s['table']);
        if ($op === 'select') return $this->runSelect($t, $s, $p);
        if ($op === 'alter_add') return $this->alterAdd($t, $s, $p);
        if ($op === 'alter_rename') return $this->alterRename($t, $s);
        if ($op === 'alter_rename_column') return $this->alterRenameColumn($t, $s);
        if ($op === 'alter_drop') return $this->alterDrop($t, $s);
        if ($op === 'create_as') return $this->createAs($t, $s, $p);
        if ($op === 'pragma') return $this->pragma($t, $s);
        if ($op === 'create') return $this->create($t, $s, $p);
        if ($op === 'create_index') return $this->createIndex($t, $s);
        if ($op === 'drop_index') return $this->dropIndex($t, $s);
        if ($op === 'drop') {
            $k = self::schemaKey($s['table']);
            if ($t->get($k) === null) {
                if ($s['if']) return new Result();
                throw new SqlError('No such table: ' . $s['table']);
            }
            $schema = $this->schema($t, $s['table']);
            $this->protectForeignDrop($t, $schema);
            $this->dropDependents($t, $s, $s['table'], 'table');
            foreach ($this->rawRows($t, $schema) as $id => $raw) {
                $this->indexRow($t, $schema, $this->row($schema, $id, $raw), $id, false);
                $t->delete(self::rowKey($schema, $id));
            }
            foreach ($schema['indexes'] ?? [] as $idx) if (!$idx['auto']) $t->delete(self::indexName($idx['name']));
            if ($schema['autoincrement'] ?? false) $t->delete(self::sequenceKey($schema));
            $t->delete($k);
            return new Result();
        }
        $schema = $s['table'] === null ? null : $this->schema($t, $s['table']);
        $aff = $this->affinities($schema);
        $e = $this->evaluator($p, $schema, $s['table']);
        $resolve = fn (array $x): array => $this->resolveExpr($t, $x, $p);
        if (($s['viewCheck'] ?? null) !== null) $e->validate($s['viewCheck'] = $resolve($s['viewCheck']));
        if ($op === 'insert') {
            if ($s['rows']) $s['rows'] = array_map(fn (array $row): array => array_map($resolve, $row), $s['rows']);
            if (($s['upsert'] ?? null) !== null) {
                foreach ($s['upsert']['sets'] as &$set) $set[1] = $resolve($set[1]);
                unset($set);
                if ($s['upsert']['where'] !== null) $s['upsert']['where'] = $resolve($s['upsert']['where']);
            }
            return $this->insert($t, $s, $p, $schema, $e, $aff);
        }
        if (($s['where'] ?? null) !== null) $e->validate($s['where'] = $resolve($s['where']));
        $sets = [];
        if ($op === 'update')
            foreach ($s['sets'] as [$n, $expr]) {
                $n = $this->targetColumn($n, $schema, $aff);
                if (isset($sets[$n])) throw new SqlError('Duplicate update column');
                $e->validate($expr = $resolve($expr));
                $sets[$n] = $expr;
            }
        $count = 0;
        // Chosen once, on the state before the statement changes anything.
        $access = $this->access($s['where'], $e, $schema, false, $t);
        foreach ($this->candidates($t, $schema, $e, $s['where'], $access) as $id => $r) {
            if ($s['where'] !== null && SemanticProfile::truth($e->value($s['where'], $r)) !== 1) continue;
            $key = self::rowKey($schema, $id);
            $current = $t->get($key);
            if ($current === null) continue;
            $r = $this->row($schema, $id, $current);
            if ($op === 'delete') {
                $this->deleteRow($t, $schema, $id, $r);
            } else {
                $given = $r;
                foreach ($sets as $n => $expr) $given[$n] = $e->value($expr, $r);
                $this->checkView($s, $e, $given);
                if (($s['mode'] ?? 'abort') === 'replace') $given = $this->replaceDefaults($schema, $given);
                if (($s['mode'] ?? 'abort') !== 'abort' && !$this->resolveUpdateConflict($t, $schema, $id, $given, $s['mode']))
                    continue;
                $this->replaceRow($t, $schema, $id, $r, $given);
            }
            $count++;
        }
        $this->verifyAffectedForeign($t, $schema, true);
        return new Result(affected: $count, plan: $access[0]);
    }

    // The column name SQLite reports: the column itself, else the expression as written.
    private function label(array $e, string $text = '', array $schemas = []): string {
        // A column is shown as it was declared, whatever the statement writes; rowid takes the name of the
        // INTEGER PRIMARY KEY column that it stands for.
        $declared = function (array $tables, string $name) use ($schemas): string {
            foreach ($tables as $table)
                foreach ($schemas[$table]['cols'] ?? [] as $c) if ($c['name'] === $name) return $c['label'] ?? $name;
            if (!in_array($name, ['rowid', '_rowid_', 'oid'], true)) return $name;
            foreach ($tables as $table)
                foreach ($schemas[$table]['cols'] ?? [] as $c) if ($c['pk'] ?? false) return $c['label'] ?? $c['name'];
            return 'rowid';
        };
        return match ($e[0]) {
            'col' => $declared(array_keys($schemas), $e[1]),
            'qualified' => $declared([$e[1]], $e[2]),
            default => $text !== '' ? $text : 'expression'
        };
    }

    private function extractAggregates(array $x, array &$aggs): array {
        if (Evaluator::isAggregate($x)) {
            $aggs[] = $x;
            return ['agg', count($aggs) - 1];
        }
        return $this->advChildren($x, function ($y) use (&$aggs) {
            return $this->extractAggregates($y, $aggs);
        });
    }

    private function fillAggregates(array $x, array $values): array {
        if ($x[0] === 'agg') return ['lit', $values[$x[1]]];
        return $this->advChildren($x, fn ($y) => $this->fillAggregates($y, $values));
    }

    // True when no column is referenced.
    private function isConstant(array $x): bool {
        if ($x[0] === 'col' || $x[0] === 'qualified') return false;
        $constant = true;
        $this->advChildren($x, function ($y) use (&$constant) {
            $constant = $this->isConstant($y) && $constant;
            return $y;
        });
        return $constant;
    }

    private function distinctKey(array $row, array $collations = []): string {
        if ($collations) foreach ($row as $i => $v) $row[$i] = SemanticProfile::fold($v, $collations[$i] ?? null);
        return Values::encodeRow(array_map(
            static function ($v) {
                if (is_float($v)) {
                    try {
                        return Values::integerKey($v);
                    } catch (SqlError) {}
                }
                return $v;
            },
            $row
        ));
    }

    private static function materializedValueBytes(mixed $v): int {
        return 64 + ($v instanceof Blob ? strlen($v->bytes) : (is_string($v) ? strlen($v) : 0));
    }

    // O1 order proof: direct BINARY columns, uniform direction and an index
    // prefix, optionally followed by ROWID only after the full tuple.
    // SQL leaves ties unspecified without a complete tie breaker.
    // Reuse a matching single index range, or replace a table scan.
    private function orderedAccess(array $schema, Evaluator $e, array $orders, array $exprs, array $collations, array $access, bool &$mixed): ?array {
        if (isset($schema['virtual']) || !$orders) return null;
        $dir = $orders[0][2];
        $mixed = count($orders)>1 && $orders[count($orders)-1][2] !== $dir;
        $cols = [];
        foreach ($orders as $i => [$kind, $x, $d]) {
            if (($d !== $dir && !($mixed && $i === count($orders)-1))
                || $collations[$i] !== null) return null;
            $col = $e->column($kind === 'index' ? $exprs[$x] : $x);
            if ($col === null) return null;
            $cols[] = $col;
        }
        foreach ($schema['indexes'] ?? [] as $idx) {
            if (array_filter($idx['coll'] ?? [], fn ($c) => $c !== null)) continue;
            $prefix = $this->indexPrefix($idx);
            $candidateAccess = $access;
            if (count($access) === 3 && str_starts_with($access[0],'SEARCH INDEX ')
                && $access[0] !== 'SEARCH INDEX '.$idx['name']) {
                // A longer BINARY index can preserve the same range and also
                // satisfy ORDER BY. Translate only component-prefix bounds,
                // never rowid bounds, union paths or unique guards.
                foreach ($schema['indexes'] as $selected) {
                    if ($access[0] !== 'SEARCH INDEX '.$selected['name']
                        || array_filter($selected['coll'] ?? [],fn ($c) => $c !== null)
                        || array_slice($idx['cols'],0,count($selected['cols'])) !== $selected['cols']) continue;
                    $source = $this->indexPrefix($selected);
                    $sourceEnd = self::prefixEnd($source);
                    $translated = [];
                    foreach ([$access[1],$access[2]] as $bound) {
                        if ($bound === $sourceEnd) $translated[] = self::prefixEnd($prefix);
                        elseif (str_starts_with($bound,$source)
                            && (str_ends_with($bound,':') || str_ends_with($bound,';')))
                            $translated[] = $prefix . substr($bound,strlen($source));
                        else break;
                    }
                    if (count($translated) === 2)
                        $candidateAccess = ['SEARCH INDEX '.$idx['name'],...$translated];
                    break;
                }
            }
            $fixed = 0;
            // Only exact prefix ranges prove that omitted leading fields are
            // constant. Inequality ranges must not be mistaken for equality.
            if (count($candidateAccess) === 3 && $candidateAccess[0] === 'SEARCH INDEX '.$idx['name']
                && str_starts_with($candidateAccess[1],$prefix)
                && str_ends_with($candidateAccess[1],':')
                && $candidateAccess[2] === self::prefixEnd($candidateAccess[1])) {
                $fixed = substr_count(substr($candidateAccess[1],strlen($prefix)),':');
            }
            $match=false;
            foreach (array_unique([0,$fixed]) as $skip) {
                $suffix=array_slice($idx['cols'],$skip);
                $n=count($cols);
                if (!$mixed && $n <= count($suffix) && array_slice($suffix,0,$n) === $cols) {
                    $match=true;break;
                }
                if ($n !== count($suffix)+1 || array_slice($cols,0,-1) !== $suffix) continue;
                $last=$cols[$n-1];
                if ($last === $schema['pk'] || (in_array($last,['rowid','_rowid_','oid'],true)
                    && !in_array($last,array_column($schema['cols'],'name'),true))) {
                    $match=true;break;
                }
            }
            if (!$match) continue;
            if ($access[0] === 'SCAN')
                return ['SEARCH INDEX ' . $idx['name'], $prefix, self::prefixEnd($prefix)];
            // Keep the original bounds, possibly on a longer compatible
            // index. Unrelated selective paths, unions and unique probes stay.
            if (count($candidateAccess) === 3
                && $candidateAccess[0] === 'SEARCH INDEX ' . $idx['name']
                && str_starts_with($candidateAccess[1], $prefix)
                && strcmp($candidateAccess[2], self::prefixEnd($prefix)) <= 0)
                return $candidateAccess;
        }
        return null;
    }

    // Index-only COUNT proof. Use a single range whose bounds account for
    // every predicate, never an approximate access path or a metadata count.
    private function countAccess(array $schema, Evaluator $e, ?array $where, array $aggs): ?array {
        if (isset($schema['virtual']) || count($aggs) !== 1) return null;
        $call = $aggs[0];
        if ($call[1] !== 'count' || count($call[2]) !== 1) return null;
        $arg = $call[2][0];
        $star = $arg[0] === 'star';
        $distinct = $call[3] ?? false;
        if ($distinct && ($star || $e->collationOf($arg) !== null)) return null;
        $col = $star ? null : $e->column($arg);
        if (!$star && $col === null) return null;
        $aff = $this->affinities($schema);
        $nonNull = $star || $col === $schema['pk'];
        foreach ($schema['cols'] as $c)
            if ($c['name'] === $col && $c['notnull']) $nonNull = true;
        $equal = [];
        foreach ($this->terms($where) as $term) {
            if ($term[0] !== 'binary' || !in_array($term[1], ['=', '=='], true)) return null;
            [$a, $b] = [$term[2], $term[3]];
            if (!in_array($b[0], ['literal','param','lit','bool'], true)) [$a,$b] = [$b,$a];
            if (!in_array($b[0], ['literal','param','lit','bool'], true)) return null;
            $name = $e->column($a);
            if ($name === null || !array_key_exists($name,$aff) || isset($equal[$name])
                || $e->collationOf($a,$b) !== null || $e->exprAffinity($b) !== null) return null;
            [, $v] = SemanticProfile::compareAffinity(null, $e->value($b), $aff[$name], null);
            // NULL equality, repeated conditions and expressions stay residual.
            if ($v === null) return null;
            $equal[$name] = $this->valueKey($v);
        }
        foreach ($schema['indexes'] ?? [] as $idx) {
            if (array_filter($idx['coll'] ?? [], fn ($c) => $c !== null)) continue;
            $n = count($equal);
            if (array_diff(array_slice($idx['cols'],0,$n),array_keys($equal))
                || $n > count($idx['cols'])) continue;
            $lo = $this->indexPrefix($idx);
            foreach (array_slice($idx['cols'],0,$n) as $c) $lo .= $equal[$c];
            $hi = self::prefixEnd($lo);
            if ($distinct) {
                // A fixed component is constant; otherwise the next component
                // groups equal values consecutively. Never count a later field.
                $position = array_search($col, $idx['cols'], true);
                if ($position === false || $position > $n) continue;
                if ($position === $n) $lo = self::prefixEnd($lo . $this->valueKey(null));
                return ['INDEX ONLY COUNT DISTINCT ' . $idx['name'], $lo, $hi, $position];
            }
            if (!$nonNull && !isset($equal[$col])) {
                // A nullable count column must immediately follow the fixed
                // prefix; NULL is the first component in O1.
                if (($idx['cols'][$n] ?? null) !== $col) continue;
                $lo = self::prefixEnd($lo . $this->valueKey(null));
            }
            return ['INDEX ONLY COUNT ' . $idx['name'], $lo, $hi];
        }
        if (!$distinct && $where === null && $nonNull) {
            $lo = self::prefix($schema);
            return ['KEY ONLY COUNT', $lo, self::prefixEnd($lo)];
        }
        return null;
    }

    // SELECT DISTINCT of direct BINARY columns matching a leading index
    // prefix. Read one representative row per group, preserving the original
    // SQL storage class (O1 intentionally merges INTEGER/REAL equal values).
    private function distinctAccess(array $schema, Evaluator $e, array $exprs, array $orders,
        array $collations, ?array $where): ?array {
        if (isset($schema['virtual']) || !$exprs) return null;
        $aff = $this->affinities($schema);
        $equal = [];
        foreach ($this->terms($where) as $term) {
            if ($term[0] !== 'binary' || !in_array($term[1], ['=', '=='], true)) return null;
            [$a,$b] = [$term[2],$term[3]];
            if (!in_array($b[0], ['literal','param','lit','bool'], true)) [$a,$b] = [$b,$a];
            if (!in_array($b[0], ['literal','param','lit','bool'], true)) return null;
            $name = $e->column($a);
            if ($name === null || !array_key_exists($name,$aff) || isset($equal[$name])
                || $e->collationOf($a,$b) !== null || $e->exprAffinity($b) !== null) return null;
            [, $v] = SemanticProfile::compareAffinity(null,$e->value($b),$aff[$name],null);
            if ($v === null) return null;
            $equal[$name] = $this->valueKey($v);
        }
        $cols = [];
        foreach ($exprs as $x) {
            $c = $e->column($x);
            if ($c === null || $e->collationOf($x) !== null) return null;
            $cols[] = $c;
        }
        // Only accept ORDER BY matching the projected prefix, uniform direction.
        $dir = $orders ? $orders[0][2] : 1;
        foreach ($orders as $i => [$kind,$x,$d]) {
            if ($d !== $dir || $collations[$i] !== null || !isset($cols[$i])
                || $e->column($kind === 'index' ? $exprs[$x] : $x) !== $cols[$i]) return null;
        }
        foreach ($schema['indexes'] ?? [] as $idx) {
            if (array_filter($idx['coll'] ?? [], fn ($c) => $c !== null)) continue;
            $n = count($equal);
            if ($n > count($idx['cols'])
                || array_diff(array_slice($idx['cols'],0,$n),array_keys($equal))) continue;
            // Accept the projected leading tuple, or the suffix immediately
            // following an exact fixed prefix. No arbitrary residual filters.
            $skip = 0;
            if (array_slice($idx['cols'],0,count($cols)) !== $cols) {
                if (array_slice($idx['cols'],$n,count($cols)) !== $cols) continue;
                $skip = $n;
            }
            $prefix = $this->indexPrefix($idx);
            foreach (array_slice($idx['cols'],0,$n) as $c) $prefix .= $equal[$c];
            return ['INDEX DISTINCT ' . $idx['name'], $prefix, self::prefixEnd($prefix),
                count($cols), $dir === -1, $idx, $skip];
        }
        return null;
    }

    private function orderedDistinctRows(Transaction $t, array $schema, array $path): iterable {
        $previous = null;
        $prefix = $this->indexPrefix($path[5]);
        foreach ($t->range($path[1],$path[2],$path[4]) as $key => $raw) {
            $parts = explode(':',substr($key,strlen($prefix)));
            $group = implode(':',array_slice($parts,$path[6],$path[3]));
            if ($group === $previous) continue;
            $previous = $group;
            yield self::rowId($key) => $this->o1CoverRow($t,$schema,$path[5],$key,$raw);
        }
    }

    // Only direct columns and simple predicate trees are eligible. Unknown
    // expression forms (including subqueries and functions) fail closed.
    private function o1CoverColumns(Evaluator $e, array $x, array &$needed): bool {
        switch ($x[0]) {
            case 'col':
            case 'qualified':
                $c = $e->column($x);
                if ($c === null) return false;
                $needed[$c] = true;
                return true;
            case 'literal':
            case 'lit':
            case 'bool':
            case 'param':
                return true;
            case 'binary':
                return $this->o1CoverColumns($e,$x[2],$needed)
                    && $this->o1CoverColumns($e,$x[3],$needed);
            case 'unary':
                return $this->o1CoverColumns($e,$x[2],$needed);
            case 'between':
                return $this->o1CoverColumns($e,$x[1],$needed)
                    && $this->o1CoverColumns($e,$x[2],$needed)
                    && $this->o1CoverColumns($e,$x[3],$needed);
            case 'collate':
            case 'cast':
                return $this->o1CoverColumns($e,$x[1],$needed);
            default:
                return false;
        }
    }

    private function o1CoverIndex(array $schema, Evaluator $e, array $exprs, array $orders,
        ?array $where, array $access): ?array {
        $unique = ($access[3] ?? null) === 'unique';
        if (isset($schema['virtual'])
            || (!$unique && (count($access) !== 3 || !str_starts_with($access[0],'SEARCH INDEX ')))) return null;
        $needed = [];
        foreach ($exprs as $x) if (!$this->o1CoverColumns($e,$x,$needed)) return null;
        if ($where !== null && !$this->o1CoverColumns($e,$where,$needed)) return null;
        foreach ($orders as [$kind,$x]) if (!$this->o1CoverColumns($e,$kind === 'index' ? $exprs[$x] : $x,$needed)) return null;
        foreach ($schema['indexes'] ?? [] as $idx) {
            if ($unique) {
                if ($access[0] !== 'SEARCH UNIQUE INDEX '.$idx['name']
                    || !str_starts_with($access[1],'sql:u:'.$idx['id'].':')) continue;
            } elseif ($access[0] !== 'SEARCH INDEX ' . $idx['name']
                || !str_starts_with($access[1],$this->indexPrefix($idx))) continue;
            $available = array_merge($idx['cols'],array_diff(['rowid','_rowid_','oid'],array_column($schema['cols'],'name')));
            if ($schema['pk'] !== null) $available[] = $schema['pk'];
            if (array_diff(array_keys($needed),$available)) continue;
            return $idx;
        }
        return null;
    }

    private function o1CoverRow(Transaction $t, array $schema, array $idx, string $key, string $raw): array {
        $id = self::rowId($key);
        // Earlier experimental O1 entries carried no payload.
        if ($raw === '') {
            $base = $t->get(self::rowKey($schema,$id));
            if ($base === null) throw new SqlError('Dangling index entry');
            return $this->row($schema,$id,$base);
        }
        $values = Values::decodeRow($raw);
        if (count($values) !== count($idx['cols'])) throw new SqlError('Invalid covering payload');
        $row = array_combine($idx['cols'],$values);
        if ($schema['pk'] !== null) $row[$schema['pk']] = $id;
        foreach (array_diff(['rowid','_rowid_','oid'],array_column($schema['cols'],'name')) as $name) $row[$name] = $id;
        [$tuple] = $this->tuple($idx,$row);
        if ($key !== $this->indexPrefix($idx) . $tuple . sprintf('%016x',$id ^ PHP_INT_MIN))
            throw new SqlError('Covering payload key mismatch');
        return $row;
    }

    private function o1CoverRows(Transaction $t, array $schema, array $idx, array $access, bool $reverse): iterable {
        if (($access[3] ?? null) === 'unique') {
            $suffix = $t->get($access[1]);
            if ($suffix === null) return;
            $id = self::guardId($suffix);
            $key = $this->indexPrefix($idx) . substr($access[1],strlen('sql:u:'.$idx['id'].':')) . $suffix;
            $raw = $t->get($key);
            if ($raw === null) throw new SqlError('Dangling unique guard');
            yield $id => $this->o1CoverRow($t,$schema,$idx,$key,$raw);
            return;
        }
        foreach ($t->range($access[1],$access[2],$reverse) as $key => $raw)
            yield self::rowId($key) => $this->o1CoverRow($t,$schema,$idx,$key,$raw);
    }

    // Visit complete equal-tuple groups in the requested index direction,
    // then scan each group in the opposite rowid direction. No unbounded
    // group buffer. Register the complete original range for OCC even if LIMIT
    // stops the consumer early. All bounds are component prefixes.
    private function o1MixedRows(Transaction $t,array $schema,array $access,bool $reverse,?array $cover): iterable {
        $outer = $t->range($access[1],$access[2],$reverse);
        $previous = null;
        foreach ($outer as $key => $_) {
            $group = substr($key,0,-16);
            if ($group === $previous) continue;
            $previous = $group;
            $lo = strcmp($group,$access[1]) < 0 ? $access[1] : $group;
            $end = self::prefixEnd($group);
            $hi = strcmp($end,$access[2]) > 0 ? $access[2] : $end;
            foreach ($t->range($lo,$hi,!$reverse) as $entry => $raw) {
                $id = self::rowId($entry);
                if ($cover !== null) yield $id => $this->o1CoverRow($t,$schema,$cover,$entry,$raw);
                else {
                    $base = $t->get(self::rowKey($schema,$id));
                    if ($base === null) throw new SqlError('Dangling index entry');
                    yield $id => $this->row($schema,$id,$base);
                }
            }
        }
    }

    private function select(
        Transaction $t,
        array $s,
        array $p,
        ?array $schema,
        Evaluator $e,
        bool $explain = false
    ): Result {
        $columns = [];
        $exprs = [];
        $aggs = [];
        $aliases = [];
        $bare = false;
        foreach ($s['cols'] as [$expr, $alias, $text, $spelled]) {
            if ($expr[0] === 'star') {
                if ($schema === null || $alias !== null) throw new SqlError('Invalid SELECT *');
                $bare = true;
                foreach ($schema['cols'] as $c) {
                    $columns[] = $c['label'] ?? $c['name'];
                    $exprs[] = ['col', $c['name']];
                    $aliases[$c['name']] = count($exprs) - 1;
                }
                continue;
            }
            // Aggregate calls become ['agg', n] placeholders, filled in after the scan.
            $columns[] = $spelled ?? $alias ?? $this->label($expr, $text, $schema === null ? [] : [$s['source']['alias'] ?? $s['table'] => $schema]);
            $first = count($aggs);
            $expr = $this->extractAggregates($expr, $aggs);
            for ($i = $first; $i < count($aggs); $i++) $e->validate($aggs[$i], true);
            $e->validate($this->fillAggregates($expr, array_fill(0, count($aggs), null)));
            if (count($aggs) === $first && !$this->isConstant($expr)) $bare = true;
            $exprs[] = $expr;
            $aliases[$alias ?? strtolower(end($columns))] = count($exprs) - 1;
        }
        if ($aggs) {
            foreach ($exprs as $x)
                if (!$this->isConstant($this->fillAggregates($x, array_fill(0, count($aggs), null)))) $bare = true;
            if ($bare) throw new SqlError('Mixed aggregate and non-aggregate projection unsupported');
        }
        $orders = [];
        foreach ($s['order'] as [$ex, $dir]) {
            if ($ex[0] === 'literal' && $ex[1] === 'int') {
                $i = Values::literal('int', $ex[2]);
                if (!is_int($i) || $i < 1 || $i > count($exprs)) throw new SqlError('ORDER BY position out of range');
                $orders[] = ['index', $i - 1, $dir];
            } elseif ($ex[0] === 'col' && isset($aliases[$ex[1]])) $orders[] = ['index', $aliases[$ex[1]], $dir];
            else {
                if ($aggs) throw new SqlError('Aggregate ORDER BY must reference output');
                $e->validate($ex);
                $orders[] = ['expr', $ex, $dir];
            }
        }
        // The collating sequence of each sort term; keys are folded once, so every sort is binary.
        $orderColl = [];
        foreach ($orders as [$kind, $x]) $orderColl[] = $e->collationOf($kind === 'index' ? $exprs[$x] : $x);
        $const = new Evaluator($p);
        $limit = -1;
        $offset = 0;
        if ($s['limit'] !== null) {
            $const->validate($s['limit']);
            $limit = Values::integerKey($const->value($s['limit']));
        }
        if ($s['offset'] !== null) {
            $const->validate($s['offset']);
            $offset = max(0, Values::integerKey($const->value($s['offset'])));
        }
        $access = $schema === null ? ['CONSTANT'] : $this->access($s['where'], $e, $schema, true, $t);
        $plan = $access[0];
        $reverse = false;
        $mixed = false;
        // ROWID and qualified O1 paths preserve order. Legacy secondary tuples do not.
        // These read the table in rowid order; a single index range is in the order of the index keys.
        $byRowId = ($access[3] ?? null) === 'union'
            || in_array($plan, ['SCAN', 'SEARCH INTEGER PRIMARY KEY RANGE', 'SEARCH INTEGER PRIMARY KEY'], true);
        if (
            $schema !== null
                && !$aggs
                && !$s['distinct']
                && count($orders) === 1
                && $byRowId
        ) {
            [$kind, $x, $dir] = $orders[0];
            $col = $e->column($kind === 'index' ? $exprs[$x] : $x);
            if (
                $col !== null
                    && ($col === $schema['pk'] || (in_array($col, ['rowid', '_rowid_', 'oid'], true)
                        && !in_array($col,array_column($schema['cols'],'name'),true)))
                    && $orderColl[0] === null
            ) {
                $reverse = $dir === -1;
                $orders = [];
                $plan .= ' + ORDER ROWID ' . ($reverse ? 'DESC' : 'ASC');
            }
        }
        // Keep selective lookups and avoid reordering volatile expressions.
        if ($schema !== null && !$aggs && !$s['distinct']
            && ($plan === 'SCAN' || str_starts_with($plan, 'SEARCH INDEX '))
            && $limit !== 0 && $orders
            && !($s['subqueryCap'] ?? false)
            && ($s['where'] === null || !$this->advVolatile($s['where']))
            && !array_filter($exprs, fn ($x) => $this->advVolatile($x))) {
            $ordered = $this->orderedAccess($schema, $e, $orders, $exprs, $orderColl, $access, $mixed);
            if ($ordered === null) $mixed=false;
            if ($ordered !== null) {
                $reverse = $orders[0][2] === -1;
                $access = $ordered;
                $plan = $access[0] . ' + ORDER O1 ' . ($reverse ? 'DESC' : 'ASC')
                    . ($mixed ? ' MIXED ROWID' : '');
                $orders = [];
                $byRowId = false;
            }
        }
        // A lone min() or max() of the rowid is in the first row that passes the WHERE, read from that end (the
        // min/max optimization of SQLite's select.c).
        $firstOnly = false;
        if ($schema !== null && !isset($schema['virtual']) && $byRowId && count($aggs) === 1
            && in_array($aggs[0][1], ['min', 'max'], true)) {
            $col = $e->column($aggs[0][2][0]);
            if (
                $col !== null
                    && ($col === $schema['pk'] || in_array($col, ['rowid', '_rowid_', 'oid'], true))
            ) {
                $firstOnly = true;
                $reverse = $aggs[0][1] === 'max';
                $plan .= ' + ' . strtoupper($aggs[0][1]) . ' ROWID';
            }
        }
        $countPath = $schema === null ? null : $this->countAccess($schema, $e, $s['where'], $aggs);
        if ($countPath !== null) $plan = $countPath[0];
        $distinctPath = $schema !== null && !$aggs && $s['distinct']
            ? $this->distinctAccess($schema,$e,$exprs,$orders,$orderColl,$s['where']) : null;
        if ($distinctPath !== null) {
            $plan = $distinctPath[0];
            $orders = [];
        }
        $cover = $schema !== null && !$aggs && $countPath === null && $distinctPath === null
            ? $this->o1CoverIndex($schema,$e,$exprs,$orders,$s['where'],$access) : null;
        if ($cover !== null) $plan .= ' + COVERING O1';
        $topN = $orders
            && !$aggs
            && !$s['distinct']
            && !($s['subqueryCap'] ?? false)
            && $limit > 0
            && $limit <= 1024
            && $offset <= 1024 - $limit
            ? new TopN($limit + $offset, $orders)
            : null;
        if ($explain) {
            $rows = [[0, 0, 0, $plan]];
            if ($orders && !$aggs)
                $rows[] = [
                    1,
                    0,
                    0,
                    $topN === null ? 'USE TEMP SORT FOR ORDER BY' : 'USE BOUNDED TOP-N SORT FOR ORDER BY'
                ];
            return new Result(['id', 'parent', 'notused', 'detail'], $rows, plan: $plan);
        }
        $outColl = array_map(fn ($x) => $e->collationOf($x), $exprs);
        $source = $countPath !== null ? [] : ($distinctPath !== null
            ? $this->orderedDistinctRows($t,$schema,$distinctPath) : ($mixed
            ? $this->o1MixedRows($t,$schema,$access,$reverse,$cover) : ($cover !== null
            ? $this->o1CoverRows($t,$schema,$cover,$access,$reverse) : ($schema === null
            ? [0 => []] : $this->candidates($t,$schema,$e,$s['where'],$access,$reverse)))));
        $out = [];
        $seen = [];
        $n = 0;
        $acc = [];
        $subBytes = 0;
        $resultBytes = 0;
        $distinctBytes = 0;
        [$at, $acc] = self::aggregateLayout($aggs);
        if ($countPath !== null) {
            $previous = null;
            foreach ($t->range($countPath[1], $countPath[2]) as $key => $_) {
                if (isset($countPath[3])) {
                    // Namespace and index ID precede colon-framed components.
                    $parts = explode(':', $key);
                    $component = $parts[3 + $countPath[3]] ?? null;
                    if ($component === null || $component === '') throw new SqlError('Invalid O1 index key');
                    if ($component === '10' || $component === $previous) continue;
                    $previous = $component;
                }
                ++$acc[$at[0]];
            }
        }
        $pred = $s['where'] === null ? null : $e->compile($s['where']);
        $project = $aggs ? [] : array_map(fn ($x) => $e->compile($x), $exprs);
        foreach ($source as $r) {
            if ($pred !== null && SemanticProfile::truth($pred($r)) !== 1) continue;
            if ($aggs) {
                foreach ($aggs as $i => $call) $this->advStep($acc, $at[$i], $call, $r, $e, $distinctBytes);
                if ($distinctBytes > 33554432) throw new SqlError('SELECT result memory budget');
                if ($firstOnly) break;
                continue;
            }
            if ($limit === 0) break;
            $row = [];
            $rowBytes = 256;
            foreach ($project as $f) {
                $v = $f($r);
                $rowBytes += self::materializedValueBytes($v);
                if ($rowBytes > 33554432) throw new SqlError('SELECT result memory budget');
                $row[] = $v;
            }
            if ($s['distinct'] && $distinctPath === null) {
                $key = $this->distinctKey($row, $outColl);
                if (isset($seen[$key])) continue;
                $resultBytes += strlen($key) + 128;
                if ($resultBytes > 33554432) throw new SqlError('SELECT result memory budget');
                $seen[$key] = true;
            }
            if (!$orders && $n++ < $offset) continue;
            $keys = [];
            foreach ($orders as $k => [$kind, $x, $dir]) {
                $v = SemanticProfile::fold($kind === 'index' ? $row[$x] : $e->value($x, $r), $orderColl[$k]);
                $rowBytes += self::materializedValueBytes($v);
                if ($rowBytes > 33554432) throw new SqlError('SELECT result memory budget');
                $keys[] = $v;
            }
            $topN?->add($row, $keys, $rowBytes);
            if ($topN !== null) continue;
            $resultBytes += $rowBytes;
            if ($resultBytes > 33554432) throw new SqlError('SELECT result memory budget');
            if (
                ($s['subqueryCap'] ?? false)
                    && (
                        count($out) >= 10000
                            || (
                                $subBytes += strlen(Values::encodeRow($row)) + strlen(Values::encodeRow($keys)) + 256
                            ) > 8388608
                    )
            )
                throw new SqlError('Subquery materialization limit');
            $out[] = [$row, $keys];
            if (!$orders && $limit >= 0 && count($out) >= $limit) break;
        }
        if ($aggs) {
            $values = [];
            foreach ($aggs as $i => $call) $values[] = $this->advFinal($call[1], $acc, $at[$i]);
            $row = array_map(fn ($x) => $e->value($this->fillAggregates($x, $values)), $exprs);
            $out = $offset || $limit === 0 ? [] : [[$row, []]];
        } elseif ($topN !== null) {
            $out = array_slice($topN->sorted(), $offset, $limit);
        } elseif ($orders) {
            usort($out, function ($a, $b) use ($orders) {
                foreach ($orders as $i => $o) {
                    $c = Values::compare($a[1][$i], $b[1][$i]);
                    if ($c !== 0) return $c * $o[2];
                }
                return 0;
            });
            $out = array_slice($out, $offset, $limit < 0 ? null : $limit);
        }
        // Declared types for direct projections come from the same snapshot as rows.
        $types = [];
        // As written, sizes included: a view reports the declared types of its columns.
        foreach ($schema['cols'] ?? [] as $c) $types[$c['name']] = $c['typeText'] ?? $c['type'];
        $declared = array_map(
            static fn ($x) => in_array($x[0], ['col', 'qualified'], true)
                ? (
                    $types[$x[$x[0] === 'col' ? 1 : 2]]
                        ?? (in_array($x[$x[0] === 'col' ? 1 : 2], ['rowid', '_rowid_', 'oid'], true) ? 'INTEGER' : null)
                )
                : null,
            $exprs
        );
        return new Result(
            $columns,
            array_column($out, 0),
            plan: $plan,
            declaredTypes: $declared,
            collations: $outColl,
            collated: array_map(fn ($x) => $e->decidesCollation($x), $exprs),
            affinities: array_map(fn ($x) => $e->exprAffinity($x), $exprs)
        );
    }
}

// Legacy PHP type names; native declarations above are authoritative.
