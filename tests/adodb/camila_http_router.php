<?php
declare(strict_types=1);
// SPDX-License-Identifier: LGPL-3.0-only
// Test-only loopback router. Never deploy this unauthenticated fixture.
if (PHP_SAPI !== 'cli-server' || getenv('GRUGLET_HTTP_TEST') !== '1') {
    http_response_code(403);
    exit;
}
$argv = [__FILE__, getenv('GDB_ADODB'), getenv('GDB_CAMILA'), getenv('GDB_AUTOLOAD'), getenv('GDB_PROFILE'), getenv('GDB_DIR')];
$argc = count($argv);
require __DIR__ . '/camila_http_bootstrap.php';
use Tqdev\PhpCrudApi\Api;
use Tqdev\PhpCrudApi\Config\Config;
use Tqdev\PhpCrudApi\RequestFactory;
use Tqdev\PhpCrudApi\ResponseUtils;
try {
    $api = new Api(new Config(['driver'=>'sqlite','address'=>$address,'command'=>($profile === 'sqlite' && getenv('GDB_BENCH_ROWS') !== false ? 'PRAGMA busy_timeout=10000;' : ''),'tables'=>'all','controllers'=>'records','middlewares'=>'','cacheType'=>'NoCache','basePath'=>'/api','debug'=>false]));
    $request=RequestFactory::fromGlobals();
    ResponseUtils::output($api->handle($request));
} finally {
    $db->Close();
}
