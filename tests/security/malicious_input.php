<?php
declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require ($argv[1]??__DIR__.'/../../src/GrugletDB.php');
use GrugletDB\{Aes256Gcm,Codec,LocalStore,MemoryStore,ManifestMetadata,StorageError};
use GrugletDB\Sql\{Blob,Parser,SqlError,Values};
use function GrugletDB\openSql;
set_error_handler(static function($severity,$message,$file,$line){if(error_reporting()&$severity)throw new ErrorException($message,0,$severity,$file,$line);return false;});
$n=0;$bad=0;
function check(string $name,callable $fn):void {global $n,$bad;$n++;try{if(!$fn())throw new RuntimeException('check failed');echo "PASS $name\n";}catch(Throwable $e){$bad++;echo 'FAIL '.$name.' '.get_class($e).': '.$e->getMessage()."\n";}}
function rejected(callable $fn):bool {try{$fn();return false;}catch(SqlError|StorageError){return true;}}
function clean(string $dir):void {if(is_link($dir)||!is_dir($dir)){if(!@unlink($dir))@rmdir($dir);return;}foreach(new FilesystemIterator($dir) as $f)clean($f->getPathname());rmdir($dir);}
$sql=openSql(new MemoryStore(),'lsm-o1',0);
$sql->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, v TEXT)');$sql->execute("INSERT INTO t VALUES (1,'a'),(2,'b'),(3,'c')");
check('token budget',fn()=>rejected(fn()=>(new Parser('SELECT '.implode(',',array_fill(0,17000,'1'))))->parse()));
check('replace expansion before allocation',fn()=>rejected(fn()=>$sql->query('SELECT replace(?,?,?)',[str_repeat('a',1024),'a',str_repeat('b',17000)])));
check('concat expansion before allocation',fn()=>rejected(fn()=>$sql->query('SELECT ? || ?',[str_repeat('a',9000000),str_repeat('b',9000000)])));
check('hex expansion before allocation',fn()=>rejected(fn()=>$sql->query('SELECT hex(?)',[new Blob(str_repeat('a',8500000))])));
check('character array work budget',fn()=>rejected(fn()=>$sql->query('SELECT trim(?)',[str_repeat('a',1048577)])));
check('large blob substring without character allocation',fn()=>$sql->query('SELECT substr(?, -2, 2)',[new Blob(str_repeat('a',6000000)."\0z")])->rows[0][0]->bytes==="\0z");
check('simple SELECT cumulative result budget',fn()=>rejected(fn()=>$sql->query('SELECT ? FROM t',[str_repeat('x',12000000)])));
check('failed statement rollback',function()use($sql){$sql->execute('BEGIN');$sql->execute("UPDATE t SET v='ok' WHERE id=1");if(!rejected(fn()=>$sql->execute('UPDATE t SET v=replace(?,?,?)',[str_repeat('a',1024),'a',str_repeat('b',17000)])))return false;$sql->execute('COMMIT');return $sql->query('SELECT v FROM t ORDER BY id')->rows===[['ok'],['b'],['c']];});
check('row expansion budget',fn()=>rejected(fn()=>Values::encodeRow([str_repeat('a',9000000),str_repeat('b',9000000)])));
foreach([[],['n','extra'],['i','9223372036854775808'],['i','junk'],['r','gg'],['b','!'],['t','!']] as $tag)check('stored tag '.json_encode($tag),fn()=>rejected(fn()=>Values::untag($tag)));
check('valid bound operations',fn()=>$sql->query("SELECT replace('aaa','a','bb'), 'a'||'b', hex(X'00ff'), substr(X'616263',2,1), length('àé')")->rows[0][0]==='bbbbbb');
// Selected cases recovered from SQLite fuzz.test and limit.test (public domain).
check('SQLite fuzz-1.1 adapted invalid UTF-8 policy',fn()=>rejected(fn()=>$sql->query("SELECT 'abc' LIKE X'ABCD'")));
check('SQLite fuzz-1.10',fn()=>$sql->query("SELECT coalesce(1, substr(1,2,length('in' IN (SELECT 1))))")->rows===[[1]]);
foreach(['LIMIT replace(1)','LIMIT 5 OFFSET replace(1)','LIMIT v','LIMIT 1 OFFSET v'] as $i=>$tail)check('SQLite limit-12.'.($i+1),fn()=>rejected(fn()=>$sql->query('SELECT * FROM t '.$tail)));
foreach(['null','false','7','"scalar"','{'] as $raw)check('malformed JSON '.json_encode($raw),fn()=>rejected(fn()=>Codec::decode($raw)));
$store=new MemoryStore();$id=$store->put('GDB3'.pack('NN',1,1).'ab');
$run=['min'=>'61','max'=>'61','blocks'=>[['min'=>'61','max'=>'61','id'=>$id]],'bloom'=>base64_encode(str_repeat("\xff",8)),'count'=>1];
$read=function(array $r)use($store){$id=$store->put(Codec::encode(['format'=>4,'parent'=>null,'engine'=>'lsm-binary','sql_index_format'=>'O1','state'=>['run_refs'=>[$store->put(Codec::encode(['format'=>'grugletdb-run-v1','run'=>$r]))]]]));return (new ManifestMetadata($store))->read($id,'lsm-binary');};
check('valid descriptor',fn()=>array_diff_key($read($run)['state']['runs'][0],['_ref'=>1])===$run);
foreach(['nonhex','odd','order','wrongmin','empty_bloom','bad_bloom','overlap','count','pack_bounds'] as $fault){$r=$run;switch($fault){case 'nonhex':$r['min']='gg';break;case 'odd':$r['min']='6';break;case 'order':$r['min']='62';break;case 'wrongmin':$r['min']='60';break;case 'empty_bloom':$r['bloom']='';break;case 'bad_bloom':$r['bloom']='!';break;case 'overlap':$r['blocks'][]=$r['blocks'][0];$r['count']=2;break;case 'count':$r['blocks'][]=['min'=>'62','max'=>'62','id'=>$id];$r['max']='62';break;case 'pack_bounds':$r['blocks'][0]['offset']=1;$r['blocks'][0]['length']=5;break;}check('descriptor '.$fault,fn()=>rejected(fn()=>$read($r)));}
$dir=sys_get_temp_dir().'/gdb-m112-'.bin2hex(random_bytes(6));mkdir($dir,0700);
$probe=$dir.'/probe';$links=@symlink(__FILE__,$probe);if($links)unlink($probe);else echo "SKIP symlink checks: this account may not create symbolic links\n";
try {foreach(['plain','encrypted'] as $mode){$key=$mode==='encrypted'?new Aes256Gcm(str_repeat('S',32)):null;
foreach($links?['root','objects','HEAD','STORAGE_MODE','INITIALIZED','CHECKPOINTS','commit.lock','maintenance.lock','object',...(PHP_OS_FAMILY==='Windows'?[]:['group'])]:[] as $target){$base=$dir.'/'.$mode.'-'.$target;mkdir($base,0700);$path=$base.'/db';$outside=$base.'/external';
 if(in_array($target,['root','objects','group'],true))mkdir($outside,0700);else file_put_contents($outside,'external sentinel');
 check("$mode symlink $target",function()use($target,$path,$outside,$key){if($target==='root'){symlink($outside,$path);return rejected(fn()=>new LocalStore($path,encryption:$key));}
 $s=new LocalStore($path,encryption:$key);$db=openSql($s,'lsm-o1',0);$db->execute('CREATE TABLE t(id INTEGER PRIMARY KEY)');
 if($target==='object'){$id=$s->put('external test');$p=$path.'/objects/'.$id;}else $p=$path.'/'.$target;
 if(is_dir($p))rename($p,$p.'-saved');elseif(file_exists($p))unlink($p);symlink($outside,$p);
 return rejected(fn()=>match($target){'objects'=>new LocalStore($path,encryption:$key),'HEAD','INITIALIZED','commit.lock'=>$s->head(),'STORAGE_MODE'=>new LocalStore($path,encryption:$key),'CHECKPOINTS'=>$s->checkpoints(),'maintenance.lock'=>$s->protect(),'object'=>$s->get($id),'group'=>$db->execute('INSERT INTO t VALUES(1)')});});
 if(is_file($outside))check("$mode sentinel unchanged $target",fn()=>file_get_contents($outside)==='external sentinel');
}

$base=$dir.'/'.$mode.'-oversize';$s=new LocalStore($base,encryption:$key);$id=$s->put('small');$f=fopen($base.'/objects/'.$id,'c+b');ftruncate($f,67108865);fclose($f);check("$mode oversized physical object",fn()=>rejected(fn()=>$s->get($id)));
$base=$dir.'/'.$mode.'-special';$s=new LocalStore($base,encryption:$key);$id=$s->put('special');unlink($base.'/objects/'.$id);mkdir($base.'/objects/'.$id);check("$mode special object directory",fn()=>rejected(fn()=>$s->get($id)));
}}finally{clean($dir);}
echo "TOTAL ".($n-$bad)."/$n PASS\n";exit($bad?1:0);
