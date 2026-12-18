<?php
// SPDX-License-Identifier: LGPL-3.0-only
declare(strict_types=1);
require_once __DIR__ . '/../../src/GrugletDB.php';
use GrugletDB\{Aes256Gcm, Integrity, LocalStore, MemoryStore};
use GrugletDB\Sql\Values;
use function GrugletDB\{openSql,openDatabase};

function ck(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
foreach (['memory','local','encrypted'] as $profile) {
    $cipher = $profile === 'encrypted' ? new Aes256Gcm(random_bytes(32)) : null;
    $make = fn ($name) => $profile === 'memory' ? new MemoryStore() :
        new LocalStore($argv[1].'/'.$profile.'/'.$name,encryption:$cipher);
    $store = $make('o1');
    $o = openSql($store,'lsm-o1',0,0);
    $l = openSql($make('legacy'),'lsm-o1',0,0);
    foreach ([$o,$l] as $db) {
        $db->execute('CREATE TABLE t(id INTEGER PRIMARY KEY,a,b TEXT,payload TEXT)');
        $db->execute('CREATE INDEX ix ON t(a,b)');
        foreach ([[1,2,'a'],[2,2.0,'b'],[3,null,'c'],[4,-1,'d'],[5,9007199254740993,'e']] as $row)
            $db->execute('INSERT INTO t VALUES(?,?,?,?)',[...$row,str_repeat('x',4096)]);
    }
    $compare = function (bool $analyzed = false) use ($o,$l) {
        foreach ([
            ['SELECT id,a,b FROM t ORDER BY a,b,id LIMIT 10',true],
            ['SELECT id,a,b FROM t WHERE a=2 ORDER BY a,b,id',true],
            ['SELECT id,a,b FROM t WHERE a<2 ORDER BY a,b,id',true],
            ['SELECT id,a,b FROM t WHERE a<=2 ORDER BY a DESC,b DESC,id DESC',true],
            ['SELECT id,a,b FROM t WHERE a BETWEEN -1 AND 2 ORDER BY a,b,id',true],
            ['SELECT id,a,b FROM t WHERE a<NULL ORDER BY a,b,id',true],
            ['SELECT id,a,b FROM t WHERE a>2 AND a<2 ORDER BY a,b,id',true],
            ['SELECT id,b FROM t WHERE a=2 AND b=\'a\' ORDER BY id',!$analyzed],
            ['SELECT id,a,b FROM t WHERE a=2 AND payload=\'missing\' ORDER BY id',false],
            ['SELECT * FROM t ORDER BY a,b,id LIMIT 10',false],
            ['SELECT id,typeof(a) FROM t ORDER BY a,b,id LIMIT 10',false],
        ] as [$q,$fast]) {
            $r=$o->query($q);
            ck($r->rows === $l->query($q)->rows,'rows '.$q);
            ck(str_contains($r->plan,'COVERING O1') === $fast,'plan '.$q.' '.$r->plan);
            if ($analyzed && str_contains($q,"AND b='a'"))
                ck($r->plan === 'SCAN + ORDER ROWID ASC','cost-based scan on tiny analyzed table');
        }
    };
    $compare();
    foreach ([$o,$l] as $db) {
        $db->execute('CREATE UNIQUE INDEX ub ON t(b)');
    }
    foreach (["SELECT id,b FROM t WHERE b='a'","SELECT id,b FROM t WHERE b='missing'"] as $q) {
        $r=$o->query($q);
        ck($r->rows === $l->query($q)->rows,'unique rows '.$q);
        ck(str_contains($r->plan,'SEARCH UNIQUE INDEX') && str_contains($r->plan,'COVERING O1'),'unique plan '.$q);
    }
    foreach ([$o,$l] as $db) {
        $db->execute('DROP INDEX ub');
    }
    foreach ([$o,$l] as $db) {
        $db->beginTransaction();
        $db->execute("UPDATE t SET a=2.0,b='z' WHERE id=1");
        $db->execute('DELETE FROM t WHERE id=2');
    }
    $compare();
    $o->rollBack(); $l->rollBack();
    $compare();
    $db = openDatabase('lsm-o1',$store,0);
    ck(Integrity::check($db)['rows']===5,'integrity');
    $o->execute('ANALYZE t');
    // Simulate one older empty-payload entry; reads must still be correct.
    $t=$db->begin();
    foreach ($t->range('sql:o1:','sql:o1;') as $key=>$raw) {
        ck(str_starts_with($raw,'GRS1'),'typed payload');
        $t->put($key,'');
        break;
    }
    $t->commit();
    $compare(true);
    ck(Integrity::check($db)['rows']===5,'mixed payload integrity');
    $db->compact();
    $compare(true);
    echo "PASS covering O1 $profile\n";
}
