<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// EXPERIMENTAL: remote backend, not production-qualified (see docs/remote/README.md).
// Original offline protocol. See docs/history/milestones/M11.7.md for archaeological analysis.
require_once __DIR__ . '/S3Store.php';
require_once __DIR__ . '/../Database.php';

final class RemoteGarbageCollector {
    public const MAX_INVENTORY = 10000;

    private static function store(Database $db): S3Store {
        $s = $db->objects;
        if (!$s instanceof S3Store || $db->commits !== $s || !$db->engine instanceof BinaryLsm)
            throw new StorageError('GC requires queued binary S3 v4');
        return $s;
    }

    /** Entire confirmed history remains live. This is not a history-retention GC. */
    public static function plan(Database $db, array $inventory, int $epoch, string $token): array {
        $s = self::store($db);
        if (!array_is_list($inventory) || count($inventory) > self::MAX_INVENTORY)
            throw new StorageError('GC inventory must be a bounded list of object IDs');
        $unique = [];
        foreach ($inventory as $id) {
            if (!is_string($id)) throw new StorageError('Invalid inventory ID');
            Codec::checkId($id);
            if (isset($unique[$id])) throw new StorageError('Duplicate inventory ID');
            $unique[$id] = true;
        }
        sort($inventory, SORT_STRING);
        return $s->withFreshReads(function () use ($db, $s, $inventory, $epoch, $token) {
            $c = $s->recoverableGcControl($epoch, $token);
            if (($c['gc_intent'] ?? null) !== null) throw new Conflict('GC intent already active');
            $live = [];
            $manifests = [];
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
            foreach ($c['pins'] as $pin)
                if (!isset($manifests[$pin['manifest_id']]))
                    throw new StorageError('Checkpoint outside confirmed history');
            // Partial inventory is allowed: it can only omit candidates, not live roots.
            $candidates = [];
            $bytes = 0;
            foreach ($inventory as $id)
                if (!isset($live[$id])) {
                    $entry = $s->gcCandidate($id);
                    $candidates[] = $entry;
                    $bytes += $entry['bytes'];
                }
            $s->recoverableGcControl($epoch, $token, $c['revision']);
            $p = [
                'format' => 'grugletdb-generation-gc-plan-v1',
                'scope' => $s->gcScope(),
                'revision' => $c['revision'],
                'epoch' => $epoch,
                'head' => $c['head'],
                'manifests' => count($manifests),
                'live_objects' => count($live),
                'checkpoints' => count($c['pins']),
                'inventory' => $inventory,
                'candidates' => $candidates,
                'candidate_bytes' => $bytes,
                'deletion_authorized' => false
            ];
            $p['digest'] = Codec::id(Codec::encode($p));
            return $p;
        });
    }
}
