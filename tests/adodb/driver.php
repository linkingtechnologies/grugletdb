<?php
/** ADOdb driver features for Camila: sequences, dates, SET NAMES, metadata, schema XML and data dictionary.
 * Run: php -n tests/adodb/driver.php --double | /path/to/adodb.inc.php [work-dir] */
require __DIR__ . '/strict.php';
$arg = $argv[1] ?? '';
if ($arg === '--double') {
    require __DIR__ . '/contract-double.php';
    $mode = 'CONTRACT DOUBLE';
    $GLOBALS['ADODB_FETCH_MODE'] = 0; // ADOdb's own default (ADODB_FETCH_DEFAULT), not the double's NUM
} else {
    if (!is_file($arg)) {
        fwrite(STDERR, "Supply official adodb.inc.php or --double\n");
        exit(2);
    }
    require $arg;
    $dict = dirname($arg) . '/adodb-datadict.inc.php';
    if (is_file($dict)) require_once $dict;
    $mode = 'OFFICIAL ADOdb';
}
require __DIR__ . '/../../drivers/adodb/register.php';

$checks = 0;
function check(bool $ok, string $label): void {
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL ' . $label);
    ++$checks;
}
function eq(mixed $a, mixed $b, string $label): void {
    check($a === $b, $label . ' actual=' . var_export($a, true));
}
function rm(string $path): void {
    if (!is_dir($path)) return;
    foreach (scandir($path) as $f) {
        if ($f === '.' || $f === '..') continue;
        $p = $path . '/' . $f;
        if (is_dir($p) && !is_link($p)) rm($p);
        else unlink($p);
    }
    rmdir($path);
}
function connect(string $backend, string $dir): ADODB_grugletdb {
    $db = ADONewConnection('grugletdb');
    if ($backend === 'encrypted') {
        static $key = null;
        $key ??= random_bytes(32);
        $db->configureStore(fn ($p) => new GrugletDB\LocalStore($p, encryption: new GrugletDB\Aes256Gcm($key)));
    }
    check($db->Connect($backend === 'memory' ? ':memory:' : $dir), 'connect ' . $db->ErrorMsg());
    $db->SetFetchMode(ADODB_FETCH_NUM);
    return $db;
}

date_default_timezone_set('UTC');
$base = sys_get_temp_dir() . '/gdb-m128-adodb-' . bin2hex(random_bytes(4));
mkdir($base);
try {
    foreach (['memory', 'plain', 'encrypted'] as $backend) {
        $dir = $base . '/' . $backend;
        $db = connect($backend, $dir);

        // ---- sequences
        eq($db->GenID('s1'), 1, "$backend GenID first");
        eq($db->GenID('s1'), 2, "$backend GenID second");
        eq($db->GenID('s2', 100), 100, "$backend GenID start");
        eq($db->GenID('s2', 7), 101, "$backend GenID ignores later start");
        check($db->CreateSequence('s3', 10) === true, "$backend CreateSequence");
        eq($db->GenID('s3'), 10, "$backend CreateSequence start");
        check($db->CreateSequence('s3') === false && $db->ErrorMsg() !== '', "$backend CreateSequence twice fails");
        eq($db->GenID('bad name'), false, "$backend GenID invalid name");
        eq($db->GenID('x"; DROP TABLE s1; --'), false, "$backend GenID injection refused");
        eq($db->GetOne('SELECT id FROM s1'), 2, "$backend sequence table readable");
        $db->BeginTrans();
        eq($db->GenID('s1'), 3, "$backend GenID in transaction");
        $db->RollbackTrans();
        eq($db->GenID('s1'), 4, "$backend sequence survives rollback");
        $db->StartTrans();
        eq($db->GenID('s1'), 5, "$backend GenID in smart transaction");
        $db->FailTrans();
        $db->CompleteTrans();
        eq($db->GenID('s1'), 6, "$backend sequence survives failed smart transaction");
        eq($db->GenIDBlock('s4', 5, 100), 100, "$backend GenIDBlock creates the sequence");
        eq($db->GenIDBlock('s4', 3), 105, "$backend GenIDBlock follows the previous block");
        eq($db->GenID('s4'), 108, "$backend GenID after a block");
        eq($db->GenIDBlock('s4', 0), false, "$backend GenIDBlock refuses an empty block");
        eq($db->GenIDBlock('plain_missing;', 2), false, "$backend GenIDBlock invalid name");
        $first = $db->GenIDBlock('s4', 10);
        $db->BeginTrans();
        check($db->Execute('CREATE TABLE block_t(id INTEGER PRIMARY KEY)') !== false, "$backend block table");
        check($db->Execute('INSERT INTO block_t VALUES(?)', [$first]) !== false, "$backend block insert");
        check($db->CommitTrans() === true, "$backend transaction using a reserved block commits");
        check($db->DropSequence('s3') === true, "$backend DropSequence");
        check($db->DropSequence('s3') === false, "$backend DropSequence twice fails");
        eq($db->GenID('s3', 5), 5, "$backend sequence recreated after drop");
        check($db->Execute('CREATE TABLE plain_t(x TEXT)') !== false, "$backend plain table");
        eq($db->GenID('plain_t'), false, "$backend GenID on a table that is not a sequence");
        if ($backend !== 'memory') {
            $db->Close();
            $db = connect($backend, $dir);
            eq($db->GenID('s1'), 7, "$backend sequence persists");
            eq($db->GenID('s2'), 102, "$backend second sequence persists");
            // A second connection to the same store takes the next numbers: never a duplicate.
            $other = connect($backend, $dir);
            $seen = [];
            for ($i = 0; $i < 20; $i++) {
                $seen[] = $db->GenID('shared');
                $seen[] = $other->GenID('shared');
            }
            eq($seen, range(1, 40), "$backend two connections interleave without duplicates");
            $other->Close();
        }

        // ---- dates
        eq($db->BindTimeStamp('2024-03-15 13:45:10'), '2024-03-15 13:45:10', "$backend BindTimeStamp text");
        eq($db->BindTimeStamp('2024-03-15T13:45:10.987'), '2024-03-15 13:45:10', "$backend BindTimeStamp ISO");
        eq($db->BindTimeStamp('2024-03-15'), '2024-03-15 00:00:00', "$backend BindTimeStamp date only");
        eq($db->BindTimeStamp(1710510310), '2024-03-15 13:45:10', "$backend BindTimeStamp unix");
        eq($db->BindTimeStamp('1710510310'), '2024-03-15 13:45:10', "$backend BindTimeStamp unix text");
        eq($db->BindTimeStamp('20240315134510'), '2024-03-15 13:45:10', "$backend BindTimeStamp 14 digits");
        eq($db->BindTimeStamp(new DateTimeImmutable('2024-03-15 13:45:10')), '2024-03-15 13:45:10', "$backend BindTimeStamp object");
        eq($db->BindTimeStamp("'2024-03-15 13:45:10'"), '2024-03-15 13:45:10', "$backend BindTimeStamp quoted");
        eq($db->BindTimeStamp('2024-03-15 13:45:10+02:00'), '2024-03-15 11:45:10', "$backend BindTimeStamp zone to default");
        eq($db->BindTimeStamp(null), null, "$backend BindTimeStamp null");
        eq($db->BindTimeStamp(''), null, "$backend BindTimeStamp empty");
        eq($db->BindTimeStamp('2024-02-30 00:00:00'), false, "$backend BindTimeStamp bad date");
        check($db->ErrorMsg() !== '', "$backend BindTimeStamp error text");
        eq($db->BindTimeStamp('garbage'), false, "$backend BindTimeStamp garbage");
        eq($db->BindDate('2024-03-15 13:45:10'), '2024-03-15', "$backend BindDate");
        eq($db->BindDate(1710510310), '2024-03-15', "$backend BindDate unix");
        eq($db->DBTimeStamp(1710510310), "'2024-03-15 13:45:10'", "$backend DBTimeStamp");
        eq($db->DBDate('2024-03-15'), "'2024-03-15'", "$backend DBDate");
        eq($db->DBTimeStamp(null), 'null', "$backend DBTimeStamp null");
        check($db->Execute('CREATE TABLE ev(id INTEGER PRIMARY KEY, at TIMESTAMP)') !== false, "$backend ev table");
        check($db->Execute('INSERT INTO ev VALUES(?,?)', [1, $db->BindTimeStamp(1710510310)]) !== false, "$backend bind insert");
        check($db->Execute('INSERT INTO ev VALUES(?,?)', [2, $db->BindTimeStamp(null)]) !== false, "$backend bind null");
        eq($db->GetOne("SELECT strftime('%s', at) FROM ev WHERE id = 1"), '1710510310', "$backend SQLite reads the bound timestamp");
        eq($db->GetOne("SELECT date(at, '+1 month') FROM ev WHERE id = 1"), '2024-04-15', "$backend date arithmetic on bound value");
        eq($db->GetOne('SELECT at FROM ev WHERE id = 2'), null, "$backend NULL timestamp stays NULL");
        eq(strlen((string) $db->GetOne('SELECT ' . $db->sysTimeStamp)), 19, "$backend sysTimeStamp");
        eq(strlen((string) $db->GetOne('SELECT ' . $db->sysDate)), 10, "$backend sysDate");

        // ---- SET NAMES
        foreach (["SET NAMES utf8", "set names 'utf8mb4'", 'SET NAMES "UTF-8";', 'SET NAMES `utf8` COLLATE utf8_general_ci', 'SET CHARACTER SET utf8', 'SET CHARSET utf8mb4'] as $sql)
            check($db->Execute($sql) !== false, "$backend accepts $sql");
        foreach (['SET NAMES latin1', "SET NAMES 'cp1252'", 'SET NAMES'] as $sql)
            check($db->Execute($sql) === false, "$backend refuses $sql");
        check($db->SetCharSet('utf8') === true && $db->GetCharSet() === 'utf8', "$backend SetCharSet utf8");
        check($db->SetCharSet('latin1') === false, "$backend SetCharSet latin1");
        check($db->Execute("INSERT INTO ev VALUES(3, 'SET NAMES latin1')") !== false, "$backend a string that looks like SET NAMES is data");
        eq($db->GetOne('SELECT at FROM ev WHERE id = 3'), 'SET NAMES latin1', "$backend SET NAMES text stored");

        // ---- metadata
        $db->SetFetchMode(ADODB_FETCH_ASSOC);
        foreach ([
            'CREATE TABLE "Customer Data"(Id INTEGER PRIMARY KEY AUTOINCREMENT, Name VARCHAR(50) NOT NULL, Note TEXT, Credit DECIMAL(10,2) DEFAULT 1.5, Born DATE, Seen DATETIME DEFAULT CURRENT_TIMESTAMP, Active BOOLEAN DEFAULT 1, Pic BLOB, Tag TEXT DEFAULT \'x y\')',
            'CREATE UNIQUE INDEX cust_name ON "Customer Data"(Name)',
            'CREATE INDEX cust_born ON "Customer Data"(Born, Credit)',
            'CREATE TABLE link(a INTEGER, b INTEGER, PRIMARY KEY(a, b))'
        ] as $sql)
            check($db->Execute($sql) !== false, "$backend ddl: " . $db->ErrorMsg());
        // ADOdb names the columns by upper-case name unless the global fetch mode is ADODB_FETCH_NUM.
        $globalMode = $GLOBALS['ADODB_FETCH_MODE'] ?? null;
        $GLOBALS['ADODB_FETCH_MODE'] = 0;
        $cols = $db->MetaColumns('Customer Data');
        $GLOBALS['ADODB_FETCH_MODE'] = ADODB_FETCH_NUM;
        eq(array_keys($db->MetaColumns('Customer Data')), [0, 1, 2, 3, 4, 5, 6, 7, 8], "$backend MetaColumns numeric keys in NUM mode");
        $GLOBALS['ADODB_FETCH_MODE'] = $globalMode;
        eq(array_keys($cols), ['ID', 'NAME', 'NOTE', 'CREDIT', 'BORN', 'SEEN', 'ACTIVE', 'PIC', 'TAG'], "$backend MetaColumns keys");
        eq($cols['NAME']->name, 'Name', "$backend MetaColumns keeps the declared case");
        eq([$cols['NAME']->type, $cols['NAME']->max_length, $cols['NAME']->not_null], ['VARCHAR', 50, true], "$backend MetaColumns varchar");
        eq([$cols['CREDIT']->type, $cols['CREDIT']->max_length, $cols['CREDIT']->scale], ['DECIMAL', 10, 2], "$backend MetaColumns decimal");
        eq([$cols['ID']->primary_key, $cols['ID']->auto_increment], [true, true], "$backend MetaColumns key");
        eq([$cols['CREDIT']->has_default, $cols['CREDIT']->default_value], [true, '1.5'], "$backend MetaColumns default");
        eq($cols['SEEN']->has_default, true, "$backend MetaColumns expression default");
        eq($cols['SEEN']->default_value, 'CURRENT_TIMESTAMP', "$backend MetaColumns expression default text");
        eq([$cols['NOTE']->has_default, $cols['NOTE']->not_null], [false, false], "$backend MetaColumns plain");
        eq($cols['TAG']->default_value, 'x y', "$backend MetaColumns text default");
        $meta = array_map(fn ($c) => $db->MetaType($c), $cols);
        eq(array_values($meta), ['I', 'C', 'X', 'N', 'D', 'T', 'L', 'B', 'X'], "$backend MetaType");
        eq([$db->MetaType('VARCHAR(20)'), $db->MetaType('INT'), $db->MetaType('FLOAT'), $db->MetaType('CLOB')], ['C', 'I', 'N', 'X'], "$backend MetaType names");
        eq($db->MetaPrimaryKeys('Customer Data'), ['Id'], "$backend MetaPrimaryKeys");
        eq($db->MetaPrimaryKeys('link'), ['a', 'b'], "$backend MetaPrimaryKeys composite");
        eq($db->MetaPrimaryKeys('ev') , ['id'], "$backend MetaPrimaryKeys rowid alias");
        $ix = $db->MetaIndexes('Customer Data');
        eq($ix['cust_name'], ['unique' => true, 'columns' => ['Name']], "$backend MetaIndexes unique");
        eq($ix['cust_born']['columns'], ['Born', 'Credit'], "$backend MetaIndexes columns");

        // ---- names are shown as they were declared and matched without regard to case
        $mixed = connect('memory', '');
        check($mixed->Execute('CREATE TABLE ParentTable(KeyId INTEGER PRIMARY KEY)') !== false, "$backend mixed case parent");
        check($mixed->Execute('CREATE TABLE ChildTable(OwnerId INTEGER REFERENCES ParentTable(KeyId))') !== false, "$backend mixed case child");
        check($mixed->Execute('CREATE INDEX IxOwner ON childtable(ownerid)') !== false, "$backend mixed case index");
        eq($mixed->MetaTables('TABLE'), ['ChildTable', 'ParentTable'], "$backend MetaTables keeps the case");
        eq(array_keys($mixed->MetaIndexes('CHILDTABLE')), ['IxOwner'], "$backend MetaIndexes keeps the case");
        eq($mixed->metaForeignKeys('childtable'), ['ParentTable' => ['OwnerId=KeyId']], "$backend metaForeignKeys keeps the case");
        $mixed->Close();

        // ---- schema XML
        $xml = $db->ExtractSchema();
        check(str_starts_with($xml, "<?xml version=\"1.0\"?>\n<schema version=\"0.3\">\n"), "$backend schema header");
        check(str_contains($xml, "<table name=\"Customer Data\">"), "$backend schema table");
        check(str_contains($xml, "<field name=\"Name\" type=\"C\" size=\"50\">\n      <KEY/>") === false, "$backend schema Name is not a key");
        check(str_contains($xml, "<field name=\"Name\" type=\"C\" size=\"50\">\n      <NOTNULL/>\n    </field>"), "$backend schema Name");
        check(str_contains($xml, "<field name=\"Id\" type=\"I\">\n      <KEY/>\n      <AUTOINCREMENT/>\n    </field>"), "$backend schema Id");
        check(str_contains($xml, "<field name=\"Credit\" type=\"N\" size=\"10\">\n      <DEFAULT value=\"1.5\"/>"), "$backend schema Credit");
        check(str_contains($xml, "<field name=\"Seen\" type=\"T\">\n      <DEFTIMESTAMP/>\n    </field>"), "$backend schema current timestamp default");
        check(str_contains($xml, "<index name=\"cust_name\">\n      <UNIQUE/>\n      <col>Name</col>\n    </index>"), "$backend schema unique index");
        check(str_contains($xml, "<field name=\"a\" type=\"I\">\n      <KEY/>\n    </field>"), "$backend schema composite key");
        check(!str_contains($xml, 'sqlite_autoindex'), "$backend schema hides automatic indexes");
        if (function_exists('simplexml_load_string')) {
            check(simplexml_load_string($xml) !== false, "$backend schema is well formed");
            // Round trip: build the schema in a fresh database and extract it again.
            $copy = connect('memory', '');
            check($copy->CreateFromSchema($xml) === true, "$backend CreateFromSchema: " . $copy->ErrorMsg());
            $xml2 = $copy->ExtractSchema();
            eq($xml2, $xml, "$backend schema round trip");
            check($copy->CreateFromSchema($xml) === false, "$backend CreateFromSchema twice fails");
            check($copy->CreateFromSchema('<nope/>') === false, "$backend CreateFromSchema refuses other XML");
            check($copy->CreateFromSchema('<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><schema version="0.3"><table name="&e;"><field name="a" type="I"/></table></schema>') !== true || !str_contains(implode(',', $copy->MetaTables()), 'root:'), "$backend entities are not loaded");
            $copy->Close();
        }

        // ---- data dictionary
        if (class_exists('ADODB_DataDict', false)) {
            $dict = $db->NewDataDictionary();
            eq([$dict->ActualType('C'), $dict->ActualType('X'), $dict->ActualType('I'), $dict->ActualType('T'), $dict->ActualType('D'), $dict->ActualType('B'), $dict->ActualType('N'), $dict->ActualType('L')],
                ['VARCHAR', 'TEXT', 'INTEGER', 'DATETIME', 'DATE', 'BLOB', 'NUMERIC', 'BOOLEAN'], "$backend ActualType");
            eq($dict->DropColumnSQL('t', 'a, b'), ['ALTER TABLE t DROP COLUMN a', 'ALTER TABLE t DROP COLUMN b'], "$backend DropColumnSQL");
            eq($dict->RenameColumnSQL('t', 'a', 'c'), ['ALTER TABLE t RENAME COLUMN a TO c'], "$backend RenameColumnSQL");
            eq($dict->AlterColumnSQL('t', 'a I'), [], "$backend AlterColumnSQL unsupported");
            if ($mode === 'OFFICIAL ADOdb') {
                // The real base class builds the CREATE statements; the dictionary only names the SQLite types.
                $create = $dict->CreateTableSQL('dd_made', 'id I AUTO KEY, name C(50) NOTNULL, born D, seen T DEFAULT CURRENT_TIMESTAMP, price N(10.2) DEFAULT 0, note X, pic B, ok L');
                check($db->Execute($create[0]) !== false, "$backend dictionary CREATE TABLE runs: " . $db->ErrorMsg() . ' ' . $create[0]);
                $m = $db->MetaColumns('dd_made');
                eq(array_map(fn ($c) => $db->MetaType($c), $m) === ['ID' => 'I', 'NAME' => 'C', 'BORN' => 'D', 'SEEN' => 'T', 'PRICE' => 'N', 'NOTE' => 'X', 'PIC' => 'B', 'OK' => 'L'], true, "$backend dictionary types round trip: " . json_encode(array_map(fn ($c) => $c->type, $m)));
                eq($db->MetaColumns('dd_made')['ID']->auto_increment, true, "$backend dictionary AUTO KEY");
                foreach ($dict->CreateIndexSQL('dd_made_name', 'dd_made', 'name', ['UNIQUE']) as $sql) check($db->Execute($sql) !== false, "$backend dictionary index");
                check(isset($db->MetaIndexes('dd_made')['dd_made_name']), "$backend dictionary index visible");
                foreach ($dict->RenameTableSQL('dd_made', 'dd_renamed') as $sql) check($db->Execute($sql) !== false, "$backend dictionary rename table");
                foreach ($dict->DropTableSQL('dd_renamed') as $sql) check($db->Execute($sql) !== false, "$backend dictionary drop table");
                // ADOdb's schema classes need ext-xml, which `php -n` does not load on Linux distributions.
                if (!function_exists('xml_parser_create')) echo "SKIP $backend ADOdb XML schema: ext-xml not loaded", PHP_EOL;
                else {
                    // Real xmlschema: extract with ADOdb's own class and rebuild from the XML.
                    $xmlDir = dirname($arg);
                    require_once $xmlDir . '/adodb-xmlschema03.inc.php';
                    $db->SetFetchMode(ADODB_FETCH_NUM);
                    // (ADOdb does not quote table names while extracting, so use plain ones here.)
                    $plain = connect('memory', '');
                    foreach ([
                        'CREATE TABLE cust(id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(50) NOT NULL, born DATE, seen DATETIME DEFAULT CURRENT_TIMESTAMP, price DECIMAL(10,2) DEFAULT 0)',
                        'CREATE UNIQUE INDEX cust_name ON cust(name)'
                    ] as $sql) check($plain->Execute($sql) !== false, "$backend plain schema");
                    $schema = new adoSchema($plain);
                    $xml3 = $schema->ExtractSchema();
                    check(is_string($xml3) && str_contains($xml3, '<table name="cust">'), "$backend ADOdb ExtractSchema works on the driver");
                    check(str_contains($xml3, '<field name="id" type="I"') && str_contains($xml3, '<field name="name" type="C" size="50">'), "$backend ADOdb ExtractSchema types");
                    $fresh = connect('memory', '');
                    $s2 = new adoSchema($fresh);
                    $s2->SetUpgradeMethod('ALTER');
                    check($s2->ParseSchemaString($xml3) !== false, "$backend ADOdb parses its own schema");
                    check($s2->ExecuteSchema() === 2, "$backend ADOdb creates the schema in GrugletDB");
                    eq(array_keys($fresh->MetaColumns('cust')), ['ID', 'NAME', 'BORN', 'SEEN', 'PRICE'], "$backend ADOdb schema columns");
                    eq($fresh->MetaColumns('cust')['NAME']->max_length, 50, "$backend ADOdb schema size");
                    $plain->Close();
                    $fresh->Close();
                    // Camila creates its tables through adoSchema, which asks ADOdb itself for the dictionary: the
                    // connection must read as SQLite there (INTEGER / DATETIME / TEXT), as ADOdb's sqlite3 driver does.
                    $camila = connect('memory', '');
                    $s3 = new adoSchema($camila);
                    $made = $s3->ParseSchemaString('<?xml version="1.0"?><schema version="0.3"><table name="app_audit"><field name="id" type="I"><KEY/><AUTOINCREMENT/></field><field name="ts" type="T"/><field name="reason" type="C" size="48"/><field name="note" type="X"/><field name="level" type="I"><DEFAULT value="10"/></field><index name="app_audit_ts"><col>ts</col></index></table></schema>');
                    eq(get_class(newDataDictionary($camila)), 'ADODB2_sqlite', "$backend adoSchema dictionary");
                    $madeText = is_array($made) ? preg_replace('/\s+/', ' ', implode(' ', $made)) : '';
                    check(str_contains($madeText, 'id INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT'), "$backend adoSchema AUTOINCREMENT: " . json_encode($made));
                    check(str_contains($madeText, 'ts DATETIME') && str_contains($madeText, 'note TEXT') && str_contains($madeText, 'level INTEGER DEFAULT 10'), "$backend adoSchema Camila types: " . json_encode($made));
                    check($s3->ExecuteSchema() === 2, "$backend adoSchema runs");
                    eq(array_map(fn ($c) => $c->type, $camila->MetaColumns('app_audit')), ['ID' => 'INTEGER', 'TS' => 'DATETIME', 'REASON' => 'VARCHAR', 'NOTE' => 'TEXT', 'LEVEL' => 'INTEGER'], "$backend adoSchema column types");
                    $camila->Close();
                }
            }
            eq($dict->CreateDatabase('x'), [], "$backend CreateDatabase");
            check($db->Execute('CREATE TABLE dd(a INTEGER, b TEXT, c TEXT)') !== false, "$backend dd table");
            foreach ($dict->DropColumnSQL('dd', 'c') as $sql) check($db->Execute($sql) !== false, "$backend DROP COLUMN runs: " . $db->ErrorMsg());
            foreach ($dict->RenameColumnSQL('dd', 'b', 'bb') as $sql) check($db->Execute($sql) !== false, "$backend RENAME COLUMN runs");
            eq(array_keys($db->MetaColumns('dd')), ['A', 'BB'], "$backend dictionary changes applied");
        }
        // ---- portable dates, server information
        eq($db->GetOne('select ' . $db->SQLDate('Y-m-d H:i:s', "'2024-03-05 10:07:09'")), '2024-03-05 10:07:09', "$backend SQLDate full");
        eq($db->GetOne('select ' . $db->SQLDate('d/m/Y', "'2024-03-05 10:07:09'")), '05/03/2024', "$backend SQLDate d/m/Y");
        eq($db->GetOne('select ' . $db->SQLDate('h:i A', "'2024-03-05 15:07:09'")), '03:07 PM', "$backend SQLDate 12 hour");
        eq($db->GetOne('select ' . $db->SQLDate('\Y Q', "'2024-08-05 10:07:09'")), 'Y 3', "$backend SQLDate escape and quarter");
        eq(strlen((string) $db->GetOne('select ' . $db->SQLDate('Y-m-d'))), 10, "$backend SQLDate now");
        eq(array_keys($db->ServerInfo()), ['version', 'description'], "$backend ServerInfo keys");
        $db->Close();
    }
} finally {
    rm($base);
}
echo "PASS $mode: $checks checks\n";
