<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Optional incremental CSV journal of committed transactions (docs/JOURNAL.md). Loaded only when a journal is
// attached (Database::attachJournal), so a database without a journal never touches this file.
// python/grugletdb/journal.py is the exact mirror: both runtimes write byte-identical journals.
// The journal is written after the commit is published, outside the commit lock, and never fails a commit: an error is
// counted, kept in lastError and the next record starts with a baseline (a "gap").
require_once __DIR__ . '/Export.php';

final class JournalError extends \RuntimeException {}

final class Journal {
    public const FORMAT = 'grugletdb-journal-v1';
    public const COLUMNS = ['seq', 'snapshot', 'parent', 'time_us', 'tx', 'tables', 'rows', 'kind', 'skipped'];
    private const MAX_WALK = 256;
    private const OPEN_FILES = 64;

    /** How long a writer waits for the commit before its own, which another process has not journaled yet. */
    public int $waitMs = 50;
    public ?string $lastError = null;
    private array $stats = ['commits' => 0, 'baselines' => 0, 'covered' => 0, 'errors' => 0];
    private bool $needGap = false;

    private $lockHandle = null;
    private $commitsHandle = null;
    private array $handles = [];
    // Committed state of commits.csv, rebuilt from the file under the lock.
    private int $pos = 0;
    private int $seq = 0;
    private ?array $last = null;
    private array $ends = [];
    private array $newest = [];
    private array $headers = [];
    // Catalog of the snapshot the next commit builds on: table id => schema, view name => view.
    private bool $imageOk = false;
    private ?string $imageSnap = null;
    private array $tables = [];
    private array $views = [];

    public function __construct(private Database $db, private string $dir, private bool $sync = false) {
        $store = $db->objects;
        if (!$store instanceof LocalStore || $store !== $db->commits) throw new JournalError('The journal requires a local store');
        $journal = self::resolve($dir);
        $data = self::resolve($store->directory());
        $fold = DIRECTORY_SEPARATOR === '\\' ? 'strtolower' : 'strval';
        $a = $fold($journal) . '/';
        $b = $fold($data) . '/';
        if (str_starts_with($a, $b) || str_starts_with($b, $a))
            throw new JournalError('The journal directory must be outside the store directory');
        $this->dir = $journal;
        if (is_link($journal) || (file_exists($journal) && !is_dir($journal))) throw new JournalError('Journal must be a directory');
        if (!is_dir($journal) && !@mkdir($journal, 0700, true) && !is_dir($journal)) throw new JournalError('Cannot create the journal directory');
        if (!is_file($journal . '/journal.json')) {
            if (count(scandir($journal) ?: []) > 2) throw new JournalError('Not a journal directory');
            $marker = CanonicalJson::encode(['format' => self::FORMAT, 'csv_format' => Csv::FORMAT]) . "\n";
            if (file_put_contents($journal . '/journal.json', $marker) !== strlen($marker)) throw new JournalError('Write failed');
            @chmod($journal . '/journal.json', 0600);
        }
        if (!is_dir($journal . '/tables') && !@mkdir($journal . '/tables', 0700) && !is_dir($journal . '/tables'))
            throw new JournalError('Cannot create the journal directory');
    }

    public function __destruct() {
        foreach ($this->handles as $h) @fclose($h);
        if (is_resource($this->commitsHandle)) @fclose($this->commitsHandle);
        if (is_resource($this->lockHandle)) @fclose($this->lockHandle);
    }

    public function directory(): string {
        return $this->dir;
    }

    /** Counters: commits and baselines written, covered (skipped, already in a baseline), errors; the last error. */
    public function stats(): array {
        return $this->stats + ['last_error' => $this->lastError, 'gap_pending' => $this->needGap];
    }

    private static function resolve(string $path): string {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        $tail = [];
        while ($path !== '' && realpath($path) === false) {
            $tail[] = basename($path);
            $up = dirname($path);
            if ($up === $path) break;
            $path = $up;
        }
        $base = $path === '' ? (string) getcwd() : (realpath($path) ?: $path);
        return rtrim(str_replace('\\', '/', $base) . ($tail ? '/' . implode('/', array_reverse($tail)) : ''), '/');
    }

    // ---- recording ------------------------------------------------------------------------------------------

    /** Called after commit $snapshot of transaction $tx was published. $writes is the write set ('k:' . key => value or null). */
    public function record(array $writes, string $snapshot, string $tx): void {
        try {
            $this->recordInner($writes, $snapshot, $tx);
        } catch (\Throwable $e) {
            $this->stats['errors']++;
            $this->lastError = $e->getMessage();
            $this->needGap = true;
            $this->imageOk = false;
        }
    }

    private function manifest(string $id): array {
        return Codec::decode($this->db->objects->get($id));
    }

    /** Maintenance manifests (compaction) between $ancestor (exclusive) and $from (inclusive); null when a commit lies between. */
    private function reach(?string $from, ?string $ancestor): ?int {
        $n = 0;
        try {
            for ($cur = $from; $cur !== $ancestor; $n++) {
                if ($cur === null || $n >= self::MAX_WALK) return null;
                $m = $this->manifest($cur);
                if (($m['tx'] ?? null) !== null || ($m['txs'] ?? []) !== []) return null;
                $cur = $m['parent'] ?? null;
            }
        } catch (\Throwable) {
            return null;
        }
        return $n;
    }

    private function loadImage(?string $parent): void {
        $tables = [];
        $views = [];
        if ($parent !== null) {
            $state = $this->db->state($parent);
            foreach ($this->db->engine->range($state, 'sql:s:', 'sql:s;') as $raw) {
                $s = Codec::decode($raw);
                $tables[$s['id']] = $s;
            }
            foreach ($this->db->engine->range($state, 'sql:w:', 'sql:w;') as $raw) {
                $v = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
                $views[(string) $v['name']] = $v;
            }
        }
        $this->tables = $tables;
        $this->views = $views;
        $this->imageSnap = $parent;
        $this->imageOk = true;
    }

    private function recordInner(array $writes, string $snapshot, string $tx): void {
        $m = $this->manifest($snapshot);
        $parent = $m['parent'] ?? null;
        $time = (int) ($m['time_us'] ?? 0);
        $group = count($m['txs'] ?? []) > 1;
        if (!$this->imageOk || ($this->imageSnap !== $parent && $this->reach($parent, $this->imageSnap) === null))
            $this->loadImage($parent);

        $rows = [];
        $schemas = [];
        $views = [];
        $seqs = [];
        $pragmas = [];
        foreach ($writes as $k => $v) {
            if (strncmp($k, 'k:sql:', 6) !== 0 || ($k[7] ?? '') !== ':') continue;
            switch ($k[6]) {
                case 'r':
                    if (strlen($k) === 57 && $k[40] === ':') $rows[substr($k, 8, 32)][substr($k, 41, 16)] = $v;
                    break;
                case 's':
                    $schemas[substr($k, 8)] = $v;
                    break;
                case 'w':
                    $views[substr($k, 8)] = $v;
                    break;
                case 'a':
                    $seqs[substr($k, 8)] = $v;
                    break;
                case 'v':
                    $pragmas[substr($k, 8)] = $v;
                    break;
            }
        }

        $newTables = $this->tables;
        $newViews = $this->views;
        $statements = [];
        $fallback = false;
        if ($schemas || $views) {
            foreach ($schemas as $hex => $raw) {
                if ($raw !== null) continue;
                $name = (string) hex2bin((string) $hex);
                foreach ($newTables as $id => $s) if ($s['table'] === $name) unset($newTables[$id]);
            }
            foreach ($schemas as $raw) {
                if ($raw === null) continue;
                $s = Codec::decode($raw);
                $newTables[$s['id']] = $s;
            }
            foreach ($views as $hex => $raw) {
                if ($raw === null) unset($newViews[(string) hex2bin((string) $hex)]);
            }
            foreach ($views as $raw) {
                if ($raw === null) continue;
                $v = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
                $newViews[(string) $v['name']] = $v;
            }
            $statements = self::ddl($this->tables, $newTables, $this->views, $newViews);
            if ($statements === null) {
                $fallback = true;
                $statements = [];
            }
        }

        $files = [];
        $total = 0;
        foreach ($rows as $id => $list) {
            $s = $newTables[(string) $id] ?? null;
            if ($s === null) continue;
            $names = array_column($s['cols'], 'name');
            $n = count($names);
            $pieces = [];
            foreach ($list as $hex => $raw) {
                $rowid = Bytes::i64((string) hex2bin((string) $hex), 0) ^ PHP_INT_MIN;
                if ($raw === null) {
                    $pieces[(string) $hex] = 'D,' . $rowid . str_repeat(',', $n) . "\n";
                    continue;
                }
                $vals = Sql\Values::decodeRow($raw);
                if (count($vals) !== $n) throw new JournalError('Row arity mismatch in table ' . $s['table']);
                array_unshift($vals, $rowid);
                $pieces[(string) $hex] = 'I,' . Csv::encodeRow($vals);
            }
            ksort($pieces, SORT_STRING);
            $total += count($pieces);
            $files[Export::fileName($s['table'])] = [$names, $pieces];
        }
        ksort($files, SORT_STRING);

        $post = [];
        $named = [];
        foreach ($seqs as $id => $raw) {
            $s = $newTables[(string) $id] ?? null;
            if ($s !== null && $raw !== null && preg_match('/\A-?[0-9]+\z/D', $raw) === 1) $named[$s['table']] = (int) $raw;
        }
        uksort($named, 'strcmp');
        foreach ($named as $name => $v)
            $post[] = "INSERT INTO sqlite_sequence(name,seq) VALUES('" . str_replace("'", "''", (string) $name) . "'," . $v . ');';
        foreach ($pragmas as $name => $raw) {
            if ($name === 'user_version' || $name === 'schema_version')
                $post[] = 'PRAGMA ' . $name . '=' . ($raw !== null && preg_match('/\A-?[0-9]+\z/D', $raw) === 1 ? (int) $raw : 0) . ';';
        }

        $deadline = hrtime(true) + $this->waitMs * 1000000;
        while (true) {
            $this->lock();
            try {
                $this->refresh();
                $d = $this->classify($snapshot, $parent, $time, $tx, $fallback);
                if ($d[0] === 'wait' && hrtime(true) >= $deadline) $d = ['gap', 0];
                if ($d[0] !== 'wait') {
                    $this->apply($d, $snapshot, $m, $tx, $files, $total, $statements, $post);
                    if ($d[0] === 'commit' || $d[0] === 'baseline' || $d[0] === 'gap') {
                        $this->tables = $newTables;
                        $this->views = $newViews;
                        $this->imageSnap = $snapshot;
                        $this->imageOk = $d[0] === 'commit' && !$group;
                    }
                    return;
                }
            } finally {
                $this->unlock();
            }
            usleep(1000);
        }
    }

    private function classify(string $snapshot, ?string $parent, int $time, string $tx, bool $fallback): array {
        $last = $this->last;
        if ($last === null) return $parent === null && !$fallback ? ['commit', 0] : ['baseline', 0];
        if ($snapshot === $last['snapshot']) {
            if ($last['kind'] === 'commit' && $parent === $last['parent'] && $last['tx'] !== $tx && !$this->needGap && !$fallback)
                return ['commit', 0];
            return ['covered', 0];
        }
        $skipped = $this->needGap ? null : $this->reach($parent, $last['snapshot']);
        // Covered means an ancestor of the journaled head (a baseline already holds it), decided by the parent chain:
        // clocks of different processes or hosts do not order commits.
        if ($skipped === null && $this->isAncestor($snapshot, $last['snapshot'])) return ['covered', 0];
        if ($this->needGap) return ['gap', 0];
        if ($fallback) return ['baseline', 0];
        if ($skipped !== null) return ['commit', $skipped];
        return $this->waitMs > 0 ? ['wait', 0] : ['gap', 0];
    }

    private function isAncestor(string $snapshot, string $head): bool {
        try {
            $cur = $this->manifest($head)['parent'] ?? null;
            for ($n = 0; $cur !== null && $n < self::MAX_WALK; $n++) {
                if ($cur === $snapshot) return true;
                $cur = $this->manifest($cur)['parent'] ?? null;
            }
        } catch (\Throwable) {
        }
        return false;
    }

    // ---- the files, under the lock ----------------------------------------------------------------------------

    private function lock(): void {
        if ($this->lockHandle === null) {
            $h = @fopen($this->dir . '/journal.lock', 'cb');
            if ($h === false) throw new JournalError('Cannot open the journal lock');
            @chmod($this->dir . '/journal.lock', 0600);
            $this->lockHandle = $h;
        }
        if (!flock($this->lockHandle, LOCK_EX)) throw new JournalError('Cannot lock the journal');
    }

    private function unlock(): void {
        if (is_resource($this->lockHandle)) flock($this->lockHandle, LOCK_UN);
    }

    private function handle(string $file) {
        if (isset($this->handles[$file])) {
            $h = $this->handles[$file];
            unset($this->handles[$file]);
            return $this->handles[$file] = $h;
        }
        $path = $this->dir . '/' . $file;
        $new = !is_file($path);
        $h = @fopen($path, 'c+b');
        if ($h === false) throw new JournalError('Cannot open ' . $file);
        if ($new) @chmod($path, 0600);
        if (count($this->handles) >= self::OPEN_FILES) {
            $old = array_key_first($this->handles);
            @fclose($this->handles[$old]);
            unset($this->handles[$old]);
        }
        return $this->handles[$file] = $h;
    }

    private function reset(): void {
        $this->pos = 0;
        $this->seq = 0;
        $this->last = null;
        $this->ends = [];
        $this->newest = [];
        $this->headers = [];
    }

    private function refresh(): void {
        if ($this->commitsHandle === null) {
            $path = $this->dir . '/commits.csv';
            $new = !is_file($path);
            $h = @fopen($path, 'c+b');
            if ($h === false) throw new JournalError('Cannot open commits.csv');
            if ($new) @chmod($path, 0600);
            $this->commitsHandle = $h;
        }
        $h = $this->commitsHandle;
        $size = (int) (fstat($h)['size'] ?? 0);
        if ($size < $this->pos) $this->reset();
        if ($size === 0) {
            $header = Csv::encodeRow(self::COLUMNS);
            fseek($h, 0);
            if (fwrite($h, $header) !== strlen($header)) throw new JournalError('Write failed');
            $this->pos = strlen($header);
            return;
        }
        if ($size === $this->pos) return;
        fseek($h, $this->pos);
        $data = (string) fread($h, $size - $this->pos);
        $end = strrpos($data, "\n");
        $complete = $end === false ? '' : substr($data, 0, $end + 1);
        $offset = 0;
        while ($offset < strlen($complete)) {
            $nl = strpos($complete, "\n", $offset);
            $line = substr($complete, $offset, $nl - $offset);
            $offset = $nl + 1;
            try {
                $f = Csv::parseRecord($line);
            } catch (CsvError) {
                throw new JournalError('commits.csv is damaged');
            }
            if ($this->pos === 0) {
                if ($f !== self::COLUMNS) throw new JournalError('Not a journal: commits.csv header');
            } else $this->applyLine($f);
            $this->pos += strlen($line) + 1;
        }
        // Bytes of a marker that was not finished: its commit never completed.
        if (strlen($complete) < strlen($data)) ftruncate($h, $this->pos);
    }

    private function applyLine(array $f): void {
        if (count($f) !== count(self::COLUMNS) || !is_int($f[0]) || !is_string($f[1]) || !is_int($f[3]))
            throw new JournalError('commits.csv is damaged');
        $this->seq = $f[0];
        $this->last = ['snapshot' => $f[1], 'parent' => $f[2], 'time' => $f[3], 'tx' => $f[4], 'kind' => $f[7]];
        if ($f[7] !== 'commit' || !is_string($f[5])) return;
        foreach (explode(';', $f[5]) as $item) {
            $at = strrpos($item, '@');
            if ($at === false) continue;
            $file = substr($item, 0, $at);
            $this->ends[$file] = (int) substr($item, $at + 1);
            if (preg_match('/\Atables\/([a-z0-9_]+)(?:\.([0-9]+))?\.csv\z/D', $file, $mm) === 1) {
                $n = isset($mm[2]) ? (int) $mm[2] : 1;
                if ($n > ($this->newest[$mm[1]] ?? 0)) $this->newest[$mm[1]] = $n;
            }
        }
    }

    private static function fileOf(string $base, int $n): string {
        return 'tables/' . $base . ($n > 1 ? '.' . $n : '') . '.csv';
    }

    private function headerOf(string $file): ?array {
        if (!isset($this->headers[$file])) {
            $h = $this->handle($file);
            fseek($h, 0);
            $line = fgets($h);
            if ($line === false) return null;
            $this->headers[$file] = Csv::parseRecord(rtrim($line, "\n"));
        }
        return $this->headers[$file];
    }

    /** Append $data to $file after its committed end (dropping bytes of a crashed writer); returns the new end. */
    private function append(string $file, string $data): int {
        $h = $this->handle($file);
        $size = (int) (fstat($h)['size'] ?? 0);
        $end = $this->ends[$file] ?? 0;
        if ($size > $end) ftruncate($h, $end);
        elseif ($size < $end) {
            $end = $size;
            $this->needGap = true;
        }
        fseek($h, 0, SEEK_END);
        if (fwrite($h, $data) !== strlen($data)) throw new JournalError('Write failed');
        fflush($h);
        if ($this->sync) fsync($h);
        return $end + strlen($data);
    }

    private function apply(array $d, string $snapshot, array $m, string $tx, array $files, int $total, array $statements, array $post): void {
        $seq = $this->seq + 1;
        $parent = $m['parent'] ?? null;
        $time = (int) ($m['time_us'] ?? 0);
        if ($d[0] === 'covered') {
            $this->stats['covered']++;
            return;
        }
        $h = $this->commitsHandle;
        if ($d[0] !== 'commit') {
            $name = 'baseline-' . $seq;
            $dir = $this->dir . '/' . $name;
            if (is_dir($dir)) {
                Export::wipe($dir);
                @rmdir($dir);
            }
            if (!@mkdir($dir, 0700) && !is_dir($dir)) throw new JournalError('Cannot create the baseline directory');
            $r = Export::export(new LsmSource($this->db->engine, $this->db->state($snapshot)), $dir, ['snapshot' => $snapshot, 'time_us' => $time]);
            $line = Csv::encodeRow([$seq, $snapshot, $parent, $time, null, $name, $r['rows'], $d[0], 0]);
            $this->stats['baselines']++;
        } else {
            $items = [];
            if ($statements || $post) {
                $text = '';
                if ($statements) $text .= '-- seq ' . $seq . ' snapshot ' . $snapshot . "\n" . implode('', array_map(self::statement(...), $statements));
                if ($post) $text .= '-- seq ' . $seq . " post\n" . implode('', array_map(self::statement(...), $post));
                $items[] = 'ddl.sql@' . $this->append('ddl.sql', $text);
            }
            $prefix = $seq . ',';
            foreach ($files as $base => [$names, $pieces]) {
                $n = $this->newest[$base] ?? 0;
                $file = self::fileOf((string) $base, max($n, 1));
                $header = array_merge(['_seq', '_op', '_rowid'], $names);
                $headLine = '';
                if ($n === 0 || ($this->ends[$file] ?? 0) === 0) {
                    $n = max($n, 1);
                    $file = self::fileOf((string) $base, $n);
                    $headLine = Csv::encodeRow($header);
                } elseif ($this->headerOf($file) !== $header) {
                    $n++;
                    $file = self::fileOf((string) $base, $n);
                    $headLine = Csv::encodeRow($header);
                }
                if ($headLine !== '') $this->ends[$file] = 0;
                $items[] = $file . '@' . $this->append($file, $headLine . $prefix . implode($prefix, $pieces));
                $this->pending[$file] = $header;
            }
            $line = Csv::encodeRow([$seq, $snapshot, $parent, $time, $tx, $items ? implode(';', $items) : null, $total, 'commit', $d[1]]);
            $this->stats['commits']++;
        }
        fseek($h, 0, SEEK_END);
        if (fwrite($h, $line) !== strlen($line)) throw new JournalError('Write failed');
        fflush($h);
        if ($this->sync) fsync($h);
        $this->applyLine(Csv::parseRecord(rtrim($line, "\n")));
        $this->pos += strlen($line);
        foreach ($this->pending as $file => $header) $this->headers[$file] = $header;
        $this->pending = [];
        $this->needGap = false;
    }

    private array $pending = [];

    private static function statement(string $sql): string {
        $sql = rtrim($sql, " \t\r\n;");
        $last = strrpos($sql, "\n");
        $tail = $last === false ? $sql : substr($sql, $last + 1);
        return $sql . (str_contains($tail, '--') ? "\n;" : ';') . "\n";
    }

    // ---- schema changes ------------------------------------------------------------------------------------

    /** SQL that turns the catalog $oldT/$oldV into $newT/$newV, or null when no faithful statements are known (baseline). */
    private static function ddl(array $oldT, array $newT, array $oldV, array $newV): ?array {
        $q = static fn (string $n): string => Export::quote($n);
        $dropViews = $dropTables = $renames = $columns = $creates = $dropIndexes = $addIndexes = $createViews = [];
        foreach ($oldV as $v) {
            $now = $newV[(string) $v['name']] ?? null;
            if ($now === null || $now['sql'] !== $v['sql']) $dropViews[] = [$v['seq'], $v['name'], 'DROP VIEW ' . $q($v['name'])];
        }
        foreach ($newV as $v) {
            $was = $oldV[(string) $v['name']] ?? null;
            if ($was === null || $was['sql'] !== $v['sql']) $createViews[] = [$v['seq'], $v['name'], $v['sql']];
        }
        $indexSql = static fn (array $s, array $idx): string => $idx['sql'] ?? ('CREATE ' . ($idx['unique'] ? 'UNIQUE ' : '') . 'INDEX '
            . Export::quote($idx['name']) . ' ON ' . Export::quote($s['table']) . ' (' . implode(', ', array_map(Export::quote(...), $idx['cols'])) . ')');
        foreach ($oldT as $id => $o) {
            if (!isset($newT[$id])) $dropTables[] = [$o['seq'], $o['table'], 'DROP TABLE ' . $q($o['table'])];
        }
        $taken = [];
        foreach ($oldT as $id => $o) if (isset($newT[$id])) $taken[$o['table']] = true;
        foreach ($newT as $id => $n) {
            if (!isset($oldT[$id])) {
                $creates[] = [$n['seq'], $n['table'], $n['sql']];
                foreach ($n['indexes'] ?? [] as $idx)
                    if (!($idx['auto'] ?? false)) $creates[] = [$n['seq'], $n['table'], $indexSql($n, $idx)];
                continue;
            }
            $o = $oldT[$id];
            if ($o === $n) continue;
            $label = $n['label'] ?? $n['table'];
            if ($o['table'] !== $n['table']) {
                // A name that another surviving table still holds would need a temporary name.
                foreach ($newT as $other => $x) if ($other !== $id && isset($oldT[$other]) && $oldT[$other]['table'] === $n['table']) return null;
                $renames[] = [$n['seq'], $o['table'], 'ALTER TABLE ' . $q($o['table']) . ' RENAME TO ' . $q($label)];
            }
            $on = array_column($o['cols'], 'name');
            $nn = array_column($n['cols'], 'name');
            $ol = array_map(static fn ($c) => $c['label'] ?? $c['name'], $o['cols']);
            $nl = array_map(static fn ($c) => $c['label'] ?? $c['name'], $n['cols']);
            $alter = 'ALTER TABLE ' . $q($label) . ' ';
            if (count($on) === count($nn)) {
                $changed = [];
                foreach ($on as $i => $name) if ($name !== $nn[$i] || $ol[$i] !== $nl[$i]) $changed[] = $i;
                foreach ($changed as $i)
                    foreach ($changed as $j) if ($i !== $j && $on[$j] === $nn[$i]) return null;
                foreach ($changed as $i) {
                    if (in_array($nn[$i], array_diff_key($on, [$i => 1]), true)) return null;
                    $columns[] = [$n['seq'], $n['table'], $alter . 'RENAME COLUMN ' . $q($on[$i]) . ' TO ' . $q($nl[$i])];
                }
            } elseif (count($nn) === count($on) + 1) {
                if (array_slice($nn, 0, count($on)) !== $on || $o['table'] !== $n['table'] || !isset($o['sql'], $n['sql'])) return null;
                $text = self::addedText($o['sql'], $n['sql']);
                if ($text === null) return null;
                $columns[] = [$n['seq'], $n['table'], $alter . 'ADD COLUMN ' . $text];
            } elseif (count($nn) === count($on) - 1) {
                $gone = null;
                foreach ($on as $i => $name) {
                    $rest = $on;
                    unset($rest[$i]);
                    if (array_values($rest) === $nn) {
                        $gone = $i;
                        break;
                    }
                }
                if ($gone === null) return null;
                $columns[] = [$n['seq'], $n['table'], $alter . 'DROP COLUMN ' . $q($on[$gone])];
            } else return null;
            $was = [];
            foreach ($o['indexes'] ?? [] as $idx) if (!($idx['auto'] ?? false)) $was[(string) $idx['name']] = true;
            $now = [];
            foreach ($n['indexes'] ?? [] as $idx) {
                if ($idx['auto'] ?? false) continue;
                $now[(string) $idx['name']] = true;
                if (!isset($was[(string) $idx['name']])) $addIndexes[] = [$n['seq'], $idx['name'], $indexSql($n, $idx)];
            }
            foreach ($was as $name => $_) if (!isset($now[(string) $name])) $dropIndexes[] = [$n['seq'], (string) $name, 'DROP INDEX ' . $q((string) $name)];
        }
        $byName = static fn (array $a, array $b): int => $a[0] <=> $b[0] ?: strcmp((string) $a[1], (string) $b[1]);
        $byNameDesc = static fn (array $a, array $b): int => $byName($b, $a);
        usort($dropViews, $byNameDesc);
        usort($dropTables, $byNameDesc);
        usort($renames, $byName);
        usort($columns, $byName);
        usort($creates, static fn ($a, $b) => $a[0] <=> $b[0]);
        usort($dropIndexes, $byName);
        usort($addIndexes, $byName);
        usort($createViews, $byName);
        $out = [];
        foreach ([$dropViews, $dropTables, $renames, $columns, $creates, $dropIndexes, $addIndexes, $createViews] as $group)
            foreach ($group as $item) $out[] = $item[count($item) - 1];
        return $out;
    }

    /** The column definition ALTER TABLE ... ADD COLUMN inserted into the CREATE TABLE text ", <text>"; null when not unique. */
    private static function addedText(string $old, string $new): ?string {
        $lo = strlen($old);
        $ln = strlen($new);
        if ($ln <= $lo + 2) return null;
        $p = 0;
        while ($p < $lo && $old[$p] === $new[$p]) $p++;
        $s = 0;
        while ($s < $lo && $old[$lo - 1 - $s] === $new[$ln - 1 - $s]) $s++;
        $found = null;
        for ($e = max(0, $lo - $s); $e <= $p; $e++) {
            if (substr($new, $e, 2) !== ', ') continue;
            $text = substr($new, $e + 2, $ln - $lo - 2);
            if ($found !== null && $found !== $text) return null;
            $found = $text;
        }
        return $found;
    }
}
