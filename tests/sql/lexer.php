<?php
declare(strict_types=1);
require __DIR__.'/../../src/Sql/Lexer.php';
use GrugletDB\Sql\{Lexer,SqlError};
// Adapted upstream fixture literals from rqlite/sql scanner_test.go, MIT.
$f=json_decode(file_get_contents(__DIR__.'/lexer-fixtures.json'),true,512,JSON_THROW_ON_ERROR);
$n=0;foreach($f['fixtures'] as $x){try{$got=(new Lexer($x['sql']))->scan();}catch(SqlError){$got=['error',''];}
if($got[0]!==$x['kind']||($got[0]!=='error'&&$got[1]!==$x['literal']))throw new RuntimeException('Fixture line '.$x['source_line'].': '.json_encode([$x,$got]));$n++;}
echo "rqlite scanner fixtures $n/".count($f['fixtures'])." PASS; ".count($f['excluded'])." excluded (comments skipped; JSON operators unsupported)\n";
