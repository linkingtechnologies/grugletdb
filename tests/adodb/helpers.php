<?php
/** Integration against the unmodified official ADOdb release. */
require __DIR__ . '/strict.php';
require $argv[1];
require __DIR__.'/../../drivers/adodb/register.php';
require ADODB_DIR.'/adodb-active-record.inc.php';
function ck($v,$msg){global $n;if(!$v)throw new RuntimeException($msg);++$n;}
function eq($a,$b,$msg){ck($a===$b,$msg.': '.var_export($a,true));}
function run($db,$path){global $n,$ADODB_ACTIVE_CACHESECS;$n=0;
 ck($db->Connect($path),'connect');$db->SetFetchMode(ADODB_FETCH_ASSOC);
 ck($db->Execute('CREATE TABLE people (id INTEGER PRIMARY KEY, name TEXT NOT NULL, score INTEGER, comment TEXT)'),'create');
 ck($db->AutoExecute('people',['name'=>"O'Reilly",'score'=>7],'INSERT'),'auto insert: '.$db->ErrorMsg());
 eq($db->Insert_ID(),1,'auto ID');
 ck($db->AutoExecute('people',['name'=>'B','score'=>8],'INSERT'),'auto insert 2');
 ck($db->AutoExecute('people',['name'=>'C','score'=>9],'INSERT'),'auto insert 3');
 ck($db->AutoExecute('people',['score'=>10],'UPDATE','id=2'),'auto update: '.$db->ErrorMsg());
 eq($db->GetOne('SELECT score FROM people WHERE id=2'),10,'auto update value');
 eq($db->GetOne('SELECT name FROM people WHERE id=1'),"O'Reilly",'auto quote');
 eq($db->GetCol('SELECT score FROM people ORDER BY id'),[7,10,9],'getcol');
 eq($db->GetAssoc('SELECT id,name FROM people ORDER BY id'),[1=>"O'Reilly",2=>'B',3=>'C'],'getassoc');
 $r=$db->PageExecute('SELECT id,name FROM people ORDER BY id',2,2);ck($r!==false,'page execute: '.$db->ErrorMsg());eq($r->GetArray(),[['id'=>3,'name'=>'C']],'page results');eq($r->AbsolutePage(),2,'page number');eq($r->LastPageNo(),2,'last page');$r->Close();
 $r=$db->Execute('SELECT * FROM people WHERE id=1');$sql=$db->GetUpdateSQL($r,['name'=>'Changed']);ck(is_string($sql)&&$db->Execute($sql),'GetUpdateSQL: '.$db->ErrorMsg());$r->Close();eq($db->GetOne('SELECT name FROM people WHERE id=1'),'Changed','update SQL result');
 $r=$db->Execute('SELECT * FROM people WHERE id=-1');$sql=$db->GetInsertSQL($r,['name'=>'D','score'=>42]);ck(is_string($sql)&&$db->Execute($sql),'GetInsertSQL: '.$db->ErrorMsg());$r->Close();eq($db->GetOne('SELECT score FROM people WHERE id=4'),42,'insert SQL result');
 $ADODB_ACTIVE_CACHESECS=0; $ar=new ADODB_Active_Record('people',false,$db);ck($ar->Load('id=?',[1]),'active load');eq($ar->name,'Changed','active value');$ar->score=23;ck($ar->Save(),'active update: '.$db->ErrorMsg());eq($db->GetOne('SELECT score FROM people WHERE id=1'),23,'active persisted');
 $ar=new ADODB_Active_Record('people',false,$db);$ar->name='Active';$ar->score=17;ck($ar->Save(),'active insert: '.$db->ErrorMsg());eq($ar->id,5,'active id');ck($ar->Delete(),'active delete');eq($db->GetOne('SELECT COUNT(*) FROM people'),4,'active delete count');
 $dict=NewDataDictionary($db,'sqlite');ck(is_object($dict),'dictionary');$sql=$dict->CreateTableSQL('dict_test','id I KEY, name C(50) NOTNULL, score N DEFAULT 0');echo 'Dictionary SQL '.json_encode($sql)."\n";eq($dict->ExecuteSQLArray($sql,false),2,'dictionary create: '.$db->ErrorMsg());$sql=$dict->CreateIndexSQL('idx_dict_name','dict_test','name',['UNIQUE']);eq($dict->ExecuteSQLArray($sql,false),2,'dictionary index: '.$db->ErrorMsg());ck($db->MetaIndexes('dict_test',true)['idx_dict_name']['unique'],'dict unique');eq($dict->ExecuteSQLArray($dict->DropTableSQL('dict_test'),false),2,'dict drop');
 ck($db->Execute('CREATE TABLE textpk (id TEXT, PRIMARY KEY(id))'),'TEXT table primary key');eq($db->MetaIndexes('textpk',true)['PRIMARY']['columns'],['id'],'TEXT primary key metadata');
 ck($db->Execute('CREATE TABLE pairpk (id INTEGER, a INTEGER, PRIMARY KEY(id,a))'),'composite primary key');eq($db->MetaIndexes('pairpk',true)['PRIMARY']['columns'],['id','a'],'composite primary key metadata');
 eq($db->Execute('CREATE TABLE invalid (id INTEGER, PRIMARY KEY(other))'),false,'reject unknown primary key');
 eq($db->Execute('CREATE TABLE invalid (id INTEGER PRIMARY KEY, PRIMARY KEY(id))'),false,'reject duplicate primary key');
 ck($db->BeginTrans(),'explicit start');eq($db->StartTrans(),false,'reject mixed smart start');eq($db->CompleteTrans(),false,'reject mixed smart complete');ck($db->RollbackTrans(),'explicit transaction remains');
 $handler=static function(){};$db->raiseErrorFn=$handler;ck($db->StartTrans(),'start before close');ck($db->Close(),'close smart');eq($db->raiseErrorFn,$handler,'close restores error handler');eq($db->StartTrans(),false,'reject disconnected smart start');eq($db->transOff,0,'failed start clears nesting');eq($db->raiseErrorFn,$handler,'failed start restores handler');
 echo "$path: $n helper checks PASS\n";
}
$root=sys_get_temp_dir().'/grugletdb-m81-'.bin2hex(random_bytes(6));mkdir($root,0700);
function cleanup($path){if(!is_dir($path))return;foreach(scandir($path) as $f){if($f==='.'||$f==='..')continue;$p=$path.'/'.$f;if(is_dir($p)&&!is_link($p))cleanup($p);else unlink($p);}rmdir($path);}
try{
 $db=ADONewConnection('grugletdb');run($db,':memory:');
 $db=ADONewConnection('grugletdb');run($db,$root.'/local');
 if(function_exists('openssl_encrypt')){$db=ADONewConnection('grugletdb');$provider=new GrugletDB\Aes256Gcm(random_bytes(32));$db->configureStore(fn($p)=>new GrugletDB\LocalStore($p,encryption:$provider));run($db,$root.'/encrypted');}
}finally{cleanup($root);}
