<?php
/** TEST DOUBLE ONLY. Not ADOdb. Implements the reviewed 5.x driver hooks and
 * a small subset of public calls to exercise GrugletDB without vendor files.
 * Do not install or include in an application. */
const ADODB_FETCH_DEFAULT=0, ADODB_FETCH_NUM=1, ADODB_FETCH_ASSOC=2, ADODB_FETCH_BOTH=3;
const ADODB_ASSOC_CASE_NATIVE=2, ADODB_ASSOC_CASE=2;
$GLOBALS['ADODB_FETCH_MODE']=ADODB_FETCH_NUM;
#[AllowDynamicProperties] class ADOFieldObject {public $name='',$type='',$max_length=0;}
abstract class ADOConnection {
    public $dataProvider='native',$databaseType='',$replaceQuote="\\'",$nameQuote='"',$concat_operator='+',$hasLimit=false,$hasInsertID=false,$hasAffectedRows=false,$hasTransactions=true,$hasMoveFirst=false,$_bindInputArray=false;
    public $transOff=0,$transCnt=0,$fetchMode=false,$_connectionID=false,$_queryID=false,$customActualTypes=[],$raiseErrorFn=false,$rsPrefix='ADORecordSet_';
    public $genID=0,$charSet='',$fmtDate="'Y-m-d'",$fmtTimeStamp="'Y-m-d H:i:s'",$sysDate='',$sysTimeStamp='',$metaTablesSQL='',$hasGenID=false,$debug=false;
    protected $_transOK=true;
    abstract protected function _connect($h,$u,$p,$d);
    function Connect($h='',$u='',$p='',$d='',$forceNew=false){return $this->_connect($h,$u,$p,$d);}
    function PConnect($h='',$u='',$p='',$d=''){return $this->_pconnect($h,$u,$p,$d);}
    function Close(){return $this->_close();}
    function SetFetchMode($m){$old=$this->fetchMode;$this->fetchMode=$m;return $old;}
    public function Execute($sql,$inputarr=false){
        if ($inputarr!==false&&!is_array($inputarr))$inputarr=[$inputarr];
        $r=$this->_query($sql,$inputarr);if($r===false){if($this->raiseErrorFn)($this->raiseErrorFn)($this->databaseType,'EXECUTE',$this->ErrorNo(),$this->ErrorMsg(),$sql,$inputarr,$this);return false;}
        if($r===true)return new ADORecordSet_empty();
        $class=$this->rsPrefix.$this->databaseType;$rs=new $class($r,$this->fetchMode);$rs->connection=$this;$rs->Init();return $rs;
    }
    function GetAll($sql,$inputarr=false){$rs=$this->Execute($sql,$inputarr);if(!$rs)return false;$out=$rs->GetArray();$rs->Close();return $out;}
    function GetRow($sql,$inputarr=false){$rs=$this->Execute($sql,$inputarr);if(!$rs)return false;$out=$rs->EOF?[]:$rs->fields;$rs->Close();return $out;}
    function GetOne($sql,$inputarr=false){$r=$this->GetRow($sql,$inputarr);return $r?reset($r):false;}
    function GetCol($sql,$inputarr=false){$r=$this->GetAll($sql,$inputarr);return $r===false?false:array_map(fn($v)=>reset($v),$r);}
    function Insert_ID($table='',$column=''){return $this->_insertID($table,$column);}
    function Affected_Rows(){return $this->_affectedrows();}
    function MetaPrimaryKeys($table,$owner=false){$cols=$this->MetaColumns($table);if(!$cols)return false;$r=[];foreach($cols as $c)if($c->primary_key)$r[]=$c->name;return $r?:false;}
    function StartTrans($errfn='ADODB_TransMonitor'){if($this->transOff){$this->transOff++;return true;}$this->_transOK=true;$ok=$this->BeginTrans();$this->transOff=1;return $ok;}
    function FailTrans(){$this->_transOK=false;}
    function CompleteTrans($autoComplete=true){if($this->transOff>1){$this->transOff--;return true;}$this->transOff=0;if($this->_transOK&&$autoComplete)return $this->CommitTrans();$this->RollbackTrans();return false;}
    function qstr($s,$magic_quotes=false){return "'".str_replace("'",$this->replaceQuote,$s)."'";}
}
class ADORecordSet {
    public $databaseType='',$canSeek=false,$_queryID,$_numOfRows=0,$_numOfFields=0,$fields=false,$EOF=true,$BOF=false,$fetchMode,$adodbFetchMode,$connection;
    protected $_currentRow=-1,$_closed=false;
    function __construct($queryID,$mode=false){$this->_queryID=$queryID;$this->fetchMode=$this->adodbFetchMode=$mode===false?$GLOBALS['ADODB_FETCH_MODE']:$mode;}
    function Init(){$this->_initrs();if($this->_numOfRows&&$this->_numOfFields){$this->_currentRow=0;$this->EOF=!$this->_fetch();}}
    protected function _initrs(){}
    protected function _fetch(){}
    function _seek($row){}
    function FetchField($fieldOffset){return false;}
    function FetchRow(){if($this->EOF)return false;$r=$this->fields;$this->MoveNext();return $r;}
    function MoveNext(){if(!$this->EOF){$this->_currentRow++;if($this->_fetch())return true;}$this->EOF=true;return false;}
    function Move($rowNumber=0){if($rowNumber<0||$rowNumber>=$this->_numOfRows){$this->EOF=true;return false;}$this->_currentRow=$rowNumber;$this->EOF=!($this->_seek($rowNumber)&&$this->_fetch());return !$this->EOF;}
    function MoveFirst(){return $this->Move(0);}
    function GetArray($nRows=-1){$r=[];while(!$this->EOF&&count($r)!==$nRows)$r[]=$this->FetchRow();return $r;}
    function RecordCount(){return $this->_numOfRows;}
    function FieldCount(){return $this->_numOfFields;}
    function Close(){if(!$this->_closed){$this->_closed=true;return $this->_close();}return true;}
    function _close(){}
}
class ADORecordSet_empty {public $EOF=true,$fields=false;function Close(){return true;}function RecordCount(){return 0;}}
function ADONewConnection($db=''){return ($GLOBALS['ADODB_NEWCONNECTION']??fn()=>false)($db);}
/** Minimal stand-in for ADODB_DataDict: only what the GrugletDB dictionary calls. */
abstract class ADODB_DataDict {public $connection,$dataProvider,$upperName,$quote='"',$serverInfo=[],$debug=false;
    function TableName($name){return $name;}
    function NameQuote($name=null,$allowBrackets=false){return preg_match('/\A\w+\z/',(string)$name)?$name:$this->quote.$name.$this->quote;}}
