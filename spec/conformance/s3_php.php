<?php
declare(strict_types=1);
// PHP side of s3_cross.py (S3Store, storage mode v9). Endpoint in GRUGLETDB_M7_ENDPOINT; GRUGLETDB_S3_FRAMED=1 selects framed range packs.
// Usage: s3_php.php <action> <prefix> <keyfile|-> [args]
//   init | add <worker> <n> | q-stage <key> <value> [<id>] | q-drain | q-result <id> | q-ack <id> <object> | verify | sql-init | sql-add | sql-verify | open | head | control | pin <name> | unpin <name> | barrier <token> | barrier-release <epoch> <token> | gc (orphan + full GC cycle) | lifecycle-status|inventory|tx <id>|plan|prometheus|apply <planfile>|reconcile <planfile> | gc-plan <epoch> <token> <inventory-json> | gc-begin <epoch> <token> <planfile> | backup-capture <dir> <epoch> <token> [retain] | backup-verify <dir> | backup-restore <dir> <catalog> | backup-reconcile <dir> <catalog> | witness-capture | witness-verify <file> <digest>
require __DIR__ . '/../../src/Sql.php';
require __DIR__ . '/../../experimental/src/S3Store.php';
require __DIR__ . '/../../experimental/src/RemoteGarbageCollector.php';
require __DIR__ . '/../../experimental/src/PortableBackup.php';
require __DIR__ . '/../../experimental/src/RecoveryWitness.php';
use GrugletDB\{LocalStore, PortableBackup, RecoveryWitness, S3Signer, S3HttpTransport, S3Store, Aes256Gcm, RemoteGarbageCollector as GC};
use function GrugletDB\{openDatabase, openSql};

[, $action, $prefix, $keyfile] = $argv;
$enc = $keyfile === '-' ? null : Aes256Gcm::fromKeyFile($keyfile);
$http = new S3HttpTransport(
    new S3Signer('TESTACCESS', 'test-secret-not-a-real-key', getenv('GRUGLETDB_S3_NO_TOKEN') ? null : 'test-session', 'us-east-1'),
    getenv('GRUGLETDB_M7_ENDPOINT'), 'test-bucket', 10, true
);
$s = new S3Store($http, $prefix, $enc, in_array($action, ['init', 'sql-init', 'backup-restore'], true), rangePacks: (bool) getenv('GRUGLETDB_S3_FRAMED'));
if ($action === 'control') { echo json_encode($s->control()), "\n"; exit; }
if ($action === 'pin') { echo $s->pin($argv[4]), "\n"; exit; }
if ($action === 'unpin') { $c = $s->control(); $s->unpin($argv[4], $c['pins']['cp:' . $argv[4]]['manifest_id'], $c['revision']); echo "ok\n"; exit; }
if ($action === 'barrier') { echo $s->acquireGcBarrier($argv[4]), "\n"; exit; }
if ($action === 'barrier-release') { $s->releaseGcBarrier((int) $argv[4], $argv[5]); echo "ok\n"; exit; }
if (str_starts_with($action, 'lifecycle-')) {
    switch ($action) {
        case 'lifecycle-status': $out = $s->lifecycleStatus(); break;
        case 'lifecycle-inventory': $out = $s->lifecycleInventory(); break;
        case 'lifecycle-tx': $out = $s->lifecycleTransactionStatus($argv[4]); break;
        case 'lifecycle-plan': $out = $s->lifecycleRecoveryPlan(); break;
        case 'lifecycle-prometheus': echo $s->lifecyclePrometheus(); exit;
        case 'lifecycle-apply':
            $p = json_decode(file_get_contents($argv[4]), true);
            $out = $s->applyLifecycleRecovery($p, $p['digest'], true);
            break;
        case 'lifecycle-reconcile':
            $p = json_decode(file_get_contents($argv[4]), true);
            $out = $s->reconcileLifecycleRecovery($p, $p['digest']);
            break;
        default: throw new RuntimeException('unknown action');
    }
    echo json_encode($out), "\n";
    exit;
}
if ($action === 'open') { echo "ok\n"; exit; }
if ($action === 'head') { echo $s->head(), "\n"; exit; }
if (str_starts_with($action, 'backup-') || str_starts_with($action, 'witness-')) {
    $arc = fn (string $dir) => new PortableBackup(new LocalStore($dir, encryption: $enc));
    switch ($action) {
        case 'backup-capture':
            $r = $arc($argv[4])->capture(openDatabase('lsm-o1', $s, 0), (int) $argv[5], $argv[6], isset($argv[7]) ? (int) $argv[7] : null);
            break;
        case 'backup-verify': $r = $arc($argv[4])->verify(); break;
        case 'backup-restore': $r = $arc($argv[4])->restore($s, $argv[5], true); break;
        case 'backup-reconcile': $r = $arc($argv[4])->reconcile($s, $argv[5]); break;
        case 'witness-capture': $r = RecoveryWitness::capture(openDatabase('lsm-o1', $s, 0), true); break;
        case 'witness-verify':
            $w = json_decode(file_get_contents($argv[4]), true);
            $r = RecoveryWitness::verify(openDatabase('lsm-o1', $s, 0), $w, $argv[5], true);
            break;
        default: throw new RuntimeException('unknown action');
    }
    echo json_encode($r), "\n";
    exit;
}
if (str_starts_with($action, 'sql')) {
    $db = openSql($s, compactThreshold: 0);
    if ($action === 'sql-init') {
        $db->execute('CREATE TABLE t(id INTEGER PRIMARY KEY, v TEXT UNIQUE)');
        $db->execute('INSERT INTO t VALUES(?,?)', [1, 'from-php']);
    } elseif ($action === 'sql-add') {
        $db->execute('INSERT INTO t VALUES(?,?)', [(int) $argv[4], 'php-' . $argv[4]]);
    } else {
        echo json_encode($db->query('SELECT id, v FROM t ORDER BY id')->rows), "\n";
    }
    exit;
}
$db = openDatabase('lsm-o1', $s, 0);
if ($action === 'gc') {
    $token = str_repeat('c', 32);
    $orphan = $s->withWriter(fn () => $s->put('orphan-' . $prefix));
    $e = $s->acquireGcBarrier($token);
    $p = GC::plan($db, [$orphan, $s->head()], $e, $token);
    $s->beginGcIntent($p, $e, $token, $p['digest']);
    foreach ($p['candidates'] as $cand) $s->sweepGcTarget($e, $token, $p['digest'], $cand['id']);
    $s->finishGcIntent($e, $token, $p['digest']);
    echo json_encode(['deleted' => count($p['candidates']), 'generation' => $s->control()['object_generation']]), "\n";
} elseif ($action === 'gc-plan') {
    echo json_encode(GC::plan($db, json_decode($argv[6], true), (int) $argv[4], $argv[5])), "\n";
} elseif ($action === 'gc-begin') {
    $p = json_decode(file_get_contents($argv[6]), true);
    echo json_encode($s->beginGcIntent($p, (int) $argv[4], $argv[5], $p['digest'])), "\n";
} elseif ($action === 'q-stage') {
    $t = $db->begin();
    $t->put($argv[4], $argv[5]);
    $r = $t->batchRequest($db);
    $t->rollback();
    if (isset($argv[6])) $r['id'] = $argv[6];
    $s->withWriter(fn () => $s->enqueue($r));
    echo $r['id'], "\n";
} elseif ($action === 'q-drain') {
    echo $s->drainQueue($db->planGroup(...)), "\n";
} elseif ($action === 'q-result') {
    echo json_encode($s->queueResult($argv[4])), "\n";
} elseif ($action === 'q-ack') {
    $s->acknowledge($argv[4], $argv[5]);
    echo "ok\n";
} elseif ($action === 'init') {
    $t = $db->begin(); $t->put('init', '1'); $t->commit();
} elseif ($action === 'add') {
    for ($i = 0; $i < (int) $argv[5]; $i++) {
        $t = $db->begin(); $t->put('w' . $argv[4] . ':' . $i, '1'); $t->commit();
    }
} else {
    $t = $db->begin();
    $out = [];
    foreach ($t->rows() as $k => $v) $out[bin2hex((string) $k)] = md5((string) $v);
    $t->rollback();
    echo json_encode($out), "\n";
}
