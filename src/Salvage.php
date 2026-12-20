<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Corruption-tolerant export of a damaged store. Never writes to, locks or repairs the source.
// Algorithm and guarantees: docs/EXPORT_AND_SALVAGE.md. python/grugletdb/salvage.py is the exact mirror.
require_once __DIR__ . '/Export.php';

/** Read-only object access that verifies identity and records which objects failed and how. */
final class RawStore implements ObjectStore {
    /** @var array<string, string> object id => missing|corrupt */
    public array $failures = [];
    public ?array $last = null;
    public int $opened = 0;
    public int $authFailures = 0;

    public function __construct(private string $dir, private ?EncryptionProvider $enc) {}

    private function fail(string $id, string $kind): never {
        $this->failures[$id] ??= $kind;
        $this->last = [$kind, $id];
        throw new StorageError('Object ' . $kind . ': ' . $id);
    }

    public function get(string $id): string {
        Codec::checkId($id);
        $path = $this->dir . '/objects/' . $id;
        if (!is_file($path)) $this->fail($id, 'missing');
        $b = @file_get_contents($path);
        if ($b === false) $this->fail($id, 'corrupt');
        if ($this->enc !== null) {
            try {
                $b = $this->enc->open('object:' . $id, $b);
            } catch (\Throwable $e) {
                $this->authFailures++;
                $this->fail($id, 'corrupt');
            }
        }
        $actual = $this->enc !== null ? $this->enc->objectId($b) : Codec::id($b);
        if (!hash_equals($id, $actual)) $this->fail($id, 'corrupt');
        $this->opened++;
        return $b;
    }

    public function getRange(string $id, int $offset, int $length): string {
        return substr($this->get($id), $offset, $length);
    }

    public function put(string $bytes): string {
        throw new StorageError('Read only');
    }

    public function head(): ?string {
        $b = @file_get_contents($this->dir . '/HEAD', false, null, 0, 257);
        if ($b === false) return null;
        if (strlen($b) > 256) throw new StorageError('HEAD size limit');
        $id = trim($this->enc !== null ? $this->enc->open('head', $b) : $b);
        Codec::checkId($id);
        return $id;
    }
}

final class Salvage {
    public const REPORT_FORMAT = 'grugletdb-salvage-report-v1';

    private static function manifestOk(mixed $m): bool {
        if (
            !is_array($m) || ($m['format'] ?? null) !== ManifestMetadata::FORMAT || ($m['engine'] ?? null) !== 'lsm-binary'
                || ($m['sql_index_format'] ?? null) !== 'O1' || !array_key_exists('parent', $m)
                || !is_array($m['state'] ?? null) || !is_array($m['state']['run_refs'] ?? null)
                || !array_is_list($m['state']['run_refs'])
        )
            return false;
        foreach ($m['state']['run_refs'] as $r) if (!is_string($r) || preg_match('/\A[0-9a-f]{64}\z/D', $r) !== 1) return false;
        return $m['parent'] === null || (is_string($m['parent']) && preg_match('/\A[0-9a-f]{64}\z/D', $m['parent']) === 1);
    }

    private static function decodeBlock(string $b): array {
        if (substr($b, 0, 4) !== 'GDB3') throw new StorageError('Block magic');
        $p = 4;
        $n = strlen($b);
        $prev = null;
        $out = [];
        while ($p < $n) {
            if ($n - $p < 8) throw new StorageError('Truncated header');
            $klen = Bytes::u32($b, $p);
            $vlen = Bytes::u32($b, $p + 4);
            $p += 8;
            $null = $vlen === 0xffffffff;
            if ($klen > 1048576 || (!$null && $vlen > 16777216) || $klen + ($null ? 0 : $vlen) > $n - $p)
                throw new StorageError('Invalid record length');
            $k = substr($b, $p, $klen);
            $p += $klen;
            $v = $null ? null : substr($b, $p, $vlen);
            if (!$null) $p += $vlen;
            if ($prev !== null && strcmp($prev, $k) >= 0) throw new StorageError('Unsorted block');
            $prev = $k;
            $out[] = [$k, $v];
        }
        return $out;
    }

    private static function readBlock(RawStore $store, mixed $b): string {
        if (!is_array($b) || !is_string($b['id'] ?? null)) throw new StorageError('Invalid block descriptor');
        $raw = $store->get($b['id']);
        if (!array_key_exists('offset', $b) && !array_key_exists('length', $b)) return $raw;
        $offset = $b['offset'] ?? null;
        $length = $b['length'] ?? null;
        if (
            !is_int($offset) || !is_int($length) || $offset < 4 || $length < 4 || substr($raw, 0, 4) !== 'GDP1'
                || $offset > strlen($raw) || $length > strlen($raw) - $offset
        )
            throw new StorageError('Invalid packed block range');
        $block = substr($raw, $offset, $length);
        if (isset($b['sha256']) && !hash_equals((string) $b['sha256'], Codec::id($block))) throw new StorageError('Packed block digest mismatch');
        return $block;
    }

    /** Merge the readable blocks of a snapshot (oldest run first, newer values win), skipping the rest. */
    private static function merge(RawStore $store, array $manifest, array &$problems): MemorySource {
        $entries = [];
        foreach (array_reverse($manifest['state']['run_refs']) as $ref) {
            try {
                $d = Codec::decode($store->get($ref));
                $r = $d['run'] ?? null;
                if (($d['format'] ?? null) !== 'grugletdb-run-v1' || !is_array($r) || !is_array($r['blocks'] ?? null))
                    throw new StorageError('Invalid immutable run descriptor');
            } catch (\Throwable $e) {
                $problems[] = 'run_unreadable:' . $ref;
                continue;
            }
            foreach (array_values($r['blocks']) as $i => $b) {
                try {
                    $pairs = self::decodeBlock(self::readBlock($store, $b));
                } catch (\Throwable $e) {
                    $problems[] = 'block_unreadable:' . $ref . ':' . $i;
                    continue;
                }
                foreach ($pairs as [$k, $v]) {
                    if ($v === null) unset($entries[$k]);
                    else $entries[$k] = $v;
                }
            }
        }
        return new MemorySource($entries);
    }

    /** @return array{0: array, 1: int} report and exit code (0 full, 4 partial, 1 nothing recovered) */
    public static function run(string $dir, string $out, ?EncryptionProvider $enc): array {
        if (!is_dir($dir) || is_link($dir) || !is_dir($dir . '/objects')) throw new ExportError('Existing store required');
        Export::ensureEmptyDir($out);
        $store = new RawStore($dir, $enc);
        $report = [
            'format' => self::REPORT_FORMAT,
            'status' => 'failed',
            'partial' => false,
            'encrypted' => false,
            'chosen_snapshot' => null,
            'chosen_time_us' => null,
            'head' => ['id' => null, 'problem' => null],
            'scanned_objects' => false,
            'candidates' => [],
            'skipped_snapshots' => [],
            'unreadable_objects' => [],
            'tables' => [],
            'rows' => 0,
            'views' => 0,
            'problems' => [],
            'warnings' => [],
        ];
        $finish = static function (string $status, int $code) use (&$report, $out, $store): array {
            $report['status'] = $status;
            $f = [];
            foreach ($store->failures as $id => $kind) $f[] = ['id' => (string) $id, 'problem' => $kind];
            usort($f, static fn ($a, $b) => strcmp($a['id'], $b['id']));
            $report['unreadable_objects'] = $f;
            $text = Export::pretty($report) . "\n";
            if (file_put_contents($out . '/report.json', $text) !== strlen($text)) throw new ExportError('Write failed');
            return [$report, $code];
        };
        // Encryption mode: never mistake a wrong key for corruption.
        $mode = @file_get_contents($dir . '/STORAGE_MODE', false, null, 0, 257);
        $encrypted = null;
        if ($mode !== false && preg_match('/\AGrugletDB-storage-v1\n([^\n]+)\n\z/D', $mode, $mm) === 1) {
            $encrypted = $mm[1] !== 'plain-sha256';
            if ($enc !== null && $enc->domain() !== $mm[1]) {
                $report['encrypted'] = $encrypted;
                $report['warnings'][] = 'The key does not match this store (wrong key); nothing was read.';
                return $finish('wrong_key', 1);
            }
        } else {
            $report['warnings'][] = 'STORAGE_MODE is missing or unreadable; encryption was detected from the objects.';
            foreach (scandir($dir . '/objects') ?: [] as $f) {
                if (preg_match('/\A[0-9a-f]{64}\z/D', $f) !== 1) continue;
                $encrypted = str_starts_with((string) @file_get_contents($dir . '/objects/' . $f, false, null, 0, 4), 'GDE1');
                break;
            }
        }
        $report['encrypted'] = $encrypted === true;
        if ($encrypted === true && $enc === null) {
            $report['warnings'][] = 'The store is encrypted; a key is required (key required).';
            return $finish('key_required', 1);
        }
        if ($encrypted === false && $enc !== null) {
            $report['warnings'][] = 'The store is not encrypted but a key was given (wrong key).';
            return $finish('wrong_key', 1);
        }

        // Candidate manifests: HEAD and its parent chain first, a scan of objects/ when that is not enough.
        $cands = [];
        $headProblem = null;
        $head = null;
        if (!file_exists($dir . '/HEAD')) $headProblem = 'missing';
        else {
            try {
                $head = $store->head();
            } catch (\Throwable $e) {
                $headProblem = 'unreadable';
            }
        }
        $report['head'] = ['id' => $head, 'problem' => $headProblem];
        $broken = false;
        for ($id = $head, $seen = []; $id !== null && !isset($seen[$id]);) {
            $seen[$id] = true;
            try {
                $m = Codec::decode($store->get($id));
                if (!self::manifestOk($m)) throw new StorageError('Invalid manifest');
            } catch (\Throwable $e) {
                $broken = true;
                break;
            }
            $cands[$id] = $m;
            $id = $m['parent'];
        }
        if ($headProblem !== null || $broken) {
            $report['scanned_objects'] = true;
            $report['warnings'][] = $headProblem !== null
                ? 'HEAD is ' . $headProblem . '; manifests were found by scanning objects/.'
                : 'The manifest chain from HEAD is broken; manifests were also found by scanning objects/.';
            foreach (scandir($dir . '/objects') ?: [] as $f) {
                if (preg_match('/\A[0-9a-f]{64}\z/D', $f) !== 1 || isset($cands[$f])) continue;
                try {
                    $raw = $store->get($f);
                    if ($raw === '' || $raw[0] !== '{') continue;
                    $m = json_decode($raw, true, 512);
                } catch (\Throwable $e) {
                    continue;
                }
                if (self::manifestOk($m)) $cands[$f] = $m;
            }
        }
        $list = [];
        foreach ($cands as $id => $m) $list[] = [(string) $id, is_int($m['time_us'] ?? null) ? $m['time_us'] : null, $m];
        usort($list, static fn ($a, $b) => ($b[1] ?? -1) <=> ($a[1] ?? -1) ?: strcmp($b[0], $a[0]));
        foreach ($list as $c) $report['candidates'][] = ['snapshot' => $c[0], 'time_us' => $c[1]];

        // The newest snapshot that reads completely wins.
        foreach ($list as [$id, $time, $m]) {
            $store->last = null;
            $reason = null;
            try {
                $d = (new ManifestMetadata($store))->decodeManifest($m, 'lsm-binary', true);
                (new BinaryLsm($store))->verifyState($d['state']);
            } catch (\Throwable $e) {
                $reason = $store->last === null ? 'structure_invalid' : 'object_' . $store->last[0];
            }
            if ($reason === null) {
                try {
                    $r = Export::export(new LsmSource(new BinaryLsm($store), $d['state']), $out, ['snapshot' => $id, 'time_us' => $time]);
                    $report['chosen_snapshot'] = $id;
                    $report['chosen_time_us'] = $time;
                    $report['tables'] = $r['tables'];
                    $report['rows'] = $r['rows'];
                    $report['views'] = $r['views'];
                    return $finish('full', 0);
                } catch (\Throwable $e) {
                    $reason = 'export_failed';
                }
            }
            $report['skipped_snapshots'][] = [
                'snapshot' => $id,
                'time_us' => $time,
                'reason' => $reason,
                'object' => $store->last[1] ?? null,
            ];
        }
        if ($enc !== null && $store->opened === 0 && $store->authFailures > 0) {
            $report['warnings'][] = 'No object could be decrypted with the given key (wrong key).';
            return $finish('wrong_key', 1);
        }
        if (!$list) {
            $report['warnings'][] = 'No readable manifest was found; nothing can be recovered.';
            return $finish('failed', 1);
        }

        // Best effort from the newest manifest, skipping what cannot be read.
        [$id, $time, $m] = $list[0];
        $problems = [];
        $store->last = null;
        $src = self::merge($store, $m, $problems);
        try {
            $r = Export::export($src, $out, ['snapshot' => $id, 'time_us' => $time, 'partial' => true], true);
        } catch (\Throwable $e) {
            $report['problems'] = $problems;
            $report['warnings'][] = 'The surviving data could not be exported.';
            return $finish('failed', 1);
        }
        $report['chosen_snapshot'] = $id;
        $report['chosen_time_us'] = $time;
        $report['partial'] = true;
        $report['tables'] = $r['tables'];
        $report['rows'] = $r['rows'];
        $report['views'] = $r['views'];
        $report['problems'] = array_merge($problems, $r['problems']);
        $report['warnings'][] = 'PARTIAL export: no snapshot was fully readable. Unreadable runs and blocks were skipped, '
            . 'so rows may be missing, deleted or overwritten rows may reappear, and the data may violate constraints '
            . 'and be inconsistent between tables.';
        if (!$r['tables'] && $r['views'] === 0) {
            Export::wipe($out);
            $report['partial'] = false;
            $report['chosen_snapshot'] = null;
            $report['chosen_time_us'] = null;
            $report['warnings'][] = 'No table could be recovered.';
            return $finish('failed', 1);
        }
        return $finish('partial', 4);
    }
}
