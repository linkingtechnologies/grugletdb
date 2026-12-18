<?php
/** One process of tests/adodb/genid_concurrency.py: php genid_worker.php <dir> <count> <sequence> [hex-key] */
error_reporting(E_ALL);
set_error_handler(static function ($s, $m, $f, $l) {
    if (!(error_reporting() & $s)) return false;
    throw new ErrorException($m, 0, $s, $f, $l);
});
require __DIR__ . '/contract-double.php';
require __DIR__ . '/../../drivers/adodb/register.php';
[, $dir, $count, $seq] = $argv;
$db = ADONewConnection('grugletdb');
if (isset($argv[4]))
    $db->configureStore(fn ($p) => new GrugletDB\LocalStore($p, encryption: new GrugletDB\Aes256Gcm(hex2bin($argv[4]))));
if (!$db->Connect($dir)) throw new RuntimeException($db->ErrorMsg());
$ids = [];
for ($i = 0; $i < (int) $count; $i++) {
    $id = $db->GenID($seq);
    if ($id === false) throw new RuntimeException('GenID: ' . $db->ErrorMsg());
    $ids[] = $id;
}
echo json_encode($ids), "\n";
