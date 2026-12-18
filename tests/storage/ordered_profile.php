<?php
// SPDX-License-Identifier: LGPL-3.0-only
declare(strict_types=1);
require_once __DIR__ . '/../../src/GrugletDB.php';
use GrugletDB\{Aes256Gcm, BackupRepository, Codec, Integrity, LocalStore, MemoryStore, StorageError};
use GrugletDB\Sql\SqlError;
use function GrugletDB\{openDatabase, openSql};
function ck(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
foreach (['memory','local','encrypted'] as $profile) {
    $cipher = $profile === 'encrypted' ? new Aes256Gcm(random_bytes(32)) : null;
    $make = fn ($name) => $profile === 'memory' ? new MemoryStore() :
        new LocalStore($argv[1].'/'.$profile.'/'.$name, encryption: $cipher);
    $store = $make('source');
    $sql = openSql($store, compactThreshold: 0, collectEvery: 0);
    $sql->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, v NUMERIC UNIQUE, label TEXT)');
    $sql->execute('CREATE INDEX ix ON t(v,label)');
    foreach ([[1,-9,'z'],[2,2,'a'],[3,9007199254740993,'b'],[4,null,'c'],[5,null,'d']] as $row)
        $sql->execute('INSERT INTO t VALUES(?,?,?)', $row);
    ck($sql->query('SELECT id FROM t WHERE v=?',[9007199254740993])->rows === [[3]], 'exact lookup');
    try {
        $sql->execute("INSERT INTO t VALUES(6,2.0,'duplicate')");
        throw new RuntimeException('unique guard missing');
    } catch (SqlError $e) { ck(str_contains($e->getMessage(),'UNIQUE'), 'unique guard'); }
    $sql->beginTransaction();
    $sql->execute('UPDATE t SET v=8 WHERE id=2');
    $sql->rollBack();
    ck($sql->query('SELECT id FROM t WHERE v=2')->rows === [[2]],'rollback');
    $sql->execute('UPDATE t SET v=8 WHERE id=2');
    $sql->execute('DELETE FROM t WHERE id=4');
    $sql->execute('ANALYZE t');
    $db = openDatabase('lsm-o1',$store,0);
    ck($db->groupCommit,'O1 group commit enabled');
    if ($store instanceof LocalStore) {
        ck($store->compactionByteBudget()===8388608,'default byte budget');
        ck($store->groupMetrics['transactions_published']>0,'default group publication');
    }
    $head = $store->head();
    $m = Codec::decode($store->get($head));
    ck($m['format'] === 4 && $m['sql_index_format'] === 'O1','epoch');
    ck(Integrity::check($db)['rows'] === 4,'integrity');
    // Synthetic invalid HEADs exercise the already-open O1 reader and writer.
    // Restore only the isolated fixture between cases; never downgrade a real store.
    $invalid = [
        array_replace($m, ['format'=>5]),
        array_replace($m, ['format'=>'4']),
        array_replace($m, ['format'=>3]),
        array_replace($m, ['sql_index_format'=>'O2']),
        array_replace($m, ['sql_index_format'=>null]),
        array_replace($m, ['state'=>['run_refs'=>[], 'extra'=>true]]),
        array_replace($m, ['state'=>['run_refs'=>['invalid-id']]]),
    ];
    foreach ($invalid as $bad) {
        $pending = $db->begin();
        $pending->put('invalid-epoch-write','must-not-publish');
        $badHead = $store->put(Codec::encode($bad));
        ck($store->compareAndSwap($head,$badHead),'install invalid fixture');
        foreach ([
            fn () => $db->begin(),
            fn () => $db->state($badHead,true),
            fn () => $db->planGroup($badHead,[]),
            fn () => $db->compact(),
            fn () => $pending->commit(),
        ] as $operation) {
            $rejected=false;
            try { $operation(); } catch (StorageError $ex) { $rejected=true; }
            ck($rejected,'invalid O1 epoch accepted');
            ck($store->head()===$badHead,'invalid O1 epoch changed HEAD');
        }
        ck($store->compareAndSwap($badHead,$head),'reset isolated fixture');
    }
    ck(Integrity::check($db)['rows'] === 4,'integrity after rejected epochs');
    $t = $db->begin();
    ck(count(iterator_to_array($t->range('sql:o1:','sql:o1;'))) === 8,'O1 entries');
    ck(iterator_to_array($t->range('sql:x:','sql:x;')) === [],'no legacy entries');
    $t->rollback();
    $db->compact();
    ck(Integrity::check($db)['rows'] === 4,'compact');
    $dest = $make('copy');
    $db->backup($dest,$dest);
    ck(Integrity::check(openDatabase('lsm-o1',$dest,0))['rows'] === 4,'snapshot backup');
    if ($profile !== 'memory') {
        $archive = new BackupRepository($make('archive'));
        $archive->capture($db);
        $restore = $make('restore');
        $archive->restore($restore);
        ck(Integrity::check(openDatabase('lsm-o1',$restore,0))['rows'] === 4,'archive restore');
        unset($sql);
        $sql = openSql($make('source'),'lsm-o1',0,0);
        ck($sql->query('SELECT id FROM t WHERE v=8')->rows === [[2]],'reopen');
    }
    $sql->execute('DROP INDEX ix');
    ck(Integrity::check($db)['index_entries'] === 4,'drop index');

    // Exercise genuine multi-block packs, not just small standalone writes.
    $bulk = $make('bulk');
    $b = openSql($bulk, compactThreshold: 0, collectEvery: 0);
    $b->execute('CREATE TABLE p(id INTEGER PRIMARY KEY, v TEXT UNIQUE)');
    $b->beginTransaction();
    $insert = $b->prepare('INSERT INTO p VALUES(?,?)');
    for ($i=1; $i<=2000; $i++) $insert->execute([$i, sprintf('%06d',$i).str_repeat('x',96)]);
    $b->commit();
    $bd = openDatabase('lsm-o1',$bulk,0);
    $bm = Codec::decode($bulk->get($bulk->head()));
    ck($bm['format']===4 && array_keys($bm['state'])===['run_refs'],'packed manifest shape');
    $blocks = $bd->state($bulk->head(),true)['runs'][0]['blocks'];
    ck(count($blocks)>10 && count(array_unique(array_column($blocks,'id')))<count($blocks),'real packed objects');
    ck($b->query("SELECT id FROM p WHERE v >= '001995' ORDER BY v LIMIT 3")->rows===[[1995],[1996],[1997]],'packed ordered range');
    $b->execute('DELETE FROM p WHERE id=1996');
    $bd->compact();
    ck(Integrity::check($bd)['rows']===1999,'packed compaction');
    $copy=$make('bulk-copy');
    $bd->backup($copy,$copy);
    ck(Integrity::check(openDatabase('lsm-o1',$copy,0))['rows']===1999,'packed snapshot restore');
    if ($profile !== 'memory') {
        $repo=new BackupRepository($make('bulk-archive'));
        $repo->capture($bd);
        $rest=$make('bulk-restored');
        $repo->restore($rest);
        ck(Integrity::check(openDatabase('lsm-o1',$rest,0))['rows']===1999,'packed archive restore');
    }
    echo "PASS O1 profile $profile\n";
}
