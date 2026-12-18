<?php
/** Run against official library: php -n tests/adodb/integration.php /path/to/adodb.inc.php
 * Or against explicitly labeled test double: php -n tests/adodb/integration.php --double */
require __DIR__ . '/strict.php';
$arg=$argv[1]??'';
if($arg==='--double'){require __DIR__.'/contract-double.php';$mode='CONTRACT DOUBLE';}
else{if(!is_file($arg)){fwrite(STDERR,"Supply official adodb.inc.php or --double\n");exit(2);}require $arg;$mode='OFFICIAL ADOdb';}
require __DIR__.'/../../drivers/adodb/register.php';
function check($ok,$label){global $checks;if(!$ok)throw new RuntimeException('FAIL '.$label);++$checks;}
function eq($a,$b,$label){check($a===$b,$label.' actual='.var_export($a,true));}
function cleanup($path){if(!is_dir($path))return;foreach(scandir($path) as $f){if($f==='.'||$f==='..')continue;$p=$path.'/'.$f;if(is_dir($p)&&!is_link($p))cleanup($p);else unlink($p);}rmdir($path);}
function tests($backend,$dir){global $checks;$checks=0;
    $db=ADONewConnection('grugletdb');check($db instanceof ADODB_grugletdb,'factory registration');
    $provider=null;
    if($backend==='encrypted'){$provider=new GrugletDB\Aes256Gcm(random_bytes(32));$db->configureStore(fn($p)=>new GrugletDB\LocalStore($p,encryption:$provider));}
    $path=$backend==='memory'?':memory:':$dir;check($db->Connect($path),'connect: '.$db->ErrorMsg());
    $db->SetFetchMode(ADODB_FETCH_ASSOC);
    check($db->Execute('CREATE TABLE customers (id INTEGER PRIMARY KEY, name TEXT NOT NULL, email TEXT UNIQUE, credit REAL DEFAULT 0, payload BLOB)')!==false,'create');
    check($db->Execute('CREATE INDEX idx_name_credit ON customers(name, credit)')!==false,'index');
    $st=$db->Prepare('INSERT INTO customers (name,email,credit,payload) VALUES (?,?,?,?)');check($st!==false,'prepare');
    $evil="O'Reilly ? --'; DROP TABLE customers; --";
    check($db->Execute($st,[$evil,'a@x',10.5,new GrugletDB\Sql\Blob("\x00\xff")])!==false,'prepared insert: '.$db->ErrorMsg());
    eq($db->Insert_ID(),1,'insert id');eq($db->Affected_Rows(),1,'affected');
    check($db->Execute($st,['Beta','b@x',20,null])!==false,'prepared reuse');
    eq($db->Insert_ID(),2,'second insert id');
    eq($db->GetOne('SELECT name FROM customers WHERE id=?',[1]),$evil,'bound injection literal');
    eq($db->GetOne("SELECT '?' AS question FROM customers WHERE id=?",[1]),'?','question literal');
    eq($db->GetOne('SELECT name FROM customers WHERE id=:id',['id'=>2]),'Beta','named bind');
    eq($db->GetOne('SELECT payload FROM customers WHERE id=?',[1]),"\x00\xff",'blob fetch');
    eq($db->GetRow('SELECT id,name FROM customers WHERE id=2'),['id'=>2,'name'=>'Beta'],'get row');
    eq($db->GetAll('SELECT id FROM customers ORDER BY id'),[['id'=>1],['id'=>2]],'get all');
    $db->SetFetchMode(ADODB_FETCH_NUM);eq($db->GetRow('SELECT id,name FROM customers WHERE id=2'),[2,'Beta'],'numeric fetch');
    $db->SetFetchMode(ADODB_FETCH_BOTH);$r=$db->Execute('SELECT id,name FROM customers ORDER BY id');eq($r->RecordCount(),2,'record count');eq($r->FieldCount(),2,'field count');eq($r->fields['id'],1,'both assoc');eq($r->fields[0],1,'both numeric');eq($r->FetchField(1)->name,'name','fetch field');check($r->MoveNext(),'move next');eq($r->fields('name'),'Beta','fields accessor');check($r->MoveFirst(),'seek');eq($r->fields[0],1,'seek position');$r->Close();
    $db->SetFetchMode(ADODB_FETCH_ASSOC);$r=$db->Execute('SELECT id,name FROM customers WHERE id=-100');check($r->EOF,'empty result');eq($r->FieldCount(),2,'empty metadata');eq($r->RecordCount(),0,'empty count');eq($r->FetchField(1)->name,'name','empty field name');$r->Close();
    $r=$db->SelectLimit('SELECT id FROM customers ORDER BY id;',1,1);check($r!==false,'pagination: '.$db->ErrorMsg());eq($r->FetchRow(),['id'=>2],'limit offset');$r->Close();
    $r=$db->SelectLimit('SELECT id FROM customers WHERE id>? ORDER BY id',-1,1,[0]);eq($r->FetchRow(),['id'=>2],'limit -1 binds');$r->Close();
    eq($db->SelectLimit('SELECT id FROM customers LIMIT 1',1,0),false,'reject nested limit');
    eq($db->MetaTables(),['customers'],'tables');eq($db->MetaTables('TABLES',false,'cust%'),['customers'],'table mask');eq($db->MetaTables('VIEWS'),[],'views');
    $cols=$db->MetaColumns('CUSTOMERS');check(isset($cols['ID'],$cols['NAME'],$cols['EMAIL'],$cols['CREDIT']),'meta columns');check($cols['ID']->primary_key&&$cols['ID']->auto_increment,'primary key metadata');check($cols['NAME']->not_null,'notnull');eq($cols['CREDIT']->type,'REAL','declared type');eq($db->MetaPrimaryKeys('customers'),['id'],'primary keys');eq($db->MetaType($cols['ID']),'I','meta type');
    $idx=$db->MetaIndexes('customers',true);eq($idx['idx_name_credit']['columns'],['name','credit'],'compound index');eq($idx['PRIMARY']['unique'],true,'primary index');check(count($idx)===3,'unique autoindex');
    check($db->BeginTrans(),'begin');check($db->Execute('UPDATE customers SET credit=99 WHERE id=1')!==false,'update');eq($db->Affected_Rows(),1,'update affected');check($db->RollbackTrans(),'rollback');eq($db->GetOne('SELECT credit FROM customers WHERE id=1'),10.5,'rollback value');
    check($db->BeginTrans(),'begin commit');check($db->Execute('UPDATE customers SET credit=11 WHERE id=1')!==false,'update commit');check($db->CommitTrans(),'commit');eq($db->GetOne('SELECT credit FROM customers WHERE id=1'),11.0,'committed value');
    check($db->StartTrans(),'smart begin');check($db->Execute('UPDATE customers SET credit=100 WHERE id=1')!==false,'smart update');eq($db->Execute('INSERT INTO customers (name,email) VALUES (?,?)',['Dup','a@x']),false,'constraint error');check($db->ErrorNo()!==0&&$db->ErrorMsg()!=='','error reporting');eq($db->CompleteTrans(),false,'smart rollback');eq($db->GetOne('SELECT credit FROM customers WHERE id=1'),11.0,'smart rollback value');
    check($db->StartTrans(),'smart commit start');check($db->StartTrans(),'nested smart');check($db->Execute('UPDATE customers SET credit=12 WHERE id=1')!==false,'nested update');check($db->CompleteTrans(),'nested complete');check($db->CompleteTrans(),'smart commit');eq($db->GetOne('SELECT credit FROM customers WHERE id=1'),12.0,'smart commit value');
    check($db->StartTrans(),'smart raw guard');eq($db->Execute('COMMIT'),false,'raw commit rejected');eq($db->CompleteTrans(),false,'smart guard rollback');
    check($db->BeginTrans(),'DDL transaction');check($db->Execute('CREATE TABLE tmp (id INTEGER PRIMARY KEY)')!==false,'DDL');check(in_array('tmp',$db->MetaTables(),true),'uncommitted metadata');check($db->RollbackTrans(),'DDL rollback');eq($db->MetaTables(),['customers'],'metadata rollback');
    eq($db->Execute('SELECT id FROM missing'),false,'missing table');eq($db->Execute('SELECT id FROM customers WHERE id=?'),false,'missing bind');eq($db->CacheExecute(30,'SELECT name FROM customers'),false,'disk cache blocked');
    if($backend!=='memory'){
        $other=ADONewConnection('grugletdb');if($provider)$other->configureStore(fn($p)=>new GrugletDB\LocalStore($p,encryption:$provider));
        check($other->Connect($path),'second connection');check($db->BeginTrans()&&$other->BeginTrans(),'overlapping transaction start');
        check($db->Execute('UPDATE customers SET credit=credit+1 WHERE id=1')!==false,'first writer');check($other->Execute('UPDATE customers SET credit=credit+1 WHERE id=1')!==false,'second writer');
        check($db->CommitTrans(),'winning commit');eq($other->CommitTrans(),false,'conflicting commit');eq($other->ErrorNo(),5,'conflict code');
        eq($db->GetOne('SELECT credit FROM customers WHERE id=1'),13.0,'no lost update');check($other->Close(),'second close');
        if($provider){$wrong=ADONewConnection('grugletdb');$wrong->configureStore(fn($p)=>new GrugletDB\LocalStore($p,encryption:new GrugletDB\Aes256Gcm(random_bytes(32))));eq($wrong->Connect($path),false,'wrong key rejected on connect');check($wrong->ErrorNo()!==0,'wrong key error');}
    }
    check($db->releaseStatement($st)&&$st===false,'release statement');
    check($db->BeginTrans(),'close rollback begin');check($db->Execute('DELETE FROM customers')!==false,'delete');check($db->Close(),'close rollback');
    if($backend!=='memory'){check($db->Connect($path),'reconnect');eq($db->GetOne('SELECT COUNT(*) FROM customers'),2,'close rolled back');check($db->Close(),'reclose');}
    echo "$backend: $checks checks PASS\n";
}
echo "Runtime: $mode; PHP ".PHP_VERSION."\n";
$root=sys_get_temp_dir().'/grugletdb-m8-'.bin2hex(random_bytes(6));mkdir($root,0700);
try {tests('memory',$root.'/unused');tests('local',$root.'/local');if(function_exists('openssl_encrypt'))tests('encrypted',$root.'/encrypted');else echo "encrypted: SKIP OpenSSL unavailable\n";}finally{cleanup($root);}
