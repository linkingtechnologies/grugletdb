<?php
declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
// Seeded grammar generation inspired by SQLite test/fuzz.test; original PHP harness.
require __DIR__.'/../../experimental/distributed.php';
use GrugletDB\{Aes256Gcm,BinaryLsm,Codec,MemoryStore,ManifestMetadata,S3Store,StorageError};
use GrugletDB\Sql\{Blob,Parser,SqlError,Values};
use function GrugletDB\openSql;
set_error_handler(static function($severity,$message,$file,$line){if(error_reporting()&$severity)throw new ErrorException($message,0,$severity,$file,$line);return false;});
$seed=(int)($argv[1]??11201);$iterations=(int)($argv[2]??2000);if($iterations<1||$iterations>100000)throw new InvalidArgumentException('iterations');mt_srand($seed,MT_RAND_MT19937);
$stats=[];$fail=[];$context='';$start=microtime(true);
function pick(array $a):mixed{return $a[mt_rand(0,count($a)-1)];}
function randbytes(int $n):string{$s='';for($i=0;$i<$n;$i++)$s.=chr(mt_rand(0,255));return $s;}
function mutate(string $s):string{switch(mt_rand(0,3)){case 0:if($s==='')return "\0";$i=mt_rand(0,strlen($s)-1);$s[$i]=chr(ord($s[$i])^(1<<mt_rand(0,7)));return $s;case 1:return substr($s,0,mt_rand(0,strlen($s)));case 2:return $s.randbytes(mt_rand(1,8));default:$i=mt_rand(0,strlen($s));return substr($s,0,$i).randbytes(mt_rand(1,8)).substr($s,$i);}}
function expr(int $d):string{$lit=pick(['NULL','0','1','-2','9223372036854775807',"'abc'","'a''b'","X'00ff'",'1.2','TRUE','v','id']);if($d<=0||mt_rand(0,3)===0)return $lit;$x=fn()=>expr($d-1);return match(mt_rand(0,7)){0=>'('.$x().' '.pick(['+','-','*','/','%','||','AND','OR','LIKE','IS','<','=']).' '.$x().')',1=>pick(['abs','length','hex','lower','upper','trim']).'('.$x().')',2=>'NOT ('.$x().')',3=>'coalesce('.$x().','.$x().')',4=>'('.$x().' IN ('.$x().','.$x().'))',5=>'CAST('.$x().' AS '.pick(['INTEGER','TEXT','BLOB','NUMERIC']).')',6=>'('.$x().' BETWEEN '.$x().' AND '.$x().')',default=>'substr('.$x().',1,2)'};}
function test(string $family,callable $work,bool $mustReject=false):void{global $stats,$fail,$context;$stats[$family]??=['accepted'=>0,'rejected'=>0,'unexpected'=>0];try{$work();if($mustReject)throw new RuntimeException('Unexpected acceptance');$stats[$family]['accepted']++;}catch(SqlError|StorageError $e){$stats[$family]['rejected']++;}catch(Throwable $e){$stats[$family]['unexpected']++;if(count($fail)<30)$fail[]=['family'=>$family,'case'=>$context,'exception'=>get_class($e),'message'=>$e->getMessage()];}}
$db=openSql(new MemoryStore(),'lsm-o1',0);$db->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, v TEXT)');$db->execute("INSERT INTO t VALUES(1,'abc'),(2,'def'),(3,NULL)");
for($i=0;$i<$iterations;$i++){
 $q='SELECT '.expr(3).' FROM t WHERE '.expr(2);$context=$q;test('sql_grammar',fn()=>$db->query($q));
 $q=mutate($q);$context=bin2hex($q);test('sql_mutated_parser',fn()=>(new Parser($q))->parse());
 $q=randbytes(mt_rand(0,80));$context=bin2hex($q);test('sql_random_bytes',fn()=>(new Parser($q))->parse());
}
$decode=new ReflectionMethod(BinaryLsm::class,'decode');$extract=new ReflectionMethod(BinaryLsm::class,'extractBlock');
$block='GDB3'.pack('NN',1,3).'aabc'.pack('NN',1,0xffffffff).'b'.pack('NN',1,1).'cz';
$row=Values::encodeRow([null,1,-2,3.5,'abc',new Blob("\0\xff")]);
for($i=0;$i<$iterations;$i++){
 $raw=mutate($block);$context=bin2hex($raw);test('GDB3_mutations',fn()=>iterator_to_array($decode->invoke(null,$raw)));
 $raw=mutate($row);$context=bin2hex($raw);test('GRS1_mutations',fn()=>Values::decodeRow($raw));
 $raw=randbytes(mt_rand(0,96));$context=bin2hex($raw);test('JSON_random_bytes',fn()=>Codec::decode($raw));
}
$pack='GDP1'.$block.$block;$desc=['offset'=>4,'length'=>strlen($block),'pack_size'=>strlen($pack),'sha256'=>Codec::id($block)];
for($i=0;$i<500;$i++){$raw=$pack;$j=mt_rand(4,4+strlen($block)-1);$raw[$j]=chr(ord($raw[$j])^(1<<mt_rand(0,7)));$context=(string)$j;test('GDP1_selected_block_bitflips',fn()=>$extract->invoke(null,$desc,$raw),true);}
// Exercise actual private framing codec with no network or credentials.
$s3=(new ReflectionClass(S3Store::class))->newInstanceWithoutConstructor();$aes=new Aes256Gcm(str_repeat('F',32));(new ReflectionProperty(S3Store::class,'encryption'))->setValue($s3,$aes);(new ReflectionProperty(S3Store::class,'framedLayout'))->setValue($s3,true);
$enc=new ReflectionMethod(S3Store::class,'encodeObject');$dec=new ReflectionMethod(S3Store::class,'decodeObject');$plain='GDP1'.str_repeat('z',34000);$id=$aes->objectId($plain);$frame=$enc->invoke($s3,$id,$plain);if($dec->invoke($s3,$id,$frame)!==$plain)throw new RuntimeException('GDR1 fixture');
for($i=0;$i<500;$i++){$raw=$frame;$j=mt_rand(0,strlen($raw)-1);$raw[$j]=chr(ord($raw[$j])^(1<<mt_rand(0,7)));$context=(string)$j;test('GDR1_bitflips',fn()=>$dec->invoke($s3,$id,$raw),true);}
for($i=0;$i<100;$i++){$context=(string)$i;test('GDR1_truncated',fn()=>$dec->invoke($s3,$id,substr($frame,0,mt_rand(0,strlen($frame)-1))),true);}
$context='wrong object identity';test('GDR1_wrong_id',fn()=>$dec->invoke($s3,str_repeat('0',64),$frame),true);
// Malformed metadata: valid content address, invalid directory structure.
$m=new MemoryStore();$bid=$m->put($block);$r=['min'=>'61','max'=>'63','blocks'=>[['id'=>$bid,'min'=>'61','max'=>'63']],'count'=>3,'bloom'=>base64_encode(str_repeat("\xff",8))];
for($i=0;$i<500;$i++){$b=$r;$fault=mt_rand(0,5);switch($fault){case 0:$b['min']='g'.bin2hex(randbytes(3));break;case 1:$b['bloom']=base64_encode(randbytes(mt_rand(0,7)));break;case 2:$b['blocks'][0]['max']='60';break;case 3:$b['blocks'][0]['id']='bad';break;case 4:$b['count']=0;break;case 5:$b['blocks'][]=$b['blocks'][0];break;}$context=(string)$fault;$mid=$m->put(Codec::encode(['format'=>4,'parent'=>null,'engine'=>'lsm-binary','sql_index_format'=>'O1','state'=>['run_refs'=>[$m->put(Codec::encode(['format'=>'grugletdb-run-v1','run'=>$b]))]]]));test('malformed_run_descriptor',fn()=>(new ManifestMetadata($m))->read($mid,'lsm-binary'),true);}
if($db->query('SELECT count(*) FROM t')->rows!==[[3]])throw new RuntimeException('SQL fuzz modified fixture');
$out=['seed'=>$seed,'iterations'=>$iterations,'php'=>PHP_VERSION,'seconds'=>microtime(true)-$start,'peak_bytes'=>memory_get_peak_usage(true),'families'=>$stats,'unexpected_examples'=>$fail,'total'=>array_sum(array_map('array_sum',$stats)),'unexpected'=>array_sum(array_column($stats,'unexpected'))];echo json_encode($out,JSON_PRETTY_PRINT|JSON_INVALID_UTF8_SUBSTITUTE)."\n";exit($out['unexpected']?1:0);
