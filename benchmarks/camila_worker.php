<?php
declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
// Same PHP runtime, durable local GrugletDB versus SQLite WAL FULL.
require __DIR__.'/../src/Sql.php';
$j=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
$n=(int)$j['rows']; $repeat=(int)$j['repeat']; $backend=$j['backend']; $layer=$j['layer']; $dir=$j['dir'];
if ($n<100 || $n>100000 || $repeat<5 || $repeat>1000) throw new RuntimeException('invalid benchmark size');
$store=null;
if ($layer==='adodb') {
    require $j['adodb'];
    require __DIR__.'/../drivers/adodb/register.php';
}
$open=function() use($backend,$layer,$dir,&$store) {
    if ($backend==='sqlite') {
        $p=new PDO('sqlite:'.$dir.'/db.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_NUM]);
        $p->exec('PRAGMA journal_mode=WAL');
        $p->exec('PRAGMA synchronous=FULL');
        $p->exec('PRAGMA foreign_keys=ON');
        if ($layer==='native') return $p;
        $p=null;
        $db=ADONewConnection('pdo');
        if (!$db->Connect('sqlite:'.$dir.'/db.sqlite')) throw new RuntimeException('ADOdb connect');
        $db->SetFetchMode(ADODB_FETCH_NUM);
        foreach (['PRAGMA journal_mode=WAL','PRAGMA synchronous=FULL','PRAGMA foreign_keys=ON'] as $sql)
            if ($db->Execute($sql)===false) throw new RuntimeException($db->ErrorMsg());
        return $db;
    }
    $store=new GrugletDB\LocalStore($dir.'/store');
    $engine=$backend==='o1'?'lsm-o1':'lsm-group';
    if ($layer==='native') return GrugletDB\openSql($store,$engine);
    $db=ADONewConnection('grugletdb');
    $db->configureStore(fn($p)=>$store,$engine);
    if (!$db->Connect($dir.'/store')) throw new RuntimeException($db->ErrorMsg());
    $db->SetFetchMode(ADODB_FETCH_NUM);
    return $db;
};
$run=function($db,$sql,$params=[]) use($backend,$layer) {
    if ($layer==='adodb') {
        $r=$db->Execute($sql,$params?:false);
        if ($r===false) throw new RuntimeException($db->ErrorMsg());
        $rows=[];
        while (!$r->EOF) { $rows[]=$r->fields; $r->MoveNext(); }
        $r->Close();
        return $rows;
    }
    if ($backend==='sqlite') {
        $s=$db->prepare($sql); $s->execute($params);
        return $s->columnCount() ? $s->fetchAll(PDO::FETCH_NUM):[];
    }
    return $db->execute($sql,$params)->rows;
};
$close=function(&$db) use($layer) { if ($layer==='adodb') $db->Close(); $db=null; };
$db=$open();
$t=hrtime(true);
$run($db,'CREATE TABLE items(id INTEGER PRIMARY KEY,uuid TEXT UNIQUE,owner INTEGER,status TEXT,qty INTEGER,note TEXT)');
$run($db,'CREATE INDEX ix_owner_status ON items(owner,status)');
$run($db,'CREATE INDEX ix_qty ON items(qty)');
for ($i=1;$i<=$n;$i++) {
    if (($i-1)%500===0) $run($db,'BEGIN');
    $run($db,'INSERT INTO items VALUES(?,?,?,?,?,?)',[$i,sprintf('uuid-%08d',$i),$i%100,$i%3===0?'closed':'open',$i%997,sprintf('note-%08d',$i)]);
    if ($i%500===0 || $i===$n) $run($db,'COMMIT');
}
$load=(hrtime(true)-$t)/1e6;
$cases=[
 'pk'=>[['SELECT id,qty FROM items WHERE id=?',[$n-1]]],
 'uuid'=>[['SELECT id,qty FROM items WHERE uuid=?',[sprintf('uuid-%08d',$n-1)]]],
 'uuid_in'=>[['SELECT id,qty FROM items WHERE uuid IN (?,?,?,?) ORDER BY id',array_map(fn($i)=>sprintf('uuid-%08d',$i),[1,2,$n-1,$n])]],
 'count_page'=>[['SELECT COUNT(*) FROM items WHERE owner=? AND status=?',[7,'open']],['SELECT id,qty FROM items WHERE owner=? AND status=? ORDER BY id DESC LIMIT 20 OFFSET 2',[7,'open']]],
 'sort_limit'=>[['SELECT id,qty FROM items ORDER BY qty DESC,id LIMIT 20',[]]],
 'range'=>[['SELECT id,qty FROM items WHERE qty BETWEEN ? AND ? ORDER BY id LIMIT 20',[100,120]]],
 'prefix'=>[['SELECT id,note FROM items WHERE note LIKE ? ORDER BY id LIMIT 20',['note-000000%']]],
 'distinct'=>[['SELECT DISTINCT status FROM items WHERE owner=? ORDER BY status',[7]]],
 'relation_in'=>[['SELECT id,owner FROM items WHERE owner IN (?,?,?) ORDER BY id LIMIT 100',[1,2,3]]],
];
$result=[];
foreach ($cases as $name=>$queries) {
    $work=function($db) use($run,$queries) { $rows=[]; foreach($queries as [$sql,$params]) $rows[]=$run($db,$sql,$params); return $rows; };
    $expected=$work($db); $times=[];
    for($i=0;$i<$repeat;$i++) {
        $t=hrtime(true); $got=$work($db); $times[]=(hrtime(true)-$t)/1e6;
        if ($got!==$expected) throw new RuntimeException('unstable result '.$name);
    }
    $result[$name]=['ms'=>$times,'result'=>$expected];
}
$times=[];
for($i=0;$i<$repeat;$i++) {
    $id=$n+1+$i;
    $t=hrtime(true); $run($db,'INSERT INTO items VALUES(?,?,?,?,?,?)',[$id,'new-'.$id,1,'open',0,'new']); $times[]=(hrtime(true)-$t)/1e6;
}
$result['insert']=['ms'=>$times,'result'=>$run($db,'SELECT COUNT(*) FROM items')];
$times=[];
for($i=0;$i<$repeat;$i++) {
    $t=hrtime(true); $run($db,'UPDATE items SET qty=qty+1 WHERE id=?',[$i+1]); $times[]=(hrtime(true)-$t)/1e6;
}
$result['update']=['ms'=>$times,'result'=>$run($db,'SELECT id,qty FROM items WHERE id<=? ORDER BY id',[$repeat])];
$times=[];
for($i=0;$i<$repeat;$i++) {
    $t=hrtime(true); $run($db,'DELETE FROM items WHERE id=?',[$n+1+$i]); $times[]=(hrtime(true)-$t)/1e6;
}
$result['delete']=['ms'=>$times,'result'=>$run($db,'SELECT COUNT(*) FROM items')];
$syncs=$store?->syncMetrics;
$close($db);
$times=[];$openTimes=[];$readTimes=[];$closeTimes=[];
$expectedReopen=[[$n,$n%997]];
for($i=0;$i<$repeat;$i++) {
    $t=hrtime(true); $db=$open(); $opened=hrtime(true);
    $got=$run($db,'SELECT id,qty FROM items WHERE id=?',[$n]); $read=hrtime(true);
    $close($db); $closed=hrtime(true);
    if ($got!==$expectedReopen) throw new RuntimeException('reopen result mismatch');
    $times[]=($closed-$t)/1e6;$openTimes[]=($opened-$t)/1e6;
    $readTimes[]=($read-$opened)/1e6;$closeTimes[]=($closed-$read)/1e6;
}
$result['reopen_read']=['ms'=>$times,'result'=>$got];
$result['reopen_open_only']=['ms'=>$openTimes,'result'=>$got];
$result['reopen_first_read']=['ms'=>$readTimes,'result'=>$got];
$result['reopen_close_only']=['ms'=>$closeTimes,'result'=>$got];
echo json_encode(['php'=>PHP_VERSION,'backend'=>$backend,'layer'=>$layer,'rows'=>$n,'load_ms'=>$load,'peak_bytes'=>memory_get_peak_usage(true),'syncs'=>$syncs,'cases'=>$result],JSON_THROW_ON_ERROR),"\n";
