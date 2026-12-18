<?php
declare(strict_types=1);
require __DIR__.'/../../src/Sql.php';
use GrugletDB\{Aes256Gcm,LocalStore,StorageError,Codec,UnknownCommit,Conflict};
use function GrugletDB\{openDatabase,openSql};
function ck(bool $b,string $label):void {if(!$b)throw new RuntimeException($label);}
function reject(callable $f,string $label):void {try{$f();throw new LogicException('Expected rejection: '.$label);}catch(StorageError){}}
function pass(string $s):void {echo "PASS $s\n";}
$dir=$argv[1];mkdir($dir,0700,true);$key=random_bytes(32);$enc=new Aes256Gcm($key);$wrong=new Aes256Gcm(random_bytes(32));
$secret='CONFIDENTIAL-'.bin2hex(random_bytes(16));
$a=$enc->seal('test',$secret);$b=$enc->seal('test',$secret);ck($a!==$b&&strlen($a)===strlen($secret)+32,'nonce/envelope');ck($enc->open('test',$a)===$secret,'roundtrip');
foreach([0,5,16,strlen($a)-1] as $i){$bad=$a;$bad[$i]=chr(ord($bad[$i])^1);reject(fn()=>$enc->open('test',$bad),'tamper');}reject(fn()=>$enc->open('other',$a),'AAD');reject(fn()=>$wrong->open('test',$a),'wrong key');reject(fn()=>$enc->open('test',substr($a,0,20)),'truncation');pass('AEAD, fresh nonce, wrong key, context and tamper');
$store=new LocalStore($dir.'/db',encryption:$enc);$kv=openDatabase('lsm-o1',$store,0);$db=openSql($store,'lsm-o1',0);
$db->execute('CREATE TABLE customers(id INTEGER PRIMARY KEY,email TEXT UNIQUE,name TEXT)');$db->execute('INSERT INTO customers VALUES(?,?,?)',[1,$secret.'@example.org',$secret]);$db->execute('CREATE INDEX ix ON customers(name)');
$db->beginTransaction();$db->execute('SAVEPOINT s');$db->execute('UPDATE customers SET name=? WHERE id=1',['discard']);$db->execute('ROLLBACK TO s');$db->execute('RELEASE s');$db->commit();
ck($db->query('SELECT id FROM customers WHERE name=?',[$secret])->rows===[[1]],'index');
$store2=new LocalStore($dir.'/db',encryption:new Aes256Gcm($key));$db2=openSql($store2,'lsm-o1');ck($db2->query('SELECT name FROM customers WHERE id=1')->rows===[[$secret]],'reopen');
reject(fn()=>new LocalStore($dir.'/db'),'missing key');reject(fn()=>new LocalStore($dir.'/db',encryption:$wrong),'wrong key');
$empty=new LocalStore($dir.'/empty',encryption:$enc);reject(fn()=>new LocalStore($dir.'/empty'),'empty without key');$plain=new LocalStore($dir.'/plain');reject(fn()=>new LocalStore($dir.'/plain',encryption:$enc),'plain to encrypted');pass('SQL, index, savepoint, reopen and mode isolation');
$id=$store->put($secret);ck($id===$store->put($secret)&&$id!==Codec::id($secret),'HMAC dedup');ck($store->getRange($id,2,7)===substr($secret,2,7),'range');$other=new LocalStore($dir.'/different',encryption:$wrong);ck($other->objectId($secret)!==$id,'different key identity');
$path=$dir.'/db/objects/'.$id;$raw=file_get_contents($path);ck(strlen($raw)===strlen($secret)+32,'object size');$bad=$raw;$bad[33]=chr(ord($bad[33])^1);file_put_contents($path,$bad);reject(fn()=>$store->get($id),'object corruption');file_put_contents($path,$raw);pass('object identity, dedup, range and integrity');
// swap a different authentic object into the target name.
$id2=$store->put('unrelated');file_put_contents($path,file_get_contents($dir.'/db/objects/'.$id2));reject(fn()=>$store->get($id),'object swap');file_put_contents($path,$raw);
$hp=$dir.'/db/HEAD';$head=file_get_contents($hp);$bad=$head;$bad[16]=chr(ord($bad[16])^1);file_put_contents($hp,$bad);reject(fn()=>$store->head(),'HEAD tamper');file_put_contents($hp,$head);pass('object substitution and HEAD tampering');
$backup=new LocalStore($dir.'/backup',encryption:$enc);$kv->backup($backup,$backup);ck(openSql($backup,'lsm-o1')->query('SELECT name FROM customers WHERE id=1')->rows===[[$secret]],'restore');
reject(fn()=>$kv->backup($plain,$plain),'plaintext backup');reject(fn()=>$kv->backup($other,$other),'different-key backup');ck(!$plain->head()&&!(new FilesystemIterator($dir.'/plain/objects'))->valid(),'no leaked backup objects');ck(!$other->head()&&!(new FilesystemIterator($dir.'/different/objects'))->valid(),'no different domain objects');pass('encrypted backup and restore, mismatched domains rejected before copy');
$old=$kv->begin();$t=$kv->begin();$t->put('new',$secret);$t->commit();ck($kv->compact(),'compact');ck($old->get('new')===null&&$kv->collect()['busy'],'snapshot protected');$old->rollback();ck(!$kv->collect()['busy'],'GC');ck($db2->query('SELECT name FROM customers WHERE id=1')->rows===[[$secret]],'post GC');pass('compaction, snapshots and garbage collection');
$large=str_repeat($secret,35000);$t=$kv->begin();$t->put('large',$large);$h=$t->commit();ck($kv->begin()->get('large')===$large,'large fallback');pass('large binary transaction');
$failed=new LocalStore($dir.'/db',true,static function($s){if($s==='after_head_rename')throw new StorageError('injected');},$enc);$fdb=openDatabase('lsm-o1',$failed,0);$t=$fdb->begin();$t->put('ambiguous',$secret);try{$t->commit();throw new LogicException('Expected unknown');}catch(UnknownCommit){}ck($kv->committed($t->id)===true,'resolved outcome');pass('unknown commit resolution');
foreach(['lsm-binary','lsm-packed','lsm-o1'] as $engine){$s=new LocalStore($dir.'/'.$engine,encryption:$enc);$d=openDatabase($engine,$s);$t=$d->begin();for($i=0;$i<100;$i++)$t->put('k'.$i,$secret.$i);$t->commit();ck($d->begin()->get('k87')===$secret.'87',$engine);}
pass('every write profile with keyed identities');
foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS)) as $f){if(!$f->isFile())continue;$bytes=file_get_contents($f->getPathname());ck(!str_contains($bytes,$secret)&&!str_contains($bytes,base64_encode($secret)),'plaintext marker leaked: '.$f->getFilename());}
pass('filesystem canary scan');
