<?php
/** Executed by remote.py against the M7 HTTP simulator; not live AWS. */
$runtime=$argv[1];require $runtime==='--double'?__DIR__.'/../../tests/adodb/contract-double.php':$runtime;
require __DIR__.'/../../drivers/adodb/register.php';require __DIR__.'/../../src/Remote/S3Store.php';
function check($b,$s){if(!$b)throw new RuntimeException($s);}
$mode=$argv[2];$prefix=$argv[3];$action=$argv[4];$encrypted=$mode==='encrypted';
$db=ADONewConnection('grugletdb');$db->configureStore(function($path)use($encrypted,$action){
    $http=new GrugletDB\S3HttpTransport(new GrugletDB\S3Signer('TESTACCESS','test-secret-not-a-real-key','test-session','us-east-1'),getenv('GRUGLETDB_M7_ENDPOINT'),'test-bucket',10,true);
    return new GrugletDB\S3Store($http,$path,$encrypted?new GrugletDB\Aes256Gcm(str_repeat('K',32)):null,$action==='init',rangePacks:true);
},'lsm-packed',0);
check($db->Connect($prefix),$db->ErrorMsg());$db->SetFetchMode(ADODB_FETCH_ASSOC);
if($action==='init'){
    check($db->Execute('CREATE TABLE t(id INTEGER PRIMARY KEY, v TEXT UNIQUE)')!==false,$db->ErrorMsg());
    check($db->Execute('INSERT INTO t VALUES(?,?)',[1,'alpha'])!==false,$db->ErrorMsg());
    check($db->MetaTables()===['t'],'metadata');check($db->MetaPrimaryKeys('t')===['id'],'primary');
    check($db->BeginTrans(),'begin');check($db->Execute('UPDATE t SET v=? WHERE id=1',['beta'])!==false,$db->ErrorMsg());check($db->RollbackTrans(),'rollback');check($db->GetOne('SELECT v FROM t WHERE id=1')==='alpha','rollback value');
    echo "PASS $mode SQL, metadata, transaction\n";
}elseif($action==='fault-before'||$action==='fault-after'){
    echo "READY\n";flush();fgets(STDIN);
    try{$db->Execute('INSERT INTO t VALUES(?,?)',[2,'uncertain']);throw new RuntimeException('Expected UnknownCommit');}
    catch(GrugletDB\UnknownCommit $e){check($db->unknownTransactionId()===$e->transactionId&&$e->transactionId!==null,'preserve transaction ID');check($db->transactionCommitted($e->transactionId)===null,'absence from history must stay unresolved (negative search is not proof against an in-flight request)');}
    try{$db->Execute('SELECT * FROM t');throw new RuntimeException('Expected unresolved guard');}catch(GrugletDB\UnknownCommit){}
    echo "PASS $mode $action: uncertain commit throws, transaction ID preserved, further execution blocked\n";
}else throw new RuntimeException('unknown action');
$db->Close();
