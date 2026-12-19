<?php declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
require_once __DIR__.'/../../src/Remote/AwsCloud.php';
function m123Transport(string $prefix): GrugletDB\S3HttpTransport {
 $root=getenv('GRUGLETDB_S3_TEST_ROOT');$endpoint=getenv('GRUGLETDB_S3_ENDPOINT');$region=getenv('AWS_REGION');$bucket=getenv('GRUGLETDB_S3_BUCKET');
 if(getenv('GRUGLETDB_M123_CONFIRM')!=='disposable-synthetic-only'||!is_string($root)||!preg_match('/\A[A-Za-z0-9_-]+\z/D',$root)||!preg_match('~\A'.preg_quote($root,'~').'/m123-[0-9a-f]{24}/[a-z0-9-]+\z~D',$prefix)||!$endpoint||!$region||!$bucket)throw new RuntimeException('M123 isolated test configuration required');
 $loop=getenv('GRUGLETDB_S3_LOOPBACK_HTTP')==='yes';
 if($loop?!preg_match('~\Ahttp://127\.0\.0\.1:[0-9]+\z~D',$endpoint):!str_starts_with($endpoint,'https://'))throw new RuntimeException('M123 HTTPS required');
 return new GrugletDB\S3HttpTransport(GrugletDB\AwsCloudConfig::signer($region),$endpoint,$bucket,30,$loop);
}
