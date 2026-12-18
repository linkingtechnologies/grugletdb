<?php
declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/GrugletDB.php';

use GrugletDB\{MemoryStore, LocalStore};
use GrugletDB\Sql\{SqlDialect, SQLiteDialect, Parser, SqlError};
use function GrugletDB\openSql;

function ck(bool $b, string $msg): void {
    if (!$b) throw new RuntimeException($msg);
}

// A deliberately tiny synthetic frontend, not a claimed vendor dialect.
// No text substitution: the entire exact command is recognized.
final class ProbeDialect implements SqlDialect {
    public int $calls = 0;
    public function name(): string { return 'probe'; }
    public function compile(string $sql): array {
        ++$this->calls;
        return (new SQLiteDialect())->compile($sql === 'PROBE' ? 'SELECT v FROM t ORDER BY id' : $sql);
    }
}
$native = new SQLiteDialect();
foreach (['SELECT ? AS x', 'CREATE TABLE t(id INTEGER PRIMARY KEY)', 'BEGIN', 'ROLLBACK',
          "SELECT 'PROBE' AS s", 'SELECT :n + :n AS v'] as $sql) {
    ck($native->compile($sql) === (new Parser($sql))->parse(), 'default AST changed');
}
foreach ([new MemoryStore(), new LocalStore($argv[1])] as $store) {
    $dialect = new ProbeDialect();
    $db = openSql($store, 'lsm-o1', 0, 0, dialect: $dialect);
    ck($db->dialectName() === 'probe', 'selected frontend');
    $db->execute('CREATE TABLE t(id INTEGER PRIMARY KEY,v TEXT)');
    $stmt = $db->prepare('INSERT INTO t VALUES(?,?)');
    $stmt->execute([1,'a']);
    $db->execute('BEGIN');
    $stmt->execute([2,'b']);
    ck($db->query('PROBE')->rows === [['a'],['b']], 'transaction through frontend');
    $db->execute('ROLLBACK');
    ck($db->query('PROBE')->rows === [['a']], 'rollback and cached frontend');
    $before = $dialect->calls;
    ck($db->query('PROBE')->rows === [['a']] && $dialect->calls === $before, 'cache scoped to connection');
    $db->execute('CREATE VIEW view_t AS SELECT v FROM t');
    $db->execute('ALTER TABLE t RENAME TO renamed');
    ck($db->query('SELECT v FROM view_t')->rows === [['a']], 'native catalog SQL');
    try { $db->query("PROBE\0"); throw new RuntimeException('NUL accepted'); }
    catch (SqlError) {}
    ck($db->query("SELECT 'PROBE' AS s")->rows === [['PROBE']], 'literal preserved');
    $plain = openSql($store, 'lsm-o1', 0, 0);
    ck($plain->dialectName() === 'sqlite', 'default frontend');
    ck($plain->query('SELECT v FROM view_t')->rows === [['a']], 'catalog readable by default');
    try { $plain->query('PROBE'); throw new RuntimeException('probe leaked'); }
    catch (SqlError) {}
}
echo "PASS dialect frontend boundary\n";
