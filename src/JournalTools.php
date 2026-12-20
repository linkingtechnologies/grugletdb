<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Readers of a journal directory (docs/JOURNAL.md): scan, verify and replay. python/grugletdb/journaltools.py is the mirror.
require_once __DIR__ . '/Journal.php';
require_once __DIR__ . '/Integrity.php';

final class JournalTools {
    private const MAX_PROBLEMS = 20;
    private const MAX_WALK = 100000;

    /** Lines of commits.csv up to the last complete marker, with the byte range each marker adds to every file. */
    public static function scan(string $dir): array {
        $raw = @file_get_contents($dir . '/commits.csv');
        if ($raw === false) throw new JournalError('Missing commits.csv');
        $end = strrpos($raw, "\n");
        $complete = $end === false ? '' : substr($raw, 0, $end + 1);
        $problems = [];
        $lines = [];
        $cursor = [];
        $offset = 0;
        $first = true;
        while ($offset < strlen($complete)) {
            $nl = strpos($complete, "\n", $offset);
            $text = substr($complete, $offset, $nl - $offset);
            $offset = $nl + 1;
            try {
                $f = Csv::parseRecord($text);
            } catch (CsvError) {
                $problems[] = 'commits.csv: damaged record after line ' . count($lines);
                break;
            }
            if ($first) {
                $first = false;
                if ($f !== Journal::COLUMNS) throw new JournalError('Not a journal: commits.csv header');
                continue;
            }
            if (count($f) !== count(Journal::COLUMNS) || !is_int($f[0]) || !is_string($f[1]) || !is_int($f[3]) || !is_int($f[6]) || !is_int($f[8])) {
                $problems[] = 'commits.csv: malformed line ' . (count($lines) + 1);
                break;
            }
            $line = array_combine(Journal::COLUMNS, $f);
            $line['items'] = [];
            if ($line['kind'] === 'commit' && is_string($line['tables'])) {
                foreach (explode(';', $line['tables']) as $item) {
                    $at = strrpos($item, '@');
                    if ($at === false) {
                        $problems[] = 'seq ' . $line['seq'] . ': malformed file list';
                        continue;
                    }
                    $file = substr($item, 0, $at);
                    $to = (int) substr($item, $at + 1);
                    $line['items'][$file] = [$cursor[$file] ?? 0, $to];
                    $cursor[$file] = $to;
                }
            }
            $lines[] = $line;
        }
        if ($first && $complete === '') throw new JournalError('Not a journal: commits.csv is empty');
        return ['lines' => $lines, 'torn' => strlen($complete) < strlen($raw), 'problems' => $problems, 'ends' => $cursor];
    }

    private static function range(string $path, int $start, int $end): ?string {
        $h = @fopen($path, 'rb');
        if ($h === false) return null;
        fseek($h, $start);
        $data = $end > $start ? (string) fread($h, $end - $start) : '';
        fclose($h);
        return strlen($data) === $end - $start ? $data : null;
    }

    private static function header(string $path): ?array {
        $h = @fopen($path, 'rb');
        if ($h === false) return null;
        $l = fgets($h);
        fclose($h);
        if ($l === false) return null;
        try {
            return Csv::parseRecord(rtrim($l, "\n"));
        } catch (CsvError) {
            return null;
        }
    }

    // ---- verify ----------------------------------------------------------------------------------------------

    /** Returns [report, exit code]: 0 ok, 4 gaps, 1 problems. */
    public static function verify(string $dir, ?string $dbDir, ?EncryptionProvider $enc = null): array {
        $scan = self::scan($dir);
        $lines = $scan['lines'];
        $problems = $scan['problems'];
        $warnings = [];
        $torn = $scan['torn'];
        $records = 0;
        $commits = 0;
        $baselines = 0;
        $gaps = 0;
        $prev = null;
        $headers = [];
        foreach ($lines as $i => $l) {
            $seq = $l['seq'];
            if ($seq !== $i + 1) $problems[] = 'seq ' . $seq . ': expected ' . ($i + 1);
            if ($prev !== null) {
                $sibling = $l['snapshot'] === $prev['snapshot'];
                if ($l['time_us'] < $prev['time_us'] || ($l['time_us'] === $prev['time_us'] && !$sibling && $l['time_us'] !== 0))
                    $problems[] = 'seq ' . $seq . ': time_us does not increase';
                if ($l['kind'] === 'commit' && $l['skipped'] === 0) {
                    $want = $sibling ? $prev['parent'] : $prev['snapshot'];
                    if ($l['parent'] !== $want) $problems[] = 'seq ' . $seq . ': parent does not continue the chain';
                }
            } elseif ($l['kind'] === 'commit' && $l['parent'] !== null) $problems[] = 'seq ' . $seq . ': the first commit has a parent';
            $prev = $l;
            if ($l['kind'] === 'gap') $gaps++;
            if ($l['kind'] === 'baseline' || $l['kind'] === 'gap') {
                $baselines++;
                $name = (string) $l['tables'];
                if (preg_match('/\Abaseline-[0-9]+\z/D', $name) !== 1) {
                    $problems[] = 'seq ' . $seq . ': invalid baseline directory';
                    continue;
                }
                try {
                    $m = Export::verifyDir($dir . '/' . $name)['manifest'];
                    if (($m['snapshot'] ?? null) !== $l['snapshot']) $problems[] = 'seq ' . $seq . ': baseline snapshot differs';
                } catch (\Throwable $e) {
                    $problems[] = 'seq ' . $seq . ': ' . $name . ': ' . $e->getMessage();
                }
                continue;
            }
            if ($l['kind'] !== 'commit') {
                $problems[] = 'seq ' . $seq . ': unknown kind';
                continue;
            }
            $commits++;
            $n = 0;
            foreach ($l['items'] as $file => [$start, $to]) {
                if ($file === 'ddl.sql') {
                    $text = self::range($dir . '/ddl.sql', $start, $to);
                    if ($text === null) $problems[] = 'seq ' . $seq . ': ddl.sql is shorter than recorded';
                    elseif (!str_contains($text, '-- seq ' . $seq . ' ')) $problems[] = 'seq ' . $seq . ': ddl.sql block mismatch';
                    continue;
                }
                if (preg_match('/\Atables\/[a-z0-9_]+(?:\.[0-9]+)?\.csv\z/D', $file) !== 1) {
                    $problems[] = 'seq ' . $seq . ': invalid file ' . $file;
                    continue;
                }
                $text = self::range($dir . '/' . $file, $start, $to);
                if ($text === null) {
                    $problems[] = 'seq ' . $seq . ': ' . $file . ' is shorter than recorded';
                    continue;
                }
                try {
                    $rows = Csv::decode($text);
                } catch (CsvError) {
                    $problems[] = 'seq ' . $seq . ': ' . $file . ' is not valid CSV';
                    continue;
                }
                if ($start === 0) {
                    $headers[$file] = array_shift($rows);
                    if (!is_array($headers[$file]) || array_slice($headers[$file], 0, 3) !== ['_seq', '_op', '_rowid'])
                        $problems[] = 'seq ' . $seq . ': ' . $file . ' has an invalid header';
                } elseif (!isset($headers[$file])) {
                    $headers[$file] = self::header($dir . '/' . $file);
                }
                $width = is_array($headers[$file] ?? null) ? count($headers[$file]) : -1;
                foreach ($rows as $r) {
                    if (
                        count($r) !== $width || $r[0] !== $seq || ($r[1] !== 'I' && $r[1] !== 'D') || !is_int($r[2])
                            || ($r[1] === 'D' && count(array_filter(array_slice($r, 3), static fn ($v) => $v !== null)) > 0)
                    ) {
                        $problems[] = 'seq ' . $seq . ': ' . $file . ' has an invalid record';
                        break;
                    }
                }
                $n += count($rows);
            }
            $records += $n;
            if ($n !== $l['rows']) $problems[] = 'seq ' . $seq . ': ' . $n . ' records, ' . $l['rows'] . ' recorded';
        }
        foreach ($scan['ends'] as $file => $to) {
            $size = @filesize($dir . '/' . $file);
            if ($size !== false && $size > $to) $torn = true;
        }
        if ($torn) $warnings[] = 'torn tail: bytes after the last commit marker are ignored';
        $head = $lines ? $lines[count($lines) - 1]['snapshot'] : null;
        $dbHead = null;
        $dbStatus = null;
        $behind = null;
        $missing = 0;
        if ($dbDir !== null) {
            [$dbHead, $dbStatus, $behind, $missing, $more] = self::compareDb($dbDir, $enc, $lines, $head);
            array_push($warnings, ...$more);
        }
        $gapped = $gaps > 0 || $missing > 0;
        $status = $problems ? 'error' : ($gapped ? 'gaps' : 'ok');
        $report = [
            'status' => $status,
            'lines' => count($lines),
            'commits' => $commits,
            'baselines' => $baselines,
            'gaps' => $gaps,
            'unjournaled_commits' => $dbDir === null ? null : $missing,
            'torn_tail' => $torn,
            'records' => $records,
            'head' => $head,
            'head_seq' => $lines ? $lines[count($lines) - 1]['seq'] : 0,
            'db_head' => $dbHead,
            'db_status' => $dbStatus,
            'behind' => $behind,
            'problems' => array_slice($problems, 0, self::MAX_PROBLEMS),
            'warnings' => $warnings,
        ];
        return [$report, $status === 'ok' ? 0 : ($status === 'gaps' ? 4 : 1)];
    }

    private static function compareDb(string $dbDir, ?EncryptionProvider $enc, array $lines, ?string $head): array {
        $store = LocalStore::forInspection($dbDir, $enc);
        $dbHead = $store->head();
        $warnings = [];
        $known = [];
        foreach ($lines as $l) $known[$l['snapshot']] = true;
        $first = $lines ? $lines[0]['snapshot'] : null;
        $status = 'unknown';
        $behind = 0;
        $missing = 0;
        $found = false;
        $n = 0;
        try {
            for ($id = $dbHead; $id !== null && $n < self::MAX_WALK; $n++) {
                if ($id === $head) $found = true;
                $m = Codec::decode($store->get($id));
                $commit = ($m['tx'] ?? null) !== null || ($m['txs'] ?? []) !== [];
                if ($commit && !$found) $behind++;
                elseif ($commit && !isset($known[$id])) $missing++;
                if ($id === $first) break;
                $id = $m['parent'] ?? null;
            }
        } catch (\Throwable) {
            $warnings[] = 'the store history could not be read completely';
        }
        if ($head === null) $status = 'unknown';
        elseif ($dbHead === $head) $status = 'equal';
        elseif ($found) $status = 'behind';
        elseif (isset($known[$dbHead ?? ''])) $status = 'ahead';
        if ($status === 'unknown') {
            $behind = null;
            $warnings[] = 'the journal head is not in the store history';
        } elseif ($status === 'ahead') {
            $behind = null;
            $warnings[] = 'the journal is ahead of the store (store restored from an older state?)';
        }
        return [$dbHead, $status, $behind, $found ? $missing : 0, $warnings];
    }

    // ---- replay ----------------------------------------------------------------------------------------------

    /** Rebuild a database at $out from the journal up to $toSeq / $at; compare with $source when given. [report, code]. */
    public static function replay(string $dir, string $out, ?int $toSeq, ?string $at, ?string $source, ?EncryptionProvider $enc = null): array {
        $scan = self::scan($dir);
        $lines = $scan['lines'];
        if ($scan['problems']) throw new JournalError($scan['problems'][0]);
        if (!$lines) throw new JournalError('The journal has no commits');
        $target = $lines[count($lines) - 1]['seq'];
        if ($toSeq !== null) $target = min($target, $toSeq);
        if ($at !== null) {
            $limit = Export::isoToMicros($at);
            $t = 0;
            foreach ($lines as $l) if ($l['time_us'] <= $limit) $t = $l['seq'];
            $target = min($target, $t);
        }
        if ($target < 1) throw new JournalError('No journal entry at or before the requested point');
        $start = 0;
        foreach ($lines as $l) if ($l['seq'] <= $target && $l['kind'] !== 'commit') $start = $l['seq'];
        if (is_link($out) || (file_exists($out) && !is_dir($out))) throw new JournalError('Target must be a directory');
        if (is_dir($out) && count(scandir($out) ?: []) > 2) throw new JournalError('Target directory must be empty');
        if ($start > 0) {
            Importer::import($dir . '/' . $lines[$start - 1]['tables'], $out, $enc);
        } elseif ($lines[0]['parent'] !== null) throw new JournalError('The journal does not start at an empty database');
        $store = new LocalStore($out, encryption: $enc);
        $database = openDatabase('lsm-o1', $store, 0, 0);
        $db = new Sql\Connection($database);
        $applied = 0;
        $dirs = [];
        foreach ($lines as $l) {
            if ($l['seq'] <= $start || $l['seq'] > $target) continue;
            self::applyLine($db, $dir, $l);
            $applied++;
        }
        $last = $lines[$target - 1];
        unset($db);
        $integrity = Integrity::check($database, true);
        $db = new Sql\Connection($database);
        $tables = 0;
        $rows = 0;
        foreach ($db->tableNames() as $name) {
            $tables++;
            $rows += (int) $db->query('SELECT COUNT(*) FROM ' . Export::quote($name))->rows[0][0];
        }
        $ok = ($integrity['status'] ?? 'ok') === 'ok';
        $equal = null;
        if ($source !== null && $ok) $equal = self::equalToSource($database, $store, $source, $last['snapshot'], $out, $enc);
        unset($db);
        $status = !$ok ? 'error' : ($equal === false ? 'mismatch' : 'ok');
        return [[
            'status' => $status,
            'snapshot' => $last['snapshot'],
            'seq' => $target,
            'baseline_seq' => $start,
            'commits' => $applied,
            'tables' => $tables,
            'rows' => $rows,
            'integrity' => $integrity['status'] ?? 'ok',
            'equal' => $equal,
        ], $status === 'ok' ? 0 : 1];
    }

    private static function applyLine(Sql\Connection $db, string $dir, array $l): void {
        $pre = [];
        $post = [];
        $ops = [];
        $names = [];
        foreach ($l['items'] as $file => [$start, $to]) {
            $text = self::range($dir . '/' . $file, $start, $to);
            if ($text === null) throw new JournalError($file . ' is shorter than recorded');
            if ($file === 'ddl.sql') {
                $mark = '-- seq ' . $l['seq'] . " post\n";
                $p = str_starts_with($text, $mark) ? 0 : strpos($text, "\n" . $mark);
                if ($p === false) $pre = SqlSplit::split($text);
                else {
                    $pre = SqlSplit::split(substr($text, 0, $p));
                    $post = SqlSplit::split(substr($text, $p));
                }
                continue;
            }
            $rows = Csv::decode($text);
            $header = $start === 0 ? array_shift($rows) : self::header($dir . '/' . $file);
            if ($header === null) throw new JournalError($file . ' has no header');
            $ops[] = [$file, array_slice($header, 3), $rows];
        }
        foreach ($db->tableNames() as $name) $names[Export::fileName($name)] = $name;
        foreach ($pre as $sql) $db->execute($sql);
        foreach ($db->tableNames() as $name) $names[Export::fileName($name)] = $name;
        $db->beginTransaction();
        try {
            $deletes = [];
            $inserts = [];
            foreach ($ops as [$file, $cols, $rows]) {
                $base = preg_replace('/\Atables\/|(?:\.[0-9]+)?\.csv\z/', '', $file);
                $table = $names[$base] ?? throw new JournalError('Unknown table in ' . $file);
                $meta = $db->tableMetadata($table);
                foreach ($rows as $r) {
                    $item = [$table, $meta['primaryKey'], $cols, $r];
                    if ($r[1] === 'D') $deletes[] = $item;
                    else $inserts[] = $item;
                }
            }
            $pending = array_merge($deletes, $inserts);
            while ($pending) {
                $failed = [];
                $error = null;
                foreach ($pending as $item) {
                    try {
                        self::applyRow($db, $item);
                    } catch (\Throwable $e) {
                        $failed[] = $item;
                        $error ??= $e;
                    }
                }
                if (count($failed) === count($pending)) throw $error;
                $pending = $failed;
            }
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        foreach ($post as $sql) $db->execute($sql);
    }

    private static function applyRow(Sql\Connection $db, array $item): void {
        [$table, $pk, $cols, $r] = $item;
        $q = Export::quote($table);
        $rowid = $r[2];
        if ($r[1] === 'D') {
            $db->execute('DELETE FROM ' . $q . ' WHERE rowid = ?', [$rowid]);
            return;
        }
        $vals = array_slice($r, 3);
        $set = [];
        $params = [];
        foreach ($cols as $i => $c) {
            if ($c === $pk) continue;
            $set[] = Export::quote($c) . ' = ?';
            $params[] = $vals[$i];
        }
        $exists = $db->query('SELECT 1 FROM ' . $q . ' WHERE rowid = ?', [$rowid])->rows !== [];
        if ($exists && $set) {
            $params[] = $rowid;
            $db->execute('UPDATE ' . $q . ' SET ' . implode(', ', $set) . ' WHERE rowid = ?', $params);
        } elseif (!$exists) {
            $names = array_map(Export::quote(...), $cols);
            if ($pk === null) {
                array_unshift($names, 'rowid');
                array_unshift($vals, $rowid);
            }
            $db->execute('INSERT INTO ' . $q . ' (' . implode(', ', $names) . ') VALUES (' . implode(', ', array_fill(0, count($vals), '?')) . ')', $vals);
        }
    }

    // ---- comparison with the source ----------------------------------------------------------------------------

    private static function equalToSource(Database $database, LocalStore $store, string $source, string $snapshot, string $out, ?EncryptionProvider $enc): ?bool {
        $src = LocalStore::forInspection($source, $enc);
        try {
            $src->get($snapshot);
        } catch (\Throwable) {
            return null;
        }
        $a = $out . '.cmp-source';
        $b = $out . '.cmp-replay';
        try {
            Export::exportStore($src, $a, $snapshot, null);
            Export::export(new LsmSource($database->engine, $database->state($store->head())), $b, ['snapshot' => null, 'time_us' => null]);
            return self::digest($a) === self::digest($b);
        } finally {
            foreach ([$a, $b] as $d) {
                if (is_dir($d)) {
                    Export::wipe($d);
                    @rmdir($d);
                }
            }
        }
    }

    private static function digest(string $dir): string {
        $m = Export::verifyDir($dir)['manifest'];
        $schema = SqlSplit::split((string) file_get_contents($dir . '/schema.sql'));
        sort($schema, SORT_STRING);
        $tables = [];
        foreach ($m['tables'] as $t) $tables[] = [$t['name'], $t['columns'], $t['primary_key'], $t['rows'], $t['sha256']];
        return CanonicalJson::encode(['schema' => $schema, 'sequences' => $m['sequences'], 'user_version' => $m['user_version'], 'tables' => $tables]);
    }
}
