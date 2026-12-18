<?php

declare(strict_types=1);

namespace GrugletDB;

// Adapted from SlateDB manifest/store.rs::read_referenced_manifests (604-628).
// Upstream SlateDB copyright 2024 Chris Riccomini, Apache-2.0.
// Modified Rust-to-PHP adaptation; see reference/slatedb and CODE_PROVENANCE.md.
// SPDX-License-Identifier: LGPL-3.0-only
final class CheckpointRoots {
    // Port of SlateDB manifest/store.rs::new_checkpoint (337-365): choose the
    // source checkpoint's manifest or the current committed manifest. GrugletDB
    // uses content IDs, explicit names, and manual deletion rather than expiry.
    public static function newCheckpoint(?string $head, array $checkpoints, ?string $sourceName = null): array {
        if ($sourceName !== null) {
            $source = $checkpoints['cp:' . $sourceName] ?? throw new StorageError('Source checkpoint missing');
            $manifestId = $source['manifest_id'];
        } else {
            $manifestId = $head ?? throw new StorageError('Empty database');
        }
        return ['manifest_id' => $manifestId, 'created_us' => (int) (microtime(true) * 1000000)];
    }

    /** Resolve each distinct referenced manifest once, including current HEAD. */
    public static function readReferencedManifests(?string $head, array $checkpoints, callable $read): array {
        $referenced = [];
        if ($head !== null) $referenced[$head] = $read($head);
        $ids = array_column($checkpoints, 'manifest_id');
        foreach ($ids as $id) {
            if (!is_string($id)) throw new StorageError('Invalid checkpoint manifest');
            Codec::checkId($id);
            if (!array_key_exists($id, $referenced)) $referenced[$id] = $read($id);
        }
        return $referenced;
    }
}

// Legacy PHP type names; native declarations above are authoritative.
