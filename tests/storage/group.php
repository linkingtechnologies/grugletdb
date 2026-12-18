<?php
declare(strict_types=1);
require __DIR__.'/../../src/Database.php';
use GrugletDB\{LocalStore,Conflict,UnknownCommit,StorageError};
use function GrugletDB\openDatabase;
function check(bool $c,string $message):void{if(!$c)throw new RuntimeException($message);}
$dir=$argv[1];$store=new LocalStore($dir);$db=openDatabase('lsm-o1',$store,0);
$t=$db->begin();$t->put("\x00\xff", "\x00\xfe");$h=$t->commit();check($db->committed($t->id)===true,'tx lookup');check($db->begin()->get("\x00\xff")==="\x00\xfe",'binary transport');
// Direct M3 read/write interoperability under M4 runtime.
$old=openDatabase('lsm-o1',$store,0);$t=$old->begin();$t->put('a','1');$t->commit();check($db->begin()->get('a')==='1','mixed writer');
// Oversized request falls back to M3 individual commit without losing bytes.
$t=$db->begin();$big=str_repeat('x',1600000);$t->put('large',$big);$head=$t->commit();$m=GrugletDB\Codec::decode($store->get($head));check($m['tx']===$t->id&&!isset($m['txs']),'large fallback');check($db->begin()->get('large')===$big,'large value');
// Lost acknowledgement injected after HEAD publication, never silently reported as abort.
$fail=new LocalStore($dir,true,static function($stage){if($stage==='after_head_rename')throw new StorageError('injected failure');});$fdb=openDatabase('lsm-o1',$fail,0);$t=$fdb->begin();$t->put('unknown','committed');try{$t->commit();throw new LogicException('Expected unknown');}catch(UnknownCommit){}check($db->committed($t->id)===true&&$db->begin()->get('unknown')==='committed','unknown resolution');
$db->mutateKey('a',static fn($v)=>(string)((int)$v+1));check($db->begin()->get('a')==='2','key mutation');
// Use explicit lease to verify GC refuses active transaction, then removes dead queue files.
$t=$db->begin();check($db->collect()['busy'],'GC lease');$t->rollback();file_put_contents($dir.'/group/.request-'.str_repeat('a',32),'orphan');check(!$db->collect()['busy'],'GC idle');check(!is_file($dir.'/group/.request-'.str_repeat('a',32)),'GC orphan');file_put_contents($dir.'/group/result-'.str_repeat('b',32),'orphan');check(!$db->collect()['busy'],'GC idle');check(!is_file($dir.'/group/result-'.str_repeat('b',32)),'GC orphan result');check($db->begin()->get('a')==='2','post GC data');
// A normal established direct group reads the parent once for planning.
$before=$db->validationMetrics;
$parent=$store->head();
$t=$db->begin();$t->put('manifest-reuse','v');$next=$t->commit();
$after=$db->validationMetrics;
check($after['group_manifest_reads']===$before['group_manifest_reads']+1,'single group parent read');
check($after['group_manifest_reuses']===$before['group_manifest_reuses']+2,'history and timestamp reuse');
$pm=GrugletDB\Codec::decode($store->get($parent));
$nm=GrugletDB\Codec::decode($store->get($next));
check($nm['parent']===$parent && $nm['time_us']>$pm['time_us'],'parent and monotonic timestamp');
check($db->committed($t->id)===true,'reused manifest acknowledgement');
echo "Binary request, individual fallback, mixed M3/M4, unknown outcome, key mutation, GC PASS\n";
