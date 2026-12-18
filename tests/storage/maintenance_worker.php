<?php
declare(strict_types=1);
require __DIR__.'/../../src/Database.php';
use GrugletDB\{LocalStore,ObjectStore};
use function GrugletDB\openDatabase;
function pauseWorker():void {echo "READY\n";fflush(STDOUT);while(true)usleep(100000);}
$engine=getenv('GRUGLETDB_ENGINE')?:'lsm-binary';$mode=$argv[1];$store=new LocalStore($argv[2]);$db=openDatabase($engine,$store,0);
if($mode==='reader'){$t=$db->begin();$t->get('r00000000');pauseWorker();}
if($mode==='writer'){$t=$db->begin();$t->put('r00000000','1');pauseWorker();}
if($mode==='backup'){
    $dest=new LocalStore($argv[3]);
    $slow=new class($dest) implements ObjectStore {
        public function __construct(private LocalStore $s){}
        public function get(string $id):string{return $this->s->get($id);}
        public function getRange(string $id,int $o,int $l):string{return $this->s->getRange($id,$o,$l);}
        public function put(string $b):string{pauseWorker();return $this->s->put($b);}
    };
    $db->backup($slow,$dest);
}

if($mode==='backup-destination'){
    $dest=new LocalStore($argv[3],true,static function(string $stage):void{if($stage==='after_head_rename')pauseWorker();});
    $db->backup($dest,$dest);
}
if($mode==='compaction'){
    $paused=new LocalStore($argv[2],true,static function(string $stage):void{if($stage==='before_head_rename')pauseWorker();});
    openDatabase($engine,$paused,0)->compact();
}
