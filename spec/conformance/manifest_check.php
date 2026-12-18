<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/GrugletDB.php';
use GrugletDB\{LocalStore,StorageError,Integrity,Codec};
use function GrugletDB\openDatabase;
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);}
function rows($db):array{
 $t=$db->begin();try{return iterator_to_array($t->rows());}finally{$t->rollback();}
}
$v=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
$dir=$argv[1];$engine='lsm-o1';
$s=new LocalStore($dir);
foreach($v['objects'] as $hex){$raw=hex2bin($hex);ck($s->put($raw)===hash('sha256',$raw),'object identity');}
$id=$s->put(hex2bin($v['manifest']));ck($id===$v['head'],'independent HEAD identity');
ck($s->compareAndSwap(null,$id),'fixture publication');
unset($s);
$s=new LocalStore($dir);$d=openDatabase($engine,$s,0);
ck(rows($d)===['a'=>"\0\xff",'c'=>''],'independent snapshot rows');
ck(Integrity::check($d,false)['ok'],'fixture integrity');
$t=$d->begin();$t->put('d','new');$t->commit();
$next=Codec::decode($s->get($s->head()));
ck($next['parent']===$id,'original snapshot ancestry');
ck($next['format']===4,'publication epoch preserved');
unset($t,$d,$s);
$s=new LocalStore($dir);$d=openDatabase($engine,$s,0);
ck(rows($d)===['a'=>"\0\xff",'c'=>'','d'=>'new'],'reopened descendant');
ck(Integrity::check($d,false)['ok'],'descendant integrity');
echo json_encode(['version'=>$v['version'],'head'=>$s->head()],JSON_THROW_ON_ERROR),PHP_EOL;
