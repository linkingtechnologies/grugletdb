<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Human-readable export (schema.sql + CSV per table) and import of a GrugletDB SQL store.
// Format and guarantees: docs/EXPORT_AND_SALVAGE.md. python/grugletdb/exportimport.py is the exact mirror.
require_once __DIR__ . '/Sql.php';
require_once __DIR__ . '/Integrity.php';
require_once __DIR__ . '/Csv.php';
require_once __DIR__ . '/CanonicalJson.php';

final class ExportError extends \RuntimeException {}

interface ExportSource {
    /** Live entries (key => value) with lo <= key < hi in ascending byte order. */
    public function range(string $lo, string $hi): iterable;
}

final class LsmSource implements ExportSource {
    public function __construct(private BinaryLsm $lsm, private array $state) {}

    public function range(string $lo, string $hi): iterable {
        foreach ($this->lsm->range($this->state, $lo, $hi) as $k => $v) yield (string) $k => $v;
    }
}

/** Sorted in-memory entries; used by salvage after merging the readable blocks of damaged runs. */
final class MemorySource implements ExportSource {
    private array $entries;

    public function __construct(array $entries) {
        ksort($entries, SORT_STRING);
        $this->entries = $entries;
    }

    public function range(string $lo, string $hi): iterable {
        foreach ($this->entries as $k => $v) {
            $k = (string) $k;
            if (strcmp($k, $lo) < 0) continue;
            if (strcmp($k, $hi) >= 0) return;
            yield $k => $v;
        }
    }
}

final class Export {
    public const FORMAT = 'grugletdb-export-v1';
    public const MANIFEST = 'grugletdb-export.json';

    public static function quote(string $name): string {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    public static function fileName(string $table): string {
        if (
            preg_match('/\A[a-z0-9_]{1,64}\z/D', $table) === 1
                && preg_match('/\A(con|prn|aux|nul|com[0-9]|lpt[0-9])(_.*)?\z/D', $table) !== 1
        )
            return $table;
        return 'x_' . substr(hash('sha256', $table), 0, 32);
    }

    /** ISO 8601 (UTC when no offset is given) to microseconds since the epoch. */
    public static function isoToMicros(string $s): int {
        if (
            preg_match(
                '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})[T ]([0-9]{2}):([0-9]{2}):([0-9]{2})(?:\.([0-9]{1,6}))?'
                    . '(Z|[+-][0-9]{2}:[0-9]{2})?\z/D',
                $s,
                $m
            ) !== 1
        )
            throw new \InvalidArgumentException('Invalid ISO 8601 time');
        [$y, $mo, $d, $h, $mi, $se] = array_map('intval', array_slice($m, 1, 6));
        if ($mo < 1 || $mo > 12 || $d < 1 || $d > 31 || $h > 23 || $mi > 59 || $se > 59)
            throw new \InvalidArgumentException('Invalid ISO 8601 time');
        $y -= $mo <= 2 ? 1 : 0;
        $era = intdiv($y >= 0 ? $y : $y - 399, 400);
        $yoe = $y - $era * 400;
        $doy = intdiv(153 * ($mo + ($mo > 2 ? -3 : 9)) + 2, 5) + $d - 1;
        $doe = $yoe * 365 + intdiv($yoe, 4) - intdiv($yoe, 100) + $doy;
        $days = $era * 146097 + $doe - 719468;
        $secs = $days * 86400 + $h * 3600 + $mi * 60 + $se;
        $zone = $m[8] ?? '';
        if ($zone !== '' && $zone !== 'Z') {
            $off = ((int) substr($zone, 1, 2)) * 3600 + ((int) substr($zone, 4, 2)) * 60;
            $secs -= $zone[0] === '-' ? -$off : $off;
        }
        $frac = isset($m[7]) && $m[7] !== '' ? (int) str_pad($m[7], 6, '0') : 0;
        return $secs * 1000000 + $frac;
    }

    /** Deterministic pretty printer (2 spaces); scalars use the canonical JSON encoder. */
    public static function pretty(mixed $v, int $depth = 0): string {
        if (!is_array($v) || $v === []) return CanonicalJson::encode($v);
        $pad = str_repeat('  ', $depth + 1);
        $end = str_repeat('  ', $depth);
        $out = [];
        if (array_is_list($v)) {
            foreach ($v as $item) $out[] = $pad . self::pretty($item, $depth + 1);
            return "[\n" . implode(",\n", $out) . "\n" . $end . ']';
        }
        foreach ($v as $k => $item) $out[] = $pad . CanonicalJson::encode((string) $k) . ': ' . self::pretty($item, $depth + 1);
        return "{\n" . implode(",\n", $out) . "\n" . $end . '}';
    }

    private static function get(ExportSource $src, string $key): ?string {
        foreach ($src->range($key, $key . "\0") as $k => $v) return $k === $key ? $v : null;
        return null;
    }

    public static function ensureEmptyDir(string $out): void {
        if (is_link($out) || (file_exists($out) && !is_dir($out))) throw new ExportError('Output must be a directory');
        if (is_dir($out)) {
            $items = scandir($out);
            if ($items === false || count($items) > 2) throw new ExportError('Output directory must be empty');
        } elseif (!mkdir($out, 0777, true) && !is_dir($out)) throw new ExportError('Cannot create output directory');
    }

    public static function prepareDir(string $out): void {
        self::ensureEmptyDir($out);
        if (!is_dir($out . '/data') && !mkdir($out . '/data')) throw new ExportError('Cannot create output directory');
    }

    public static function wipe(string $dir): void {
        if (!is_dir($dir)) return;
        foreach (scandir($dir) ?: [] as $f) {
            if ($f === '.' || $f === '..') continue;
            $p = $dir . '/' . $f;
            if (is_dir($p) && !is_link($p)) {
                self::wipe($p);
                @rmdir($p);
            } else @unlink($p);
        }
    }

    /**
     * Write the export of one snapshot into $out and verify it by reading it back.
     * $info: snapshot (?string), time_us (?int), partial (bool). With $tolerant, damaged catalog entries and rows
     * are skipped and listed in 'problems' instead of failing.
     * @return array{tables: list<array>, rows: int, problems: list<string>, views: int}
     */
    public static function export(ExportSource $src, string $out, array $info, bool $tolerant = false): array {
        self::prepareDir($out);
        try {
            return self::write($src, $out, $info, $tolerant);
        } catch (\Throwable $e) {
            self::wipe($out);
            throw $e instanceof ExportError ? $e : new ExportError('Export failed', 0, $e);
        }
    }

    private static function write(ExportSource $src, string $out, array $info, bool $tolerant): array {
        $problems = [];
        $tables = [];
        foreach ($src->range('sql:s:', 'sql:s;') as $key => $raw) {
            try {
                $s = Codec::decode($raw);
                $ok = is_string($s['table'] ?? null) && $key === 'sql:s:' . bin2hex($s['table'])
                    && is_string($s['id'] ?? null) && preg_match('/\A[0-9a-f]{32}\z/D', $s['id']) === 1
                    && is_array($s['cols'] ?? null) && array_is_list($s['cols']) && $s['cols'] !== []
                    && is_string($s['sql'] ?? null) && is_int($s['seq'] ?? null);
                foreach ($ok ? $s['cols'] : [] as $c) $ok = $ok && is_array($c) && is_string($c['name'] ?? null);
                if (!$ok) throw new ExportError('Invalid table catalog');
                $tables[] = $s;
            } catch (\Throwable $e) {
                if (!$tolerant) throw new ExportError('Invalid table catalog entry ' . substr($key, 6));
                $problems[] = 'table_catalog_invalid:' . substr($key, 6);
            }
        }
        $views = [];
        foreach ($src->range('sql:w:', 'sql:w;') as $key => $raw) {
            $v = json_decode($raw, true, 8);
            if (
                !is_array($v) || !is_string($v['name'] ?? null) || !is_string($v['sql'] ?? null)
                    || !is_int($v['seq'] ?? null) || $key !== 'sql:w:' . bin2hex($v['name'])
            ) {
                if (!$tolerant) throw new ExportError('Invalid view catalog entry ' . substr($key, 6));
                $problems[] = 'view_catalog_invalid:' . substr($key, 6);
                continue;
            }
            $views[] = $v;
        }
        $entries = [];
        foreach ($tables as $s) {
            $entries[] = [$s['seq'], 0, $s['table'], $s['sql']];
            foreach ($s['indexes'] ?? [] as $idx) {
                if (($idx['auto'] ?? false) || !is_string($idx['name'] ?? null)) continue;
                $sql = $idx['sql'] ?? ('CREATE ' . ($idx['unique'] ? 'UNIQUE ' : '') . 'INDEX ' . self::quote($idx['name'])
                    . ' ON ' . self::quote($s['table']) . ' (' . implode(', ', array_map(self::quote(...), $idx['cols'])) . ')');
                $entries[] = [$idx['seq'] ?? $s['seq'], 1, $idx['name'], $sql];
            }
        }
        foreach ($views as $v) $entries[] = [$v['seq'], 2, $v['name'], $v['sql']];
        usort($entries, static fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]] ?: strcmp($a[2], $b[2]));
        $schema = "-- grugletdb-export-v1 schema\n";
        foreach ($entries as $e) $schema .= self::statement($e[3]);
        $sequences = [];
        usort($tables, static fn ($a, $b) => $a['seq'] <=> $b['seq'] ?: strcmp($a['table'], $b['table']));
        foreach ($tables as $s) {
            if (!($s['autoincrement'] ?? false)) continue;
            $v = self::get($src, 'sql:a:' . $s['id']);
            if ($v === null || preg_match('/\A-?[0-9]+\z/D', $v) !== 1) continue;
            $sequences[] = ['table' => $s['table'], 'seq' => (int) $v];
        }
        usort($sequences, static fn ($a, $b) => strcmp($a['table'], $b['table']));
        foreach ($sequences as $q)
            $schema .= 'INSERT INTO sqlite_sequence(name,seq) VALUES(\'' . str_replace("'", "''", $q['table']) . "'," . $q['seq'] . ");\n";
        $uv = self::get($src, 'sql:v:user_version');
        $userVersion = $uv !== null && preg_match('/\A-?[0-9]+\z/D', $uv) === 1 ? (int) $uv : null;
        if ($userVersion !== null) $schema .= 'PRAGMA user_version=' . $userVersion . ";\n";
        if (file_put_contents($out . '/schema.sql', $schema) !== strlen($schema)) throw new ExportError('Write failed');

        $doc = [];
        $report = [];
        $total = 0;
        foreach ($tables as $s) {
            $names = array_column($s['cols'], 'name');
            $file = 'data/' . self::fileName($s['table']) . '.csv';
            $h = fopen($out . '/' . $file, 'wb');
            if ($h === false) throw new ExportError('Write failed');
            $w = new CsvWriter($h, true);
            $w->writeRow(array_merge(['_rowid'], $names));
            $pre = 'sql:r:' . $s['id'] . ':';
            $rows = 0;
            $skipped = 0;
            foreach ($src->range($pre, 'sql:r:' . $s['id'] . ';') as $key => $raw) {
                try {
                    $suffix = substr($key, strlen($pre));
                    if (preg_match('/\A[0-9a-f]{16}\z/D', $suffix) !== 1) throw new ExportError('Invalid row key');
                    $vals = Sql\Values::decodeRow($raw);
                    if (count($vals) !== count($names)) throw new ExportError('Row arity mismatch');
                    $row = array_merge([Bytes::i64(hex2bin($suffix), 0) ^ PHP_INT_MIN], $vals);
                } catch (\Throwable $e) {
                    if (!$tolerant) throw new ExportError('Invalid row in table ' . $s['table']);
                    $skipped++;
                    $problems[] = 'row_invalid:' . $s['id'] . ':' . substr($key, strlen($pre));
                    continue;
                }
                $w->writeRow($row);
                $rows++;
            }
            fclose($h);
            $total += $rows;
            $foreign = [];
            foreach ($s['foreign'] ?? [] as $fk) $foreign[] = ['column' => $fk['column'], 'table' => $fk['table']];
            $doc[] = [
                'name' => $s['table'],
                'file' => $file,
                'columns' => $names,
                'primary_key' => $s['pk'] ?? null,
                'foreign' => $foreign,
                'rows' => $rows,
                'sha256' => $w->sha256(),
            ];
            $report[] = ['name' => $s['table'], 'rows' => $rows, 'skipped_rows' => $skipped];
        }
        $manifest = [
            'format' => self::FORMAT,
            'csv_format' => Csv::FORMAT,
            'snapshot' => $info['snapshot'] ?? null,
            'time_us' => $info['time_us'] ?? null,
            'partial' => (bool) ($info['partial'] ?? false),
            'user_version' => $userVersion,
            'schema' => ['file' => 'schema.sql', 'sha256' => hash('sha256', $schema)],
            'sequences' => $sequences,
            'tables' => $doc,
        ];
        $text = self::pretty($manifest) . "\n";
        if (file_put_contents($out . '/' . self::MANIFEST, $text) !== strlen($text)) throw new ExportError('Write failed');
        // Read the output back: counts, hashes and shape must match what was written.
        $check = self::verifyDir($out);
        if ($check['rows'] !== $total) throw new ExportError('Verification row count mismatch');
        return ['tables' => $report, 'rows' => $total, 'problems' => $problems, 'views' => count($views)];
    }

    private static function statement(string $sql): string {
        $sql = rtrim($sql, " \t\r\n;");
        $last = strrpos($sql, "\n");
        $tail = $last === false ? $sql : substr($sql, $last + 1);
        return $sql . (str_contains($tail, '--') ? "\n;" : ';') . "\n";
    }

    /** Re-read an export directory: manifest, schema hash, every CSV hash, header and row count. */
    public static function verifyDir(string $dir): array {
        $raw = @file_get_contents($dir . '/' . self::MANIFEST);
        if ($raw === false) throw new ExportError('Missing ' . self::MANIFEST);
        $m = json_decode($raw, true, 32);
        if (
            !is_array($m) || ($m['format'] ?? null) !== self::FORMAT || ($m['csv_format'] ?? null) !== Csv::FORMAT
                || !is_array($m['tables'] ?? null) || !is_array($m['schema'] ?? null)
        )
            throw new ExportError('Invalid export manifest');
        $schemaFile = $dir . '/schema.sql';
        if (!is_file($schemaFile) || !hash_equals((string) $m['schema']['sha256'], (string) hash_file('sha256', $schemaFile)))
            throw new ExportError('schema.sql hash mismatch');
        $rows = 0;
        foreach ($m['tables'] as $t) {
            $file = $dir . '/' . $t['file'];
            if (preg_match('/\Adata\/[a-z0-9_]+\.csv\z/D', $t['file']) !== 1 || !is_file($file))
                throw new ExportError('Missing data file for ' . $t['name']);
            if (!hash_equals($t['sha256'], (string) hash_file('sha256', $file)))
                throw new ExportError('CSV hash mismatch for ' . $t['name']);
            $h = fopen($file, 'rb');
            $n = 0;
            $width = count($t['columns']) + 1;
            foreach ((new CsvReader($h))->rows() as $i => $row) {
                if ($i === 0) {
                    if ($row !== array_merge(['_rowid'], $t['columns'])) throw new ExportError('CSV header mismatch for ' . $t['name']);
                    continue;
                }
                if (count($row) !== $width || !is_int($row[0])) throw new ExportError('CSV row shape mismatch for ' . $t['name']);
                $n++;
            }
            fclose($h);
            if ($n !== $t['rows']) throw new ExportError('CSV row count mismatch for ' . $t['name']);
            $rows += $n;
        }
        return ['manifest' => $m, 'rows' => $rows];
    }

    /** Snapshot ids from $head along the parent chain, newest first, with their manifests. */
    public static function chain(LocalStore $store, ?string $head): array {
        $out = [];
        for ($id = $head, $seen = []; $id !== null && !isset($seen[$id]);) {
            $seen[$id] = true;
            $m = Codec::decode($store->get($id));
            $out[] = [$id, $m['time_us'] ?? null];
            $id = $m['parent'] ?? null;
        }
        return $out;
    }

    /** Export the (default HEAD) snapshot of a healthy store. Returns the CLI report. */
    public static function exportStore(LocalStore $store, string $out, ?string $snapshot, ?string $at): array {
        $lease = $store->protect();
        $meta = new ManifestMetadata($store);
        $id = $snapshot ?? $store->head();
        if ($id === null) throw new ExportError('Store has no committed snapshot');
        if ($at !== null) {
            $limit = self::isoToMicros($at);
            $id = null;
            foreach (self::chain($store, $store->head()) as [$sid, $t]) {
                if (is_int($t) && $t <= $limit) {
                    $id = $sid;
                    break;
                }
            }
            if ($id === null) throw new ExportError('No snapshot at or before the requested time');
        }
        Codec::checkId($id);
        $m = $meta->read($id, 'lsm-binary', true);
        $r = self::export(new LsmSource(new BinaryLsm($store), $m['state']), $out, ['snapshot' => $id, 'time_us' => $m['time_us'] ?? null]);
        unset($lease);
        return ['snapshot' => $id, 'time_us' => $m['time_us'] ?? null] + $r;
    }
}

final class SqlSplit {
    /** Statements of a SQL script: quote- and comment-aware split at top-level semicolons. */
    public static function split(string $sql): array {
        $out = [];
        $cur = '';
        $n = strlen($sql);
        for ($i = 0; $i < $n;) {
            $c = $sql[$i];
            if ($c === "'" || $c === '"' || $c === '`' || $c === '[') {
                $close = $c === '[' ? ']' : $c;
                $j = $i + 1;
                while (true) {
                    if ($j >= $n) throw new ExportError('Unterminated quoted text in schema.sql');
                    if ($sql[$j] === $close) {
                        if ($close !== ']' && $j + 1 < $n && $sql[$j + 1] === $close) {
                            $j += 2;
                            continue;
                        }
                        break;
                    }
                    $j++;
                }
                $cur .= substr($sql, $i, $j + 1 - $i);
                $i = $j + 1;
            } elseif ($c === '-' && ($sql[$i + 1] ?? '') === '-') {
                $j = strpos($sql, "\n", $i);
                $j = $j === false ? $n : $j;
                $cur .= substr($sql, $i, $j - $i);
                $i = $j;
            } elseif ($c === '/' && ($sql[$i + 1] ?? '') === '*') {
                $j = strpos($sql, '*/', $i + 2);
                if ($j === false) throw new ExportError('Unterminated comment in schema.sql');
                $cur .= substr($sql, $i, $j + 2 - $i);
                $i = $j + 2;
            } elseif ($c === ';') {
                $out[] = $cur;
                $cur = '';
                $i++;
            } else {
                $cur .= $c;
                $i++;
            }
        }
        $out[] = $cur;
        $res = [];
        foreach ($out as $s) {
            // Strip leading whitespace and whole-line comments, which belong to the script, not the statement.
            while (true) {
                $s = ltrim($s);
                if (str_starts_with($s, '--')) {
                    $j = strpos($s, "\n");
                    $s = $j === false ? '' : substr($s, $j + 1);
                } else break;
            }
            $s = rtrim($s);
            if ($s !== '') $res[] = $s;
        }
        return $res;
    }
}

final class Importer {
    /** Create the store at $dir from an export and verify it. Returns the CLI report. */
    public static function import(string $exportDir, string $dir, ?EncryptionProvider $enc = null): array {
        $check = Export::verifyDir($exportDir);
        $m = $check['manifest'];
        if (is_link($dir) || (file_exists($dir) && !is_dir($dir))) throw new ExportError('Target must be a directory');
        if (is_dir($dir) && count(scandir($dir) ?: []) > 2) throw new ExportError('Target directory must be empty');
        $statements = SqlSplit::split((string) file_get_contents($exportDir . '/schema.sql'));
        $ddl = [];
        $post = [];
        foreach ($statements as $s) {
            if (preg_match('/\ACREATE\s/i', $s) === 1) $ddl[] = $s;
            else $post[] = $s;
        }
        $store = new LocalStore($dir, encryption: $enc);
        $database = openDatabase('lsm-o1', $store, 0, 0);
        $db = new Sql\Connection($database);
        foreach ($ddl as $s) $db->execute($s);
        $deferred = [];
        $loaded = [];
        $byName = [];
        foreach ($m['tables'] as $t) $byName[$t['name']] = $t;
        $pending = array_column($m['tables'], 'name');
        while ($pending) {
            $pick = null;
            foreach ($pending as $i => $name) {
                $ok = true;
                foreach ($byName[$name]['foreign'] as $fk)
                    if ($fk['table'] !== $name && isset($byName[$fk['table']]) && !isset($loaded[$fk['table']])) $ok = false;
                if ($ok) {
                    $pick = $i;
                    break;
                }
            }
            $pick ??= array_key_first($pending);
            $name = $pending[$pick];
            unset($pending[$pick]);
            $t = $byName[$name];
            $defer = [];
            foreach ($t['foreign'] as $fk)
                if ($fk['table'] === $name || (isset($byName[$fk['table']]) && !isset($loaded[$fk['table']])))
                    $defer[$fk['column']] = true;
            self::load($db, $exportDir, $t, $defer, $deferred);
            $loaded[$name] = true;
        }
        foreach ($deferred as [$table, $col, $rowid, $value])
            $db->execute('UPDATE ' . Export::quote($table) . ' SET ' . Export::quote($col) . ' = ? WHERE rowid = ?', [$value, $rowid]);
        foreach ($post as $s) $db->execute($s);
        unset($db);
        $integrity = Integrity::check($database, true);
        $db = new Sql\Connection($database);
        $rows = self::compare($db, $exportDir, $m, $ddl);
        return [
            'tables' => count($m['tables']),
            'rows' => $rows,
            'snapshot' => $m['snapshot'],
            'integrity' => ($integrity['status'] ?? 'ok'),
        ];
    }

    private static function load(Sql\Connection $db, string $dir, array $t, array $defer, array &$deferred): void {
        $cols = $t['columns'];
        $names = array_map([Export::class, 'quote'], $cols);
        $usePk = $t['primary_key'] !== null;
        $head = 'INSERT INTO ' . Export::quote($t['name']) . ' (' . ($usePk ? '' : 'rowid, ') . implode(', ', $names) . ') VALUES ';
        $one = '(' . implode(', ', array_fill(0, count($cols) + ($usePk ? 0 : 1), '?')) . ')';
        $h = fopen($dir . '/' . $t['file'], 'rb');
        $batch = [];
        $params = [];
        $db->beginTransaction();
        try {
            $flush = static function () use ($db, $head, $one, &$batch, &$params): void {
                if (!$batch) return;
                $db->execute($head . implode(', ', array_fill(0, count($batch), $one)), $params);
                $batch = [];
                $params = [];
            };
            foreach ((new CsvReader($h))->rows() as $i => $row) {
                if ($i === 0) continue;
                $rowid = array_shift($row);
                foreach ($cols as $j => $c) {
                    if (isset($defer[$c]) && $row[$j] !== null) {
                        $deferred[] = [$t['name'], $c, $rowid, $row[$j]];
                        $row[$j] = null;
                    }
                }
                if ($usePk) {
                    $pk = array_search($t['primary_key'], $cols, true);
                    if ($row[$pk] !== $rowid) throw new ExportError('Primary key differs from _rowid in ' . $t['name']);
                } else array_unshift($row, $rowid);
                $batch[] = 1;
                array_push($params, ...$row);
                if (count($batch) >= 100) $flush();
            }
            $flush();
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        } finally {
            fclose($h);
        }
    }

    private static function compare(Sql\Connection $db, string $dir, array $m, array $ddl): int {
        $total = 0;
        foreach ($m['tables'] as $t) {
            $cols = array_map([Export::class, 'quote'], $t['columns']);
            $res = $db->query('SELECT rowid, ' . implode(', ', $cols) . ' FROM ' . Export::quote($t['name']) . ' ORDER BY rowid');
            $h = fopen($dir . '/' . $t['file'], 'rb');
            $it = (new CsvReader($h))->rows();
            $it->current();
            $it->next();
            $n = 0;
            foreach ($res->rows as $row) {
                if (!$it->valid() || Csv::encodeRow(array_values($row)) !== Csv::encodeRow($it->current()))
                    throw new ExportError('Imported row differs from the export in ' . $t['name'] . ' (row ' . ($n + 1) . ')');
                $it->next();
                $n++;
            }
            if ($it->valid() || $n !== $t['rows']) throw new ExportError('Imported row count differs from the export in ' . $t['name']);
            fclose($h);
            $total += $n;
        }
        $have = [];
        foreach ($db->query("SELECT sql FROM sqlite_master WHERE sql IS NOT NULL AND name <> 'sqlite_sequence'")->rows as $r) $have[] = $r[0];
        if ($have !== $ddl) throw new ExportError('Imported schema differs from schema.sql');
        $seq = [];
        foreach ($db->query('SELECT name, seq FROM sqlite_sequence ORDER BY name')->rows as $r) $seq[] = ['table' => $r[0], 'seq' => $r[1]];
        if ($seq !== $m['sequences']) throw new ExportError('Imported sequences differ from the export');
        if ($m['user_version'] !== null && $db->query('PRAGMA user_version')->rows[0][0] !== $m['user_version'])
            throw new ExportError('Imported user_version differs from the export');
        return $total;
    }
}
