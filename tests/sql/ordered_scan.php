<?php
// SPDX-License-Identifier: LGPL-3.0-only
declare(strict_types=1);
require_once __DIR__ . '/../../src/GrugletDB.php';
use GrugletDB\{Aes256Gcm, LocalStore, MemoryStore};
use function GrugletDB\openSql;
function ck(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
foreach (['memory','local','encrypted'] as $profile) {
    $cipher = $profile === 'encrypted' ? new Aes256Gcm(random_bytes(32)) : null;
    $make = fn ($name) => $profile === 'memory' ? new MemoryStore() :
        new LocalStore($argv[1].'/'.$profile.'/'.$name, encryption: $cipher);
    $o = openSql($make('o1'), 'lsm-o1', 0, 0);
    $l = openSql($make('legacy'), 'lsm-o1', 0, 0);
    foreach ([$o,$l] as $db) {
        $db->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, v NUMERIC, label TEXT, active INTEGER)');
        $db->execute('CREATE INDEX iv ON t(v)');
        $db->execute('CREATE INDEX ic ON t(v,label)');
        $db->execute('CREATE INDEX iname ON t(label COLLATE NOCASE)');
        $db->beginTransaction();
        for ($i=-40;$i<=40;$i++)
            $db->execute('INSERT INTO t VALUES(?,?,?,?)',[$i,$i%7===0?null:($i%11),chr(65+abs($i)%5),abs($i)%3]);
        $db->execute("INSERT INTO t VALUES(100,9007199254740993,'x',1)");
        $db->execute("INSERT INTO t VALUES(101,9007199254740992,'x',1)");
        $db->commit();
    }
    foreach ([
        'SELECT id,v FROM t ORDER BY v,id LIMIT 13',
        'SELECT id,v FROM t ORDER BY v DESC,id DESC LIMIT 17 OFFSET 2',
        'SELECT id,v,label FROM t WHERE active=1 ORDER BY v,label,id LIMIT 12 OFFSET 4',
        'SELECT id,v,label FROM t WHERE v>=-5 ORDER BY v DESC,label DESC,id DESC LIMIT 15',
        'SELECT id,v,label FROM t WHERE v<4 ORDER BY v,label,id LIMIT 15',
        'SELECT id,v,label FROM t WHERE v BETWEEN -5 AND 4 ORDER BY v,label,id LIMIT 15',
        'SELECT id,v,label FROM t WHERE v=2 ORDER BY label,id LIMIT 15',
        'SELECT v AS price,id FROM t ORDER BY price,id LIMIT 8',
        'SELECT id,v FROM t ORDER BY 2,1 LIMIT 8',
        'SELECT id,v FROM t WHERE v=2 ORDER BY v,id LIMIT 8',
        'SELECT id,v FROM t ORDER BY v,id',
        'SELECT id,v FROM t ORDER BY v DESC,id ASC LIMIT 8',
        'SELECT id,v FROM t ORDER BY v ASC,id DESC LIMIT 17 OFFSET 2',
        'SELECT id,v,label FROM t WHERE active=1 ORDER BY v DESC,label DESC,id ASC LIMIT 15',
        'SELECT id,v,label FROM t WHERE v=2 ORDER BY label ASC,id DESC LIMIT 15',
        'SELECT id,v FROM t WHERE v BETWEEN -3 AND 4 ORDER BY v,id LIMIT 11',
        'SELECT id,v FROM t WHERE v>2 AND v<5 ORDER BY v DESC,id DESC LIMIT 8',
        'SELECT id,v FROM t WHERE v=2 ORDER BY id LIMIT 8',
    ] as $q) {
        $actual = $o->query($q);
        ck($actual->rows === $l->query($q)->rows, 'ordered rows: '.$q);
        ck(str_contains($actual->plan,'ORDER O1'), 'ordered plan: '.$q);
        $detail = $o->query('EXPLAIN QUERY PLAN '.$q)->rows;
        ck(count($detail)===1 && str_contains($detail[0][3],'ORDER O1'), 'no temporary sort');
    }
    foreach ([
        'SELECT id,v FROM t ORDER BY v DESC,label ASC,id ASC LIMIT 8',
        'SELECT id,v FROM t ORDER BY v+0,id LIMIT 8',
        'SELECT id,label FROM t ORDER BY label COLLATE NOCASE,id LIMIT 8',
        'SELECT DISTINCT v FROM t ORDER BY v LIMIT 8',
        'SELECT id,random() FROM t ORDER BY v,id LIMIT 8',
    ] as $q) {
        ck(!str_contains($o->query($q)->plan,'ORDER O1'), 'fallback: '.$q);
    }
    foreach ([
        'SELECT v FROM t ORDER BY v LIMIT 8',
        'SELECT v FROM t ORDER BY v DESC LIMIT 8 OFFSET 3',
        'SELECT v,label FROM t ORDER BY v,label LIMIT 15',
        'SELECT v FROM t ORDER BY v',
    ] as $q) {
        $actual = $o->query($q);
        ck($actual->rows === $l->query($q)->rows, 'ordered values: '.$q);
        ck(str_contains($actual->plan,'ORDER O1'), 'prefix plan: '.$q);
    }
    $o->beginTransaction();
    $l->beginTransaction();
    foreach ([$o,$l] as $db) {
        $db->execute('UPDATE t SET v=-100 WHERE id=2');
        $db->execute('DELETE FROM t WHERE id=-11');
        $db->execute("INSERT INTO t VALUES(102,-200,'a',1)");
    }
    $q='SELECT id,v FROM t ORDER BY v,id LIMIT 20';
    ck($o->query($q)->rows === $l->query($q)->rows, 'transaction overlay');
    $o->rollBack(); $l->rollBack();
    ck($o->query($q)->rows === $l->query($q)->rows, 'rollback');
    echo "PASS O1 ordered scan $profile\n";
}
