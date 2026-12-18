<?php
declare(strict_types=1);
require __DIR__.'/../../src/Sql.php';
use GrugletDB\{LocalStore,Conflict};
use function GrugletDB\openSql;
[$script,$path,$mode]=$argv;
$db=openSql(new LocalStore($path),'lsm-o1',32);
if($mode==='init'){
    $n=(int)$argv[3];$db->execute('CREATE TABLE counters(id INTEGER PRIMARY KEY,n INTEGER NOT NULL)');
    $db->beginTransaction();$s=$db->prepare('INSERT INTO counters VALUES(?,0)');for($i=0;$i<2*$n;$i++)$s->execute([$i+1]);$s->execute([10000]);$db->commit();echo "initialized\n";exit;
}
if($mode==='read'){echo json_encode($db->query('SELECT id,n FROM counters ORDER BY id')->rows),"\n";exit;}
$worker=(int)$argv[3];$ops=(int)$argv[4];$gate=$argv[5];
$st=$db->prepare('UPDATE counters SET n=n+1 WHERE id=?');echo "READY\n";fflush(STDOUT);
while(!is_file($gate)){clearstatcache(true,$gate);usleep(500);}
$conflicts=0;$lat=[];$start=hrtime(true);
for($i=0;$i<$ops;$i++){
    $opStart=hrtime(true);for($r=0;;$r++){
        try{$db->beginTransaction();if($mode==='independent'){$st->execute([2*$worker+1]);$st->execute([2*$worker+2]);}else $st->execute([10000]);$db->commit();break;}
        catch(Conflict $e){if($db->inTransaction())$db->rollBack();$conflicts++;if($r>=500)throw $e;usleep(random_int(50,min(5000,100*($r+1))));}
    }$lat[]=(hrtime(true)-$opStart)/1e6;
}
echo json_encode(['transactions'=>$ops,'conflicts'=>$conflicts,'elapsed'=>(hrtime(true)-$start)/1e9,'latency_ms'=>$lat]),"\n";
