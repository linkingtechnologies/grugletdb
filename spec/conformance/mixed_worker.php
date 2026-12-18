<?php
declare(strict_types=1);
// Worker of mixed_writers.py: PHP side. Usage: php mixed_worker.php <store dir> <worker id> <transactions> <gate file> [compact]
require __DIR__ . '/../../src/Sql.php';
use GrugletDB\{LocalStore, Conflict};
use function GrugletDB\openSql;

[$script, $path, $worker, $ops, $gate] = $argv;
$compact = ($argv[5] ?? '') === 'compact';
$db = openSql(new LocalStore($path));
echo "READY\n";
fflush(STDOUT);
while (!is_file($gate)) { clearstatcache(true, $gate); usleep(500); }
$conflicts = 0;
for ($i = 0; $i < (int)$ops; $i++) {
    for ($r = 0;; $r++) {
        try {
            $db->beginTransaction();
            $db->execute('UPDATE counters SET n=n+1 WHERE id=10000');
            $db->execute('UPDATE counters SET n=n+1 WHERE id=?', [(int)$worker]);
            $db->execute('INSERT INTO log VALUES(?,?,?)', ['php', (int)$worker, $i]);
            $db->commit();
            break;
        } catch (Conflict $e) {
            if ($db->inTransaction()) $db->rollBack();
            $conflicts++;
            if ($r >= 2000) throw $e;
            usleep(random_int(50, min(5000, 100 * ($r + 1))));
        }
    }
}
echo json_encode(['conflicts' => $conflicts]), "\n";
