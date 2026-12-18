<?php
declare(strict_types=1);
require __DIR__.'/../../vendor/autoload.php';
$db=GrugletDB\openSql(new GrugletDB\MemoryStore(),'lsm-o1');
$db->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, name TEXT)');
$db->execute('INSERT INTO t VALUES(?,?)',[1,'Composer']);
if($db->query('SELECT name FROM t')->rows!==[['Composer']])throw new RuntimeException('Composer SQL smoke');
echo "PASS Composer autoload SQL\n";
