<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Experimental S3 history inventory (split from Database.php; behaviour unchanged).
final class RemoteHistory {
    /** Non-destructive verified inventory; preserves all history, never authorizes deletion. */
    public static function reachability(Database $db): array {
        if (!$db->objects instanceof S3Store || $db->objects !== $db->commits)
            throw new \LogicException('Requires S3 v9');
        $s = $db->objects;
        return $s->withFreshReads(function () use ($db, $s) {
            $c = $s->control();
            $roots = [];
            $live = [];
            $manifests = [];
            foreach ($c['pins'] as $p) $roots[] = $p['manifest_id'];
            foreach ($c['readers'] as $p) $roots[] = $p['snapshot'];
            foreach ($c['queue'] as $key => $p) {
                $raw = $s->get($p['object']);
                $r = Codec::decode($raw);
                DistributedQueue::request($r);
                if ('t:' . $r['id'] !== $key || $p['snapshot'] !== $r['snapshot'] || strlen($raw) !== $p['bytes'])
                    throw new StorageError('Queue inventory mismatch');
                $roots[] = $p['snapshot'];
                $live[$p['object']] = true;
            }
            foreach ($c['receipts'] as $p) {
                $s->get($p['object']);
                $live[$p['object']] = true;
                $roots[] = $p['head'];
            }
            $h = $c['head'];
            while ($h !== null) {
                if (isset($manifests[$h])) throw new StorageError('Manifest cycle');
                $manifests[$h] = true;
                $live[$h] = true;
                $m = $db->metadata->read($h, $db->engine->name(), true);
                foreach ($db->engine->objects($m['state']) as $id) {
                    if (!isset($live[$id])) $s->get($id);
                    $live[$id] = true;
                }
                $h = $m['parent'];
            }
            foreach ($roots as $root)
                if ($root !== null && !isset($manifests[$root]))
                    throw new StorageError('Protected snapshot not in confirmed history');
            if ($s->control()['revision'] !== $c['revision'])
                throw new Conflict('Control changed during inventory; repeat');
            return [
                'revision' => $c['revision'],
                'manifests' => count($manifests),
                'objects' => count($live),
                'reader_pins' => count($c['readers']),
                'pending' => count($c['queue']),
                'receipts' => count($c['receipts']),
                'deletion_authorized' => false
            ];
        });
    }
}
