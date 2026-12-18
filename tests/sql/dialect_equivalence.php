<?php
declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/GrugletDB.php';
use GrugletDB\{LocalStore,MemoryStore};
use GrugletDB\Sql\{SQLiteDialect,MySQLDialect,SqlError,StatementIR};
use function GrugletDB\openSql;
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);}
$native=new SQLiteDialect();$alternate=new MySQLDialect();
foreach ([
    'SELECT ? AS v','SELECT CASE WHEN ? THEN 1 ELSE 0 END',
    'SELECT id FROM t ORDER BY id LIMIT ?,?',
    'SELECT id FROM t ORDER BY id LIMIT ? OFFSET ?',
    'CREATE TABLE t(id INTEGER PRIMARY KEY,v TEXT)',
    'CREATE INDEX ix ON t(v)','INSERT INTO t VALUES(?,?)',
    'UPDATE t SET v=? WHERE id=?','DELETE FROM t WHERE id=?',
    'CREATE VIEW vv AS SELECT id,v FROM t','SAVEPOINT s',
    'ROLLBACK TO s','RELEASE s','COMMIT','ROLLBACK',
    "SELECT 'START TRANSACTION','IGNORE','a''b'",
] as $sql) {
    $left=StatementIR::fromAst($native->compile($sql));
    $right=StatementIR::fromAst($alternate->compile($sql));
    ck($left->executionAst()===$right->executionAst(),'shared AST: '.$sql);
}
ck($native->compile('BEGIN')===$alternate->compile('START /* gap */ TRANSACTION'),'transaction lowering');
foreach (['lsm-packed','lsm-o1'] as $engine) {
    $dir=$argv[1].'-'.$engine;
    foreach (['memory','local'] as $kind) {
        $store=$kind==='memory'?new MemoryStore():new LocalStore($dir);
        $a=openSql($store,$engine,0,0,dialect:$alternate);
        $a->execute('CREATE TABLE t(id INTEGER PRIMARY KEY,v TEXT COLLATE NOCASE,n NUMERIC)');
        $a->execute('CREATE INDEX ix ON t(v,n)');
        $a->execute('INSERT INTO t VALUES(?,?,?),(?,?,?),(?,?,?)',[1,'ABC',10,2,'def',20,3,'ghi',null]);
        $a->execute('CREATE VIEW vv AS SELECT id,v,n FROM t');
        $a->execute('START TRANSACTION');
        $a->execute('SAVEPOINT s');
        $a->execute('UPDATE t SET v=? WHERE id=?',['discarded',1]);
        $a->execute('ROLLBACK TO s');
        $a->execute('RELEASE s');
        $a->execute('UPDATE t SET n=? WHERE id=?',[30,2]);
        $a->execute('COMMIT');
        unset($a);
        if($kind==='local')$store=new LocalStore($dir);
        $b=openSql($store,$engine,0,0,dialect:$native);
        ck($b->query('SELECT id,v,n FROM vv ORDER BY id')->rows===[[1,'ABC',10],[2,'def',30],[3,'ghi',null]],'native reopen');
        $b->execute('BEGIN');
        $b->execute('DELETE FROM t WHERE id=?',[3]);
        $b->execute('INSERT INTO t VALUES(?,?,?)',[4,'XYZ',40]);
        $b->execute('COMMIT');
        unset($b);
        if($kind==='local')$store=new LocalStore($dir);
        $a=openSql($store,$engine,0,0,dialect:$alternate);
        $b=openSql($store,$engine,0,0,dialect:$native);
        foreach ([
            ['SELECT id,v,n FROM vv ORDER BY id',[],[[1,'ABC',10],[2,'def',30],[4,'XYZ',40]]],
            ['SELECT id FROM t WHERE v=? AND n=?',['abc','10'],[[1]]],
            ['SELECT id FROM t ORDER BY id LIMIT ?,?',[1,1],[[2]]],
            ['SELECT count(*),sum(n) FROM t',[],[[3,80]]],
        ] as [$sql,$params,$expected]) {
            $l=$a->query($sql,$params);$r=$b->query($sql,$params);
            ck($l->rows===$expected && $l->rows===$r->rows && $l->columns===$r->columns,'cross frontend result: '.$sql);
        }
        foreach ([$a,$b] as $db) {
            $failed=false;
            try{$db->execute('INSERT INTO t VALUES(?,?,?)',[1,'duplicate',1]);}catch(SqlError){$failed=true;}
            ck($failed && !$db->inTransaction(),'constraint failure');
            ck($db->query('SELECT count(*) FROM t')->rows===[[3]],'failed write atomicity');
        }
        unset($a,$b,$store);
    }
}
echo "PASS dialect equivalence and persistent interoperability\n";
