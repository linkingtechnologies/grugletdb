<?php
declare(strict_types=1);
// Runs a JSON SQL script on a local store (DeterministicClock) with an optional journal.
// Usage: php journal_php.php <store dir> <journal dir|-> <script.json> [sync]
// script: list of SQL strings, or {"journal":false|true} to detach/re-attach the journal handle.
require __DIR__ . '/../../src/Sql.php';

use GrugletDB\{BinaryLsm, Database, DeterministicClock, LocalStore};
use GrugletDB\Sql\Connection;

[$script, $dir, $jdir, $file] = $argv;
$store = new LocalStore($dir);
// GDB_CLOCK=real: system clock. GDB_CLOCK=skewed: random transaction ids and real sleeps, but times that restart at a fixed
// value in every process (a clock behind the other writers). Default: deterministic, which repeats transaction ids
// across processes, so it is only for single-process or sequential runs.
$mode = getenv('GDB_CLOCK') ?: '';
$clock = match ($mode) {
    'real' => new GrugletDB\SystemClock(),
    'skewed' => new class implements GrugletDB\Clock {
        private int $t = 1700000000000000;
        private GrugletDB\SystemClock $real;
        public function __construct() { $this->real = new GrugletDB\SystemClock(); }
        public function nowMicros(): int { return $this->t += 1000; }
        public function randomBytes(int $length): string { return $this->real->randomBytes($length); }
        public function randomInt(int $min, int $max): int { return $this->real->randomInt($min, $max); }
        public function sleepMicros(int $microseconds): void { $this->real->sleepMicros($microseconds); }
    },
    default => new DeterministicClock(),
};
$db = new Database($store, $store, new BinaryLsm($store, packTarget: 262144), 32, true, 0, 64, $clock);
$journal = $jdir === '-' ? null : $db->attachJournal($jdir, ($argv[4] ?? '') === 'sync');
$conn = new Connection($db);
foreach (json_decode(file_get_contents($file), true) as $step) {
    if (is_array($step)) {
        $db->journal = $step['journal'] ? $journal : null;
        continue;
    }
    try {
        $conn->execute($step);
    } catch (\Throwable $e) {
        fwrite(STDERR, 'ERR ' . $step . ': ' . $e->getMessage() . "\n");
    }
}
if ($journal !== null) echo json_encode($journal->stats()), "\n";
else echo class_exists('GrugletDB\\Journal', false) ? "journal class loaded\n" : '';
