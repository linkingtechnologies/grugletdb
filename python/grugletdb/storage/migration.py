# SPDX-License-Identifier: LGPL-3.0-only
"""Domain migration (port of src/DomainMigration.php): copy one snapshot into a fresh encryption domain."""
import copy as _copy
import time

from ..sql import integrity
from .writer import BinaryLsm, Conflict, Database, LocalStore, StorageError, check_id


def copy(source, destination, snapshot=None, sql=True):
    """Copy one snapshot to a fresh domain. No history, pins or queue entries are transferred.

    The destination is exclusively reserved for migration by the operator until success.
    """
    store = source.store
    if not isinstance(store, LocalStore):
        if hasattr(store, 'queued_publish'):
            raise StorageError('v8 migration not qualified')
        raise StorageError('Migration requires protected binary source')
    if not isinstance(source.engine, BinaryLsm) or not isinstance(destination, LocalStore):
        raise StorageError('Migration requires protected binary source')
    if destination.identity_domain() == 'plain-sha256':
        raise StorageError('Migration destination must be encrypted')
    if store.identity_domain() == destination.identity_domain():
        raise StorageError('Migration requires a different identity domain')
    start = time.perf_counter_ns()
    lease = store.protect()
    dest_lease = None
    try:
        dest_lease = destination.protect()
        if destination.head() is not None:
            raise StorageError('Migration destination must not have a HEAD')
        head = store.head()
        if head is None:
            raise StorageError('Empty source')
        if snapshot is None:
            snapshot = head
        # Explicit snapshot must be reachable from the captured committed HEAD.
        # Refuse an orphan staged manifest or a pruned ancestry rather than guessing.
        check_id(snapshot)
        cursor, seen = head, set()
        while cursor != snapshot:
            if cursor is None or cursor in seen:
                raise StorageError('Snapshot is not in committed source history')
            seen.add(cursor)
            cursor = source.read_manifest(cursor)['parent']

        before = integrity.check(source, sql, snapshot)
        state = _copy.deepcopy(source.state(snapshot))
        ids = {}
        nbytes = 0
        for run in state['runs']:
            run.pop('_ref', None)
            for block in run['blocks']:
                old = block['id']
                if old not in ids:
                    raw = store.get(old)
                    new = destination.put(raw)
                    if destination.get(new) != raw:
                        raise StorageError('Migration block verification failed')
                    ids[old] = new
                    nbytes += len(raw)
                block['id'] = ids[old]
        target = Database(destination, BinaryLsm(destination, pack_target=262144), compact_threshold=0)
        # A new history root: no invalid parent IDs or transaction outcomes from the old domain.
        nxt = target.manifest(None, state, None)
        after = integrity.check(target, sql, nxt)
        # Compare all visible keys, including catalog, indexes, counters and arbitrary binary values.
        a = source.engine.rows(source.state(snapshot))
        b = target.engine.rows(target.state(nxt))
        count = 0
        a, b = iter(a), iter(b)
        end = object()
        while True:
            ra, rb = next(a, end), next(b, end)
            if ra is end or rb is end:
                if ra is not rb:
                    raise StorageError('Migration row count mismatch')
                break
            if ra != rb:
                raise StorageError('Migration logical mismatch')
            count += 1
        if not destination.compare_and_swap(None, nxt):
            raise Conflict('Migration destination was published concurrently')
        return {
            'source_snapshot': snapshot,
            'destination_snapshot': nxt,
            'blocks_copied': len(ids),
            'block_payload_bytes': nbytes,
            'visible_keys_verified': count,
            'source_integrity': before,
            'destination_integrity': after,
            'elapsed_ms': (time.perf_counter_ns() - start) / 1e6,
        }
    finally:
        if dest_lease is not None:
            dest_lease.release()
        lease.release()
