<?php

/** GrugletDB optional ADOdb 5.x driver. LGPL-3.0-only. */
if (!class_exists('ADOConnection') || !class_exists('ADORecordSet')) {
    throw new LogicException('Load the real ADOdb library before the GrugletDB driver.');
}

require_once __DIR__ . '/../../src/Sql.php';
require_once __DIR__ . '/PosqlPagination.php';
require_once __DIR__ . '/TypeMap.php';
require_once __DIR__ . '/SchemaXml.php';

class ADODB_grugletdb extends ADOConnection {
    var $databaseType = 'grugletdb';
    var $dataProvider = 'sqlite'; // as ADOdb's own sqlite3 driver: adoSchema and newDataDictionary() then use ADOdb's SQLite dictionary and <opt platform="sqlite"> options
    var $replaceQuote = "''";
    var $nameQuote = '"';
    var $concat_operator = '||';
    var $hasLimit = true;
    var $hasInsertID = true;
    var $hasAffectedRows = true;
    var $hasTransactions = true;
    var $hasMoveFirst = true;
    var $_bindInputArray = true;
    var $hasGenID = true;
    var $genID = 0;
    var $fmtDate = "'Y-m-d'";
    var $fmtTimeStamp = "'Y-m-d H:i:s'";
    var $sysDate = "date('now','localtime')";
    var $sysTimeStamp = "datetime('now','localtime')";
    var $metaTablesSQL = "SELECT name FROM sqlite_master WHERE type='table' ORDER BY name";
    var $charSet = 'utf8';
    private ?\GrugletDB\ObjectStore $store = null;
    private ?\GrugletDB\Sql\Connection $sequenceConnection = null;
    private ?\GrugletDB\Sql\Connection $grugletConnection = null;
    private ?\Closure $storeFactory = null;
    private string $engine = 'lsm-o1';
    private int $threshold = 32;
    private int $collectEvery = 256;
    private int $grugletErrno = 0;
    private string $grugletError = '';
    private int $lastAffected = 0;
    private ?string $uncertainId = null;

    /** Configure before Connect(). Factory receives the host/path or database argument. */
    public function configureStore(
        callable $factory,
        string $engine = 'lsm-o1',
        int $compactThreshold = 32,
        int $collectEvery = 256
    ): void {
        if ($this->grugletConnection !== null)
            throw new LogicException('Close the connection before configuring a store');
        $this->storeFactory = Closure::fromCallable($factory);
        $this->engine = $engine;
        $this->threshold = $compactThreshold;
        $this->collectEvery = $collectEvery;
    }

    private function conn(): \GrugletDB\Sql\Connection {
        if ($this->grugletConnection === null) throw new \GrugletDB\Sql\SqlError('Not connected');
        return $this->grugletConnection;
    }

    private function clearError(): void {
        $this->grugletErrno = 0;
        $this->grugletError = '';
    }

    private function failure(Throwable $e): false {
        $this->grugletErrno = $e instanceof \GrugletDB\Conflict ? 5 : ($e instanceof \GrugletDB\StorageError ? 10 : 1);
        $this->grugletError = $e->getMessage();
        if ($this->transOff) $this->FailTrans();
        return false;
    }

    private function ensureKnown(): void {
        if ($this->uncertainId !== null) {
            $e = new \GrugletDB\UnknownCommit('Previous commit outcome is unresolved; reconcile before reconnecting.');
            $e->transactionId = $this->uncertainId;
            throw $e;
        }
    }

    private function unknown(\GrugletDB\UnknownCommit $e): never {
        // Never translate an ambiguous commit to a retryable false result.
        $this->uncertainId = $e->transactionId ?? 'unknown';
        $this->failure($e);
        throw $e;
    }

    public function unknownTransactionId(): ?string {
        return $this->uncertainId;
    }

    public function transactionCommitted(string $id): ?bool {
        return $this->conn()->committed($id);
    }

    protected function _connect($argHostname, $argUsername, $argPassword, $argDatabaseName) {
        $this->ensureKnown();
        $this->clearError();
        try {
            if ($this->grugletConnection !== null) $this->_close();
            $path = (string) ($argDatabaseName !== '' ? $argDatabaseName : $argHostname);
            if ($this->storeFactory !== null) $store = ($this->storeFactory)($path);
            elseif ($path === ':memory:') $store = new \GrugletDB\MemoryStore();
            elseif ($path === '') throw new \GrugletDB\Sql\SqlError('Specify a database directory or :memory:');
            else $store = new \GrugletDB\LocalStore($path);
            if (!$store instanceof \GrugletDB\ObjectStore || !$store instanceof \GrugletDB\CommitStore)
                throw new \GrugletDB\Sql\SqlError('Factory must return ObjectStore and CommitStore');
            $this->store = $store;
            $this->grugletConnection = \GrugletDB\openSql($store, $this->engine, $this->threshold, $this->collectEvery);
            // Force a real snapshot read; reject wrong encryption keys/invalid HEAD now.
            $this->grugletConnection->tableNames();
            $this->_connectionID = $this->grugletConnection;
            return true;
        } catch (\GrugletDB\UnknownCommit $e) {
            $this->unknown($e);
        } catch (\Exception $e) {
            $this->grugletConnection = null;
            $this->_connectionID = false;
            return $this->failure($e);
        }
    }

    function _pconnect($argHostname, $argUsername, $argPassword, $argDatabaseName) {
        return $this->_connect($argHostname, $argUsername, $argPassword, $argDatabaseName);
    }

    function _close() {
        if ($this->grugletConnection !== null && $this->grugletConnection->inTransaction())
            $this->grugletConnection->rollBack();
        if ($this->transOff && property_exists($this, '_oldRaiseFn')) $this->raiseErrorFn = $this->_oldRaiseFn;
        $this->grugletConnection = null;
        $this->sequenceConnection = null;
        $this->store = null;
        $this->_connectionID = false;
        $this->transCnt = 0;
        $this->transOff = 0;
        $this->lastAffected = 0;
        return true;
    }

    function Prepare($sql) {
        $this->ensureKnown();
        $this->clearError();
        try {
            if (!is_string($sql)) throw new \GrugletDB\Sql\SqlError('Expected SQL string');
            return [$sql, $this->conn()->prepare($sql), $this->conn()];
        } catch (\Exception $e) {
            return $this->failure($e);
        }
    }

    function releaseStatement(&$stmt) {
        $stmt = false;
        return true;
    }

    function _query($sql, $inputarr = false) {
        $this->ensureKnown();
        $this->clearError();
        $this->lastAffected = 0;
        try {
            $c = $this->conn();
            if (is_string($sql) && ($charset = self::charsetStatement($sql)) !== null) {
                // SET NAMES belongs to MySQL; GrugletDB stores UTF-8 only, so the statement is checked, not run.
                $this->requireUtf8($charset);
                return true;
            }
            $params = $inputarr === false ? [] : $inputarr;
            if (!is_array($params)) throw new \GrugletDB\Sql\SqlError('Expected parameter array');
            if (is_array($sql)) {
                if (!isset($sql[1], $sql[2]) || !$sql[1] instanceof \GrugletDB\Sql\Statement || $sql[2] !== $c)
                    throw new \GrugletDB\Sql\SqlError('Invalid or foreign prepared statement');
                $this->guardSmartTransaction($sql[1]->operation());
                $r = $sql[1]->execute($params);
            } elseif (is_string($sql)) {
                if ($this->transOff) $this->guardSmartTransaction((new \GrugletDB\Sql\Parser($sql))->parse()['op']);
                $r = $c->execute($sql, $params);
            } else throw new \GrugletDB\Sql\SqlError('Expected SQL string or prepared statement');
            $this->transCnt = $c->inTransaction() ? 1 : 0;
            $this->lastAffected = $r->affected;
            return $r->columns === [] ? true : $r;
        } catch (\GrugletDB\UnknownCommit $e) {
            $this->unknown($e);
        } catch (\Exception $e) {
            return $this->failure($e);
        }
    }

    /** The charset of SET NAMES x / SET CHARACTER SET x / SET CHARSET x, or null for any other statement. */
    private static function charsetStatement(string $sql): ?string {
        $pattern = '/\A\s*SET\s+(?:NAMES|CHARACTER\s+SET|CHARSET)\s+(?:\'([^\']*)\'|"([^"]*)"|`([^`]*)`|([A-Za-z0-9_\-]+))'
            . '(?:\s+COLLATE\s+(?:\'[^\']*\'|"[^"]*"|`[^`]*`|[A-Za-z0-9_\-]+))?\s*;?\s*\z/i';
        if (preg_match($pattern, $sql, $m) !== 1) return null;
        return strtolower((string) ($m[1] !== '' ? $m[1] : ($m[2] ?? '') . ($m[3] ?? '') . ($m[4] ?? '')));
    }

    private function requireUtf8(string $charset): void {
        if (!in_array(str_replace(['-', '_'], '', $charset), ['utf8', 'utf8mb3', 'utf8mb4', 'default'], true))
            throw new \GrugletDB\Sql\SqlError('GrugletDB stores UTF-8 only; cannot SET NAMES ' . $charset);
    }

    function SetCharSet($charset_name) {
        $this->clearError();
        try {
            $this->requireUtf8(strtolower((string) $charset_name));
            $this->charSet = (string) $charset_name;
            return true;
        } catch (\Exception $e) {
            return $this->failure($e);
        }
    }

    function GetCharSet() {
        return $this->charSet;
    }

    private function guardSmartTransaction(string $operation): void {
        if ($this->transOff && in_array($operation, ['begin', 'commit', 'rollback'], true))
            throw new \GrugletDB\Sql\SqlError('Use CompleteTrans() to end a smart transaction');
    }

    // Avoid unencrypted ADOdb disk caches, stale reads and bypass of snapshot semantics.
    function CacheExecute($secs2cache, $sql = false, $inputarr = false) {
        return $this->failure(new \GrugletDB\Sql\SqlError('Persistent result cache not supported'));
    }

    function CacheSelectLimit($secs2cache, $sql, $nrows = -1, $offset = -1, $inputarr = false) {
        return $this->failure(new \GrugletDB\Sql\SqlError('Persistent result cache not supported'));
    }

    function CachePageExecute($secs2cache, $sql, $nrows, $page, $inputarr = false) {
        return $this->failure(new \GrugletDB\Sql\SqlError('Persistent result cache not supported'));
    }

    function ErrorMsg() {
        return $this->grugletError;
    }

    function ErrorNo() {
        return $this->grugletErrno;
    }

    protected function _insertID($table = '', $column = '') {
        return $this->grugletConnection?->lastInsertRowId() ?? false;
    }

    function _affectedrows() {
        return $this->lastAffected;
    }

    function StartTrans($errfn = 'ADODB_TransMonitor') {
        $this->ensureKnown();
        if (!$this->transOff && $this->grugletConnection?->inTransaction())
            return $this->failure(
                new \GrugletDB\Sql\SqlError('Cannot start a smart transaction inside an explicit transaction')
            );
        $old = $this->raiseErrorFn;
        try {
            $ok = parent::StartTrans($errfn);
        } catch (\Throwable $e) {
            $this->transOff = 0;
            $this->raiseErrorFn = $old;
            throw $e;
        }
        if (!$ok) {
            $this->transOff = 0;
            $this->raiseErrorFn = $old;
        }
        return $ok;
    }

    function CompleteTrans($autoComplete = true) {
        $this->ensureKnown();
        if (!$this->transOff) return $this->failure(new \GrugletDB\Sql\SqlError('No active smart transaction'));
        return parent::CompleteTrans($autoComplete);
    }

    function BeginTrans() {
        $this->ensureKnown();
        if ($this->transOff) return true;
        $this->clearError();
        try {
            $this->conn()->beginTransaction();
            $this->transCnt = 1;
            return true;
        } catch (\Exception $e) {
            return $this->failure($e);
        }
    }

    function CommitTrans($ok = true) {
        $this->ensureKnown();
        if ($this->transOff) return true;
        if (!$ok) return $this->RollbackTrans();
        $this->clearError();
        try {
            $this->conn()->commit();
            return true;
        } catch (\GrugletDB\UnknownCommit $e) {
            $this->unknown($e);
        } catch (\Exception $e) {
            return $this->failure($e);
        } finally {
            $this->transCnt = $this->grugletConnection?->inTransaction() ? 1 : 0;
        }
    }

    function RollbackTrans() {
        $this->ensureKnown();
        if ($this->transOff) return true;
        $this->clearError();
        try {
            $this->conn()->rollBack();
            return true;
        } catch (\Exception $e) {
            return $this->failure($e);
        } finally {
            $this->transCnt = $this->grugletConnection?->inTransaction() ? 1 : 0;
        }
    }

    function SelectLimit($sql, $nrows = -1, $offset = -1, $inputarr = false, $secs2cache = 0) {
        $this->ensureKnown();
        $this->clearError();
        try {
            if ($secs2cache)
                throw new \GrugletDB\Sql\SqlError('ADOdb persistent result cache not supported by this driver');
            $nrows = (int) $nrows;
            $offset = max(0, (int) $offset);
            if ($nrows < -1 || $nrows > 2147483647 || $offset > 2147483647)
                throw new \GrugletDB\Sql\SqlError('Pagination bounds exceeded');
            $ast = (new \GrugletDB\Sql\Parser($sql))->parse();
            if ($ast['op'] !== 'select' || $ast['limit'] !== null)
                throw new \GrugletDB\Sql\SqlError('SelectLimit requires SELECT without existing LIMIT');
            $sql = rtrim($sql);
            if (str_ends_with($sql, ';')) $sql = substr($sql, 0, -1);
            return $this->Execute(
                \GrugletDB\Adodb\PosqlPagination::modifyLimitQuery($sql . "\n", $offset, $nrows),
                $inputarr
            );
        } catch (\GrugletDB\UnknownCommit $e) {
            $this->unknown($e);
        } catch (\Exception $e) {
            return $this->failure($e);
        }
    }

    function MetaTables($ttype = false, $showSchema = false, $mask = false) {
        $this->ensureKnown();
        $this->clearError();
        try {
            if ($ttype !== false && $ttype !== '' && !in_array(strtoupper((string) $ttype), ['TABLE', 'TABLES'], true))
                return [];
            $names = $this->conn()->tableNames();
            if ($mask !== false && $mask !== '') {
                $p = str_replace(['%', '_'], ['.*', '.'], preg_quote((string) $mask, '~'));
                $names = array_values(array_filter($names, fn ($n) => preg_match('~\A' . $p . '\z~iD', $n)));
            }
            return $names;
        } catch (\Exception $e) {
            return $this->failure($e);
        }
    }

    function MetaColumns($table, $normalize = true) {
        $this->ensureKnown();
        $this->clearError();
        try {
            $out = [];
            $s = $this->conn()->tableMetadata((string) $table);
            foreach ($s['columns'] as $c) {
                $f = new ADOFieldObject();
                $f->name = (string) ($c['label'] ?? $c['name']);
                [$base, $len, $scale] = \GrugletDB\Adodb\TypeMap::parse((string) ($c['typeText'] ?? $c['type']));
                $f->type = $base;
                $f->max_length = $len;
                $f->not_null = $c['notnull'];
                $f->primary_key = in_array($c['name'], $s['primaryKeyColumns'], true);
                $f->auto_increment = $c['pk'];
                $f->default_value = $c['default'] instanceof \GrugletDB\Sql\Blob ? $c['default']->bytes : $c['default'];
                $f->has_default = $c['default'] !== null || isset($c['defaultExpr']);
                // ADOdb hands defaults over as text, as SQLite's PRAGMA table_info does.
                if (is_int($f->default_value) || is_float($f->default_value))
                    $f->default_value = \GrugletDB\Sql\Values::text($f->default_value);
                if (isset($c['defaultExpr'])) $f->default_value = $c['defaultText'] ?? null;
                $f->scale = $scale;
                // ADOdb's convention: numeric keys when the global fetch mode is ADODB_FETCH_NUM, upper-case names otherwise.
                if ((int) ($GLOBALS['ADODB_FETCH_MODE'] ?? 0) === ADODB_FETCH_NUM) $out[] = $f;
                else $out[strtoupper($f->name)] = $f;
            }
            return $out;
        } catch (\Exception $e) {
            return $this->failure($e);
        }
    }

    function MetaPrimaryKeys($table, $owner = false) {
        $this->ensureKnown();
        $this->clearError();
        try {
            $s = $this->conn()->tableMetadata((string) $table);
            $label = [];
            foreach ($s['columns'] as $c) $label[$c['name']] = (string) ($c['label'] ?? $c['name']);
            $keys = array_map(fn ($n) => $label[$n] ?? $n, $s['primaryKeyColumns']);
            return $keys === [] ? false : $keys;
        } catch (\Exception $e) {
            return $this->failure($e);
        }
    }

    function MetaIndexes($table, $primary = false, $owner = false) {
        $this->ensureKnown();
        $this->clearError();
        try {
            $s = $this->conn()->tableMetadata((string) $table);
            $out = [];
            $labels = [];
            foreach ($s['columns'] as $c) $labels[$c['name']] = (string) ($c['label'] ?? $c['name']);
            foreach ($s['indexes'] as $i)
                $out[$i['name']] = [
                    'unique' => $i['unique'],
                    'columns' => array_map(fn ($n) => $labels[$n] ?? $n, $i['columns'])
                ];
            if ($primary && $s['primaryKeyColumns'])
                $out['PRIMARY'] = [
                    'unique' => true,
                    'columns' => array_map(fn ($n) => $labels[$n] ?? $n, $s['primaryKeyColumns'])
                ];
            return $out;
        } catch (\Exception $e) {
            return $this->failure($e);
        }
    }

    function metaForeignKeys($table, $owner = '', $upper = false, $associative = false) {
        $this->ensureKnown();
        $this->clearError();
        try {
            $out = [];
            $assoc = $associative
                || $this->fetchMode === ADODB_FETCH_ASSOC
                || ($GLOBALS['ADODB_FETCH_MODE'] ?? null) === ADODB_FETCH_ASSOC;
            $s = $this->conn()->tableMetadata((string) $table);
            $labels = [];
            foreach ($s['columns'] as $c) $labels[$c['name']] = (string) ($c['label'] ?? $c['name']);
            foreach ($s['foreignKeys'] as $fk) {
                $parent = $upper ? strtoupper($fk['table']) : $fk['table'];
                $column = $labels[$fk['column']] ?? $fk['column'];
                $target = $fk['parentLabel'] ?? $fk['parent'];
                if ($assoc) $out[$parent][$column] = $target;
                else $out[$parent][] = $column . '=' . $target;
            }
            return $out;
        } catch (\Exception $e) {
            return $this->failure($e);
        }
    }

    function MetaType($t, $len = -1, $fieldobj = false) {
        if (is_object($t)) {
            $fieldobj = $t;
            $t = $fieldobj->type;
            $len = $fieldobj->max_length ?? -1;
        }
        $t = strtoupper((string) $t);
        if (isset($this->customActualTypes[$t])) return $this->customActualTypes[$t];
        return \GrugletDB\Adodb\TypeMap::meta($t, (int) $len);
    }

    /** XML schema (ADOdb xmlschema 0.3 layout) of the whole database, without the ADOdb library. */
    function ExtractSchema($indent = '  ', $prefix = '') {
        $this->ensureKnown();
        $this->clearError();
        try {
            return \GrugletDB\Adodb\SchemaXml::extract($this->conn(), (string) $indent, (string) $prefix);
        } catch (\Exception $e) {
            return $this->failure($e);
        }
    }

    /** Run the CREATE statements of an xmlschema document in one transaction. */
    function CreateFromSchema($xml) {
        $this->ensureKnown();
        $this->clearError();
        try {
            $sql = \GrugletDB\Adodb\SchemaXml::createSql((string) $xml);
            $c = $this->conn();
            $own = !$c->inTransaction();
            if ($own) $c->beginTransaction();
            try {
                foreach ($sql as $statement) $c->execute($statement);
                if ($own) $c->commit();
            } catch (\Throwable $e) {
                if ($own && $c->inTransaction()) $c->rollBack();
                throw $e;
            }
            return true;
        } catch (\GrugletDB\UnknownCommit $e) {
            $this->unknown($e);
        } catch (\Exception $e) {
            return $this->failure($e);
        }
    }

    /** The GrugletDB data dictionary (ADOdb's NewDataDictionary() looks for it by driver name). */
    function NewDataDictionary() {
        if (!class_exists('ADODB_DataDict', false))
            throw new LogicException('Load adodb-datadict.inc.php before asking for a data dictionary.');
        require_once __DIR__ . '/datadict-grugletdb.inc.php';
        $d = new ADODB2_grugletdb();
        $d->dataProvider = $this->dataProvider;
        $d->connection = $this;
        $d->upperName = 'GRUGLETDB';
        $d->quote = $this->nameQuote;
        $d->serverInfo = $this->ServerInfo();
        return $d;
    }

    // ---- sequences -------------------------------------------------------------------------

    private function sequenceName(string $name): string {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/D', $name) !== 1)
            throw new \GrugletDB\Sql\SqlError('Invalid sequence name');
        return '"' . $name . '"';
    }

    /**
     * Sequences live in their own tables, changed on a second connection to the same store, so a rollback of the
     * caller's transaction never hands the same number out twice. Competing writers are serialised by the commit
     * check: the loser retries.
     */
    private function sequence(callable $work): mixed {
        if ($this->store === null) throw new \GrugletDB\Sql\SqlError('Not connected');
        $this->sequenceConnection ??= \GrugletDB\openSql($this->store, $this->engine, $this->threshold, $this->collectEvery);
        $c = $this->sequenceConnection;
        for ($attempt = 0; $attempt < 100; $attempt++) {
            try {
                $c->beginTransaction();
                try {
                    $result = $work($c);
                    $c->commit();
                    return $result;
                } catch (\Throwable $e) {
                    if ($c->inTransaction()) $c->rollBack();
                    throw $e;
                }
            } catch (\GrugletDB\Conflict) {
                usleep(random_int(200, 2000) * min(1 + $attempt, 20));
            }
        }
        throw new \GrugletDB\Sql\SqlError('Sequence is too contended');
    }

    private function sequenceExists(\GrugletDB\Sql\Connection $c, string $name): bool {
        return in_array(strtolower($name), array_map('strtolower', $c->tableNames()), true);
    }

    function CreateSequence($seqname = 'adodbseq', $startID = 1) {
        $this->ensureKnown();
        $this->clearError();
        try {
            $q = $this->sequenceName((string) $seqname);
            $start = (int) $startID;
            $this->sequence(function ($c) use ($q, $seqname, $start) {
                if ($this->sequenceExists($c, (string) $seqname))
                    throw new \GrugletDB\Sql\SqlError('Sequence or table already exists: ' . $seqname);
                $c->execute("CREATE TABLE $q (id INTEGER)");
                $c->execute("INSERT INTO $q VALUES (?)", [$start - 1]);
            });
            return true;
        } catch (\GrugletDB\UnknownCommit $e) {
            $this->unknown($e);
        } catch (\Exception $e) {
            return $this->failure($e);
        }
    }

    function DropSequence($seqname = 'adodbseq') {
        $this->ensureKnown();
        $this->clearError();
        try {
            $q = $this->sequenceName((string) $seqname);
            $this->sequence(function ($c) use ($q, $seqname) {
                if (!$this->sequenceExists($c, (string) $seqname))
                    throw new \GrugletDB\Sql\SqlError('No such sequence: ' . $seqname);
                $c->execute("DROP TABLE $q");
            });
            return true;
        } catch (\GrugletDB\UnknownCommit $e) {
            $this->unknown($e);
        } catch (\Exception $e) {
            return $this->failure($e);
        }
    }

    /** The next number of the sequence, created on first use; the first number is $startID. */
    function GenID($seqname = 'adodbseq', $startID = 1) {
        $this->ensureKnown();
        $this->clearError();
        try {
            $q = $this->sequenceName((string) $seqname);
            $start = (int) $startID;
            $id = $this->sequence(function ($c) use ($q, $seqname, $start) {
                if (!$this->sequenceExists($c, (string) $seqname)) {
                    $c->execute("CREATE TABLE $q (id INTEGER)");
                    $c->execute("INSERT INTO $q VALUES (?)", [$start - 1]);
                }
                $c->execute("UPDATE $q SET id = id + 1");
                $rows = $c->query("SELECT id FROM $q")->rows;
                if (count($rows) !== 1 || !is_int($rows[0][0]))
                    throw new \GrugletDB\Sql\SqlError('Not a sequence table: ' . $seqname);
                return $rows[0][0];
            });
            $this->genID = $id;
            return $id;
        } catch (\GrugletDB\UnknownCommit $e) {
            $this->unknown($e);
        } catch (\Exception $e) {
            return $this->failure($e);
        }
    }

    /**
     * Takes $count consecutive numbers of the sequence in one commit and returns the first one, or false. For
     * bulk loads: reserve before BeginTrans(), then the transaction never has to ask for a number. Numbers that
     * are not used are lost, as after a rollback.
     */
    function GenIDBlock($seqname, $count, $startID = 1) {
        $this->ensureKnown();
        $this->clearError();
        try {
            $q = $this->sequenceName((string) $seqname);
            $start = (int) $startID;
            $count = (int) $count;
            if ($count < 1) throw new \GrugletDB\Sql\SqlError('A sequence block needs at least one number');
            $last = $this->sequence(function ($c) use ($q, $seqname, $start, $count) {
                if (!$this->sequenceExists($c, (string) $seqname)) {
                    $c->execute("CREATE TABLE $q (id INTEGER)");
                    $c->execute("INSERT INTO $q VALUES (?)", [$start - 1]);
                }
                $c->execute("UPDATE $q SET id = id + ?", [$count]);
                $rows = $c->query("SELECT id FROM $q")->rows;
                if (count($rows) !== 1 || !is_int($rows[0][0]))
                    throw new \GrugletDB\Sql\SqlError('Not a sequence table: ' . $seqname);
                return $rows[0][0];
            });
            $this->genID = $last;
            return $last - $count + 1;
        } catch (\GrugletDB\UnknownCommit $e) {
            $this->unknown($e);
        } catch (\Exception $e) {
            return $this->failure($e);
        }
    }

    // ---- dates -----------------------------------------------------------------------------

    /** $d as 'Y-m-d' / 'Y-m-d H:i:s' text, null for an empty value. SQLite compares dates as text, so the layout is fixed. */
    private function formatDate(mixed $d, bool $time): ?string {
        $format = $time ? 'Y-m-d H:i:s' : 'Y-m-d';
        if ($d === null || $d === false || $d === '') return null;
        if ($d instanceof \DateTimeInterface) return $d->format($format);
        if (is_string($d)) {
            $d = trim($d);
            if (strcasecmp($d, 'null') === 0) return null;
            if (strlen($d) >= 2 && $d[0] === "'" && $d[-1] === "'") $d = substr($d, 1, -1);
            if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?)?\z/D', $d, $m) === 1) {
                if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1]))
                    throw new \GrugletDB\Sql\SqlError('Invalid date: ' . $d);
                $h = (int) ($m[4] ?? 0);
                $i = (int) ($m[5] ?? 0);
                $s = (int) ($m[6] ?? 0);
                if ($h > 23 || $i > 59 || $s > 59) throw new \GrugletDB\Sql\SqlError('Invalid time: ' . $d);
                return $time ? sprintf('%04d-%02d-%02d %02d:%02d:%02d', $m[1], $m[2], $m[3], $h, $i, $s)
                    : sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
            }
            if (preg_match('/\A\d{14}\z/D', $d) === 1) $parsed = \DateTimeImmutable::createFromFormat('YmdHis', $d);
            elseif (preg_match('/\A-?\d+\z/D', $d) === 1) $d = (int) $d;
            else {
                try {
                    $parsed = new \DateTimeImmutable($d);
                } catch (\Exception) {
                    throw new \GrugletDB\Sql\SqlError('Invalid date/time: ' . $d);
                }
            }
            if (isset($parsed)) {
                if ($parsed === false) throw new \GrugletDB\Sql\SqlError('Invalid date/time');
                return $parsed->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format($format);
            }
        }
        if (is_float($d) && floor($d) === $d) $d = (int) $d;
        if (!is_int($d)) throw new \GrugletDB\Sql\SqlError('Invalid date/time value');
        return (new \DateTimeImmutable('@' . $d))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format($format);
    }

    private function dateValue(mixed $d, bool $time): string | false | null {
        $this->clearError();
        try {
            return $this->formatDate($d, $time);
        } catch (\Exception $e) {
            return $this->failure($e);
        }
    }

    /** Value to bind for a date: text like 2024-03-15, or null (SQL NULL) when empty. */
    function BindDate($d) {
        return $this->dateValue($d, false);
    }

    /** Value to bind for a timestamp: text like 2024-03-15 13:45:10, which SQLite's date functions read back. */
    function BindTimeStamp($d) {
        return $this->dateValue($d, true);
    }

    function DBDate($d, $isfld = false) {
        if ($isfld) return $d;
        $v = $this->dateValue($d, false);
        return $v === null ? 'null' : ($v === false ? false : "'" . $v . "'");
    }

    function DBTimeStamp($ts, $isfld = false) {
        if ($isfld) return $ts;
        $v = $this->dateValue($ts, true);
        return $v === null ? 'null' : ($v === false ? false : "'" . $v . "'");
    }

    function ServerInfo() {
        return [
            'version' => trim(file_get_contents(__DIR__ . '/../../VERSION')),
            'description' => 'GrugletDB (experimental)'
        ];
    }

    /**
     * ADOdb's portable date format as a SQL expression over strftime(). Supported letters: Y (also y, as
     * ADOdb's SQLite driver does), m, d (also D), H, h, i, s, A (also a), Q and w; a backslash escapes the next
     * character and anything else is copied.
     */
    function SQLDate($fmt, $col = false) {
        $c = $col ? $col : "'now'";
        $f = fn (string $s) => "strftime('" . $s . "'," . $c . ')';
        $parts = [];
        $literal = '';
        $flush = function () use (&$parts, &$literal) {
            if ($literal !== '') $parts[] = $this->qstr($literal);
            $literal = '';
        };
        for ($i = 0, $n = strlen($fmt); $i < $n; ++$i) {
            $ch = $fmt[$i];
            $expr = match ($ch) {
                'Y', 'y' => $f('%Y'),
                'm' => $f('%m'),
                'd', 'D' => $f('%d'),
                'H' => $f('%H'),
                'h' => "printf('%02d',(CAST(" . $f('%H') . ' AS INTEGER)+11)%12+1)', // SQLite 3.40 has no %I
                'i' => $f('%M'),
                's' => $f('%S'),
                'w' => $f('%w'),
                'A', 'a' => "CASE WHEN CAST(" . $f('%H') . " AS INTEGER)<12 THEN 'AM' ELSE 'PM' END",
                'Q', 'q' => '((CAST(' . $f('%m') . ' AS INTEGER)+2)/3)',
                default => null
            };
            if ($ch === '\\' && $i + 1 < $n) {
                $literal .= $fmt[++$i];
            } elseif ($expr === null) {
                $literal .= $ch;
            } else {
                $flush();
                $parts[] = $expr;
            }
        }
        $flush();
        return $parts === [] ? "''" : '(' . implode(' || ', $parts) . ')';
    }

    function Param($name, $type = 'C') {
        return '?';
    }
}

class ADORecordSet_grugletdb extends ADORecordSet {
    var $databaseType = 'grugletdb';
    var $canSeek = true;
    private int $next = 0;

    function __construct($queryID, $mode = false) {
        parent::__construct($queryID, $mode);
        if ($mode === false) $mode = $GLOBALS['ADODB_FETCH_MODE'];
        $this->fetchMode = $this->adodbFetchMode = $mode;
    }

    function _initrs() {
        $this->_numOfRows = count($this->_queryID->rows);
        $this->_numOfFields = count($this->_queryID->columns);
    }

    function _seek($row) {
        if ($row < 0 || $row >= $this->_numOfRows) return false;
        $this->next = (int) $row;
        return true;
    }

    function _fetch() {
        $row = $this->_queryID->rows[$this->next++] ?? null;
        if ($row === null) {
            $this->fields = false;
            return false;
        }
        $row = array_map(static fn ($v) => $v instanceof \GrugletDB\Sql\Blob ? $v->bytes : $v, $row);
        $mode = $this->fetchMode;
        if ($mode === ADODB_FETCH_NUM) {
            $this->fields = $row;
            return true;
        }
        $assoc = array_combine($this->_queryID->columns, $row);
        if (
            defined('ADODB_ASSOC_CASE')
                && defined('ADODB_ASSOC_CASE_NATIVE')
                && ADODB_ASSOC_CASE !== ADODB_ASSOC_CASE_NATIVE
        )
            $assoc = array_change_key_case($assoc, ADODB_ASSOC_CASE);
        $this->fields = $mode === ADODB_FETCH_ASSOC ? $assoc : $row + $assoc;
        return true;
    }

    function FetchField($fieldOffset = -1) {
        $i = max(0, (int) $fieldOffset);
        if (!$this->_queryID instanceof \GrugletDB\Sql\Result || !isset($this->_queryID->columns[$i])) return false;
        $f = new ADOFieldObject();
        $f->name = $this->_queryID->columns[$i];
        $f->max_length = -1;
        $f->type = $this->_queryID->declaredTypes[$i] ?? '';
        if (array_key_exists($i, $this->_queryID->declaredTypes) && $this->_queryID->declaredTypes[$i] !== null)
            return $f;
        // Runtime values are dynamic in SQLite; infer only from first non-null result.
        foreach ($this->_queryID->rows as $r) {
            if ($r[$i] !== null) {
                $f->type = strtoupper(\GrugletDB\Sql\Values::type($r[$i]));
                break;
            }
        }
        return $f;
    }

    function MetaType($t, $len = -1, $fieldobj = false) {
        return $this->connection
            ? $this->connection->MetaType($t, $len, $fieldobj)
            : parent::MetaType($t, $len, $fieldobj);
    }

    function fields($colname) {
        $columns = $this->_queryID->columns ?? [];
        foreach ($columns as $i => $c)
            if (strcasecmp($c, (string) $colname) === 0) {
                if ($this->fetchMode === ADODB_FETCH_NUM || $this->fetchMode === ADODB_FETCH_BOTH)
                    return $this->fields[$i] ?? null;
                foreach ((array) $this->fields as $k => $v) if (strcasecmp((string) $k, $c) === 0) return $v;
            }
        return null;
    }

    function _close() {
        $this->_queryID = false;
        $this->fields = false;
        $this->EOF = true;
        return true;
    }
}
