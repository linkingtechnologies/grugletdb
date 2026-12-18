<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/GrugletDB.php';
use GrugletDB\{LocalStore,Aes256Gcm,Conflict,Integrity};
use function GrugletDB\openDatabase;
[$script,$dir,$mode,$action]=$argv;
$s=new LocalStore($dir,encryption:$mode==='encrypted'?new Aes256Gcm(str_repeat('M',32)):null);$d=openDatabase('lsm-o1',$s,8);
function out($s){echo $s,"\n";fflush(STDOUT);}
if($action==='hold'){$s->withKeyLocks(['a','b','a'],function(){out('LOCKED');sleep(60);});}
elseif($action==='reverse'){$s->withKeyLocks(['b','a'],fn()=>out('ACQUIRED'));}
elseif($action==='single'){$s->withKeyLock('a',fn()=>out('ACQUIRED'));}
elseif($action==='seed'){$t=$d->begin();$t->put('a','0');$t->put('b','0');$t->commit();out('SEEDED');}
elseif($action==='rogue'){$t=$d->begin();$t->put('a','1');$t->commit();out('WRITTEN');}
elseif($action==='occ'){$s->withKeyLocks(['a','b'],function()use($d){$t=$d->begin();if($t->get('a')!=='0')throw new RuntimeException('seed');$t->put('b','1');out('READ');if(trim(fgets(STDIN))!=='GO')throw new RuntimeException('gate');try{$t->commit();throw new LogicException('missing conflict');}catch(Conflict){out('CONFLICT');}});}
elseif($action==='verify'){$t=$d->begin();if($t->get('a')!=='1'||$t->get('b')!=='0')throw new RuntimeException('incorrect values');$t->rollback();if(!Integrity::check($d,false)['ok'])throw new RuntimeException('integrity');out('VERIFIED');}
else throw new InvalidArgumentException('action');
