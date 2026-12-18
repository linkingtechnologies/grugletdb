<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require __DIR__.'/../../src/Integrity.php';
use GrugletDB\{LocalStore,Aes256Gcm,Integrity};use function GrugletDB\openDatabase;
[$script,$dir,$action]=$argv;$key=getenv('GRUGLETDB_TEST_KEY_FILE');$enc=$key?Aes256Gcm::fromKeyFile($key):null;
$phase=$argv[4]??'';$hook=$action==='write'?static function($at)use($phase){if($at===$phase){echo "PAUSED\n";fflush(STDOUT);while(true)usleep(100000);}}:null;
$s=new LocalStore($dir,failpoint:$hook,encryption:$enc);$d=openDatabase('lsm-o1',$s,0);
if($action==='write'){$i=(int)$argv[3];$t=$d->begin();$t->put(sprintf('a%06d',$i),'value-'.$i);$t->put(sprintf('b%06d',$i),str_repeat(chr(65+$i%26),256));echo $t->id,"\n";fflush(STDOUT);$t->commit();echo "ACK\n";fflush(STDOUT);if($phase==='after_ack')while(true)usleep(100000);}
elseif($action==='verify'){$t=$d->begin();$rows=iterator_to_array($t->rows());$t->rollback();$ids=[];$h=$s->head();while($h!==null){$m=GrugletDB\Codec::decode($s->get($h));foreach(array_merge(isset($m['tx'])?[$m['tx']]:[],$m['txs']??[]) as $id)$ids[]=$id;$h=$m['parent'];}echo json_encode(['rows'=>$rows,'ids'=>$ids,'integrity'=>Integrity::check($d,false)]),"\n";}
else throw new InvalidArgumentException('action');
