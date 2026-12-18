<?php
declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/GrugletDB.php';
use GrugletDB\Sql\{StatementIR,SQLiteDialect,SemanticProfile,FunctionRegistry,Values,SqlError};
use GrugletDB\MemoryStore;
use function GrugletDB\openSql;
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);}
// Exercise every top-level operation accepted by the current parser.
$cases = [
    'select'=>'SELECT ?3, :x, :x',
    'create'=>'CREATE TABLE t(id INTEGER PRIMARY KEY)',
    'create_view'=>'CREATE VIEW v AS SELECT 1',
    'create_index'=>'CREATE INDEX ix ON t(id)',
    'create_as'=>'CREATE TABLE t AS SELECT 1',
    'alter_rename'=>'ALTER TABLE t RENAME TO u',
    'alter_rename_column'=>'ALTER TABLE t RENAME COLUMN id TO n',
    'alter_drop'=>'ALTER TABLE t DROP COLUMN id',
    'alter_add'=>'ALTER TABLE t ADD COLUMN v TEXT',
    'pragma'=>'PRAGMA table_info(t)',
    'drop_index'=>'DROP INDEX ix',
    'drop_view'=>'DROP VIEW v',
    'drop'=>'DROP TABLE t',
    'insert'=>'INSERT INTO t VALUES(?)',
    'update'=>'UPDATE t SET id=?',
    'delete'=>'DELETE FROM t WHERE id=?',
    'analyze'=>'ANALYZE t',
    'explain'=>'EXPLAIN QUERY PLAN SELECT id FROM t WHERE id=?',
    'begin'=>'BEGIN',
    'savepoint'=>'SAVEPOINT s',
    'release'=>'RELEASE s',
    'commit'=>'COMMIT',
    'rollback'=>'ROLLBACK',
    'rollback_to'=>'ROLLBACK TO s',
];
foreach ($cases as $operation=>$sql) {
    $ast=(new SQLiteDialect())->compile($sql);
    $ir=StatementIR::fromAst($ast);
    ck($ir->executionAst()===$ast && $ir->operation()===$operation && $ast['op']===$operation,'lossless IR');
}
$ast=(new SQLiteDialect())->compile('SELECT ?');
foreach ([['op'=>'unknown'],['slots'=>-1],['slots'=>'1'],['used'=>[0]],['used'=>[1,1]],['named'=>[':x'=>2]]] as $bad) {
    $rejected=false;
    try{StatementIR::fromAst(array_replace($ast,$bad));}catch(SqlError){$rejected=true;}
    ck($rejected,'bad header admitted');
}
foreach ([null,0,1,-1,1.5,'01','abc',true,false] as $v) {
    $normalized=SemanticProfile::normalize($v);
    ck($normalized===Values::normalize($v),'normalization');
    ck(SemanticProfile::truth($normalized)===Values::truth($normalized),'truth');
    ck(SemanticProfile::cast($normalized,'INTEGER')===Values::cast($normalized,'INTEGER'),'cast');
}
ck(SemanticProfile::normalize(true)===1 && SemanticProfile::normalize(false)===0,'boolean normalization');
$rejected=false;
try { SemanticProfile::truth(true); } catch (SqlError) { $rejected=true; }
ck($rejected,'raw boolean rejected by truth');
ck(FunctionRegistry::SCALARS['abs']===[1,1],'scalar metadata');
ck(in_array('count',FunctionRegistry::AGGREGATES,true),'aggregate metadata');
foreach (['lsm-packed','lsm-o1'] as $engine) {
    $db=openSql(new MemoryStore(),$engine,0,0);
    ck($db->query('SELECT CASE WHEN ? THEN 1 ELSE 0 END, CAST(? AS INTEGER)',[true,false])->rows===[[1,0]],'bound boolean normalization');
    $db->execute('CREATE TABLE t(id INTEGER PRIMARY KEY,v TEXT COLLATE NOCASE,n NUMERIC)');
    $db->execute("INSERT INTO t VALUES(1,'ABC',10),(2,'def',20)");
    $sql='SELECT id FROM t WHERE v=? AND n=? ORDER BY id';
    $scan=$db->query($sql,['abc','10'])->rows;
    $db->execute('CREATE INDEX ix ON t(v,n)');
    ck($scan===[[1]] && $db->query($sql,['abc','10'])->rows===$scan,'index/scan agreement');
    $explain=$db->prepare('EXPLAIN QUERY PLAN SELECT id FROM t WHERE id=?');
    ck($explain->operation()==='explain','explain operation');
    $plan=$explain->execute([1]);
    ck($plan->columns===['id','parent','notused','detail'] && count($plan->rows)>0,'explain result');
}
echo "PASS IR and native semantic boundary\n";
