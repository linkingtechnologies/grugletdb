<?php
declare(strict_types=1);
require __DIR__.'/../../src/KeyEnvelope.php';
use GrugletDB\{Aes256Gcm,GcmBudget,StorageError};
$p=Aes256Gcm::fromKeyFile($argv[1]);$g=GcmBudget::openLedger($p,$argv[2],isset($argv[4])?(int)$argv[4]:1,isset($argv[5])?(int)$argv[5]:0);$ok=0;$refused=0;
for($i=0;$i<(int)$argv[3];$i++){try{$x=$g->seal('worker','12345678');if($g->open('worker',$x)!=='12345678')throw new RuntimeException('decrypt mismatch');$ok++;}catch(StorageError $e){if($e->getMessage()!=='AES-GCM budget exhausted')throw $e;$refused++;}}
echo json_encode(['ok'=>$ok,'refused'=>$refused],JSON_THROW_ON_ERROR).PHP_EOL;
