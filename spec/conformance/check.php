<?php
declare(strict_types=1);
require __DIR__.'/../../src/GrugletDB.php';
use GrugletDB\Sql\{Values,Blob};
$v=json_decode(file_get_contents(__DIR__.'/vectors-v1.json'),true,512,JSON_THROW_ON_ERROR);
$n=0;function check($ok,$msg){global $n;if(!$ok)throw new RuntimeException($msg);++$n;echo "PASS $msg\n";}
$block=hex2bin($v['GDB3_hex']);$pack=hex2bin($v['GDP1_hex']);$manifest=hex2bin($v['manifest_hex']);
check(GrugletDB\Codec::id($block)===$v['GDB3_sha256'],'GDB3 identity');
check(GrugletDB\Codec::id($pack)===$v['GDP1_sha256'],'GDP1 identity');
check(bin2hex(Values::encodeRow([null,-42,1.25,"a\0b",new Blob("\0\xff")]))===$v['GRS1_hex'],'GRS1 encode');
$r=Values::decodeRow(hex2bin($v['GRS1_hex']));check(array_slice($r,0,4)===[null,-42,1.25,"a\0b"]&&$r[4]->bytes==="\0\xff",'GRS1 decode');
$e=new GrugletDB\Aes256Gcm(hex2bin($v['test_key_hex']));check($e->domain()===$v['encrypted_identity_domain'],'HKDF/HMAC domain');check($e->objectId($block)===$v['encrypted_block_id'],'HKDF/HMAC object identity');
$s=new GrugletDB\MemoryStore();$s->put($pack);check($s->put(hex2bin($v['descriptor_hex']))===$v['descriptor_sha256'],'run descriptor exact bytes');$id=$s->put($manifest);check($id===$v['manifest_sha256'],'manifest exact bytes');check($s->compareAndSwap(null,$id),'manifest publish');$db=GrugletDB\openDatabase('lsm-o1',$s,0);$t=$db->begin();$out=[];foreach($t->rows() as $k=>$val)$out[]=[bin2hex((string)$k),bin2hex($val)];check($out===$v['visible_rows_hex'],'independent v4 packed snapshot scan');check($t->get('a')==="\0\xff"&&$t->get('b')===null&&$t->get('c')==='','point reads and tombstone');$t->rollback();
// Verify the PHP writer produces the same standalone block as the independent vector.
$d=GrugletDB\openDatabase('lsm-o1',new GrugletDB\MemoryStore(),0);$r=$d->engine->prepare(['k:a'=>"\0\xff",'k:b'=>null]);check($r['blocks'][0]['id']===$v['GDB3_sha256'],'PHP block writer matches vector');
foreach ([substr(hex2bin($v['GRS1_hex']),0,-1),hex2bin($v['GRS1_hex'])."x","GRS1\x00\x01\xff"] as $i=>$bad){
    try{Values::decodeRow($bad);throw new LogicException('bad row accepted');}catch(GrugletDB\Sql\SqlError $e){check(true,'malformed GRS1 rejected '.$i);}
}
$bad=substr($pack,0,-1)."x";try{GrugletDB\Codec::checked($v['GDP1_sha256'],$bad);throw new LogicException('bad hash accepted');}catch(GrugletDB\StorageError $e){check(true,'modified pack identity rejected');}
echo "TOTAL $n PASS\n";
