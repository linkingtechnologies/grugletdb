# SPDX-License-Identifier: LGPL-3.0-only
"""EXPERIMENTAL portable archive and recovery witness (port of experimental/src/PortableBackup.php and RecoveryWitness.php).

An archive is a plain or encrypted local store holding a remapped copy of an S3 v9 store's history plus a catalog
(`grugletdb-portable-archive-v1`) published as its HEAD. Block payloads are copied unchanged; only typed references in
descriptors and manifests are rewritten. Python and PHP produce byte-identical archives and either can verify them or
restore them to a new S3 prefix.

Python runs the same per-snapshot `Integrity::check` equivalent (`grugletdb.sql.integrity`: SQL catalog, constraints,
foreign keys and indexes), and the copy is also compared row by row against its source.
"""
import hashlib
import hmac
import json

from .canonical_json import encode_bytes
from ..sql import integrity
from .s3 import S3Store, _check_name
from .writer import BinaryLsm, Conflict, Database, StorageError, check_id

MAX_MANIFESTS = 10000


def _db(store):
    return Database(store, BinaryLsm(store, 16384, 262144), compact_threshold=0)


def verify_snapshot(db, head):
    """Manifest, descriptors and every block of one snapshot must decode and verify, then the SQL integrity check
    (grugletdb.sql.integrity, as PHP's Integrity::check) must pass; returns the row count."""
    m = json.loads(db.store.get(head))
    if m.get('format') != 4 or 'parent' not in m:
        raise StorageError('Manifest format')
    if m['parent'] is not None:
        check_id(m['parent'])
    # Remote sources are held by the operator's barrier, which would block a reader pin.
    return integrity.check(db, True, head, lease=not isinstance(db.store, S3Store))['visible_keys']


def _security(src, dest):
    if src.identity_domain() != 'plain-sha256' and dest.identity_domain() == 'plain-sha256':
        raise StorageError('Encrypted source requires encrypted destination')


def _chain(db, head):
    ids, seen = [], set()
    while head is not None:
        if head in seen or len(ids) >= MAX_MANIFESTS:
            raise StorageError('History cycle or scan limit')
        seen.add(head)
        ids.append(head)
        head = db.read_manifest(head)['parent']
    return ids


def _pins(pins, mapping):
    if len(pins) > 128:
        raise StorageError('Checkpoint limit')
    out = {}
    for name, pin in pins.items():
        if (not isinstance(name, str) or not name.startswith('cp:') or not isinstance(pin, dict) or len(pin) != 2
                or not isinstance(pin.get('manifest_id'), str) or not isinstance(pin.get('created_us'), int)
                or isinstance(pin.get('created_us'), bool) or pin['created_us'] <= 0):
            raise StorageError('Invalid checkpoint')
        _check_name(name[3:])
        if pin['manifest_id'] not in mapping:
            raise StorageError('Checkpoint outside retained history')
        out[name] = dict(pin, manifest_id=mapping[pin['manifest_id']])
    return out


def _remap(src, dst, newest_first, truncated, emit):
    """Copy block payloads unchanged, rewrite only typed references in descriptors and manifests."""
    blocks, descriptors, mapping = {}, {}, {}
    parent, nbytes = None, 0

    def rewrite_run(run):
        nonlocal nbytes
        for b in run['blocks']:
            old = b['id']
            if old not in blocks:
                raw = src.store.get(old)
                blocks[old] = emit(raw)
                nbytes += len(raw)
            b['id'] = blocks[old]
        return run

    def rewrite_ref(old):
        if old not in descriptors:
            raw = json.loads(src.store.get(old))
            raw['run'] = rewrite_run(raw['run'])
            descriptors[old] = emit(encode_bytes(raw))
        return descriptors[old]

    for old in reversed(newest_first):
        verify_snapshot(src, old)
        m = json.loads(src.store.get(old))
        if m.get('format') != 4:
            raise StorageError('Unsupported manifest')
        m['state']['run_refs'] = [rewrite_ref(r) for r in m['state']['run_refs']]
        m['parent'] = parent
        m.pop('history_truncated', None)
        if parent is None and truncated:
            m['history_truncated'] = True
        new = emit(encode_bytes(m))
        verify_snapshot(dst, new)
        a, b = src.engine.rows(src.state(old)), dst.engine.rows(dst.state(new))
        sentinel = object()
        while True:
            x, y = next(a, sentinel), next(b, sentinel)
            if x is sentinel and y is sentinel:
                break
            if x is sentinel or y is sentinel:
                raise StorageError('Snapshot row count mismatch')
            if x != y:
                raise StorageError('Logical snapshot mismatch')
        mapping[old] = new
        parent = new
    return {'head': parent, 'map': mapping, 'blocks': len(blocks), 'descriptors': len(descriptors),
            'block_bytes': nbytes}


def _emit(dest, raw):
    oid = dest.put(raw)
    if dest.get(oid) != raw:
        raise StorageError('Copied object mismatch')
    return oid


class PortableBackup:
    def __init__(self, archive):
        self.archive = archive  # a LocalStore (plain or encrypted)

    def capture(self, db, epoch, token, retain=None):
        """Source barrier is operator-owned and is never released here."""
        s = db.store
        if not isinstance(s, S3Store):
            raise StorageError('Requires v8/v9 binary source')
        _security(s, self.archive)
        if retain is not None and (retain < 1 or retain > MAX_MANIFESTS):
            raise StorageError('Invalid retention count')
        lease = self.archive.protect()
        try:
            if self.archive.head() is not None:
                raise Conflict('Archive already published')
            c = s.recoverable_gc_control(epoch, token)
            if c['gc_intent'] is not None or c['head'] is None:
                raise StorageError('Source must be nonempty and have no active GC intent')
            all_ids = _chain(db, c['head'])
            n = len(all_ids) if retain is None else min(retain, len(all_ids))
            for pin in c['pins'].values():
                if pin['manifest_id'] not in all_ids:
                    raise StorageError('Checkpoint outside history')
                n = max(n, all_ids.index(pin['manifest_id']) + 1)
            keep = all_ids[:n]
            root = json.loads(s.get(keep[-1]))
            truncated = n < len(all_ids) or 'history_truncated' in root
            dst = _db(self.archive)
            copy = _remap(db, dst, keep, truncated, lambda raw: _emit(self.archive, raw))
            catalog = {'format': 'grugletdb-portable-archive-v1', 'source_protocol': 9, 'source_head': c['head'],
                       'head': copy['head'], 'snapshots': copy['map'], 'pins': _pins(c['pins'], copy['map']),
                       'history_truncated': truncated, 'omitted': len(all_ids) - n}
            cid = _emit(self.archive, encode_bytes(catalog))
            self._validate(cid)
            s.recoverable_gc_control(epoch, token, c['revision'])
            if not self.archive.compare_and_swap(None, cid):
                raise Conflict('Archive publication raced')
            return {'catalog': cid, 'snapshots': len(keep), 'source_barrier_retained': True, **copy}
        finally:
            lease.release()

    def _validate(self, cid):
        c = json.loads(self.archive.get(cid))
        if (c.get('format') != 'grugletdb-portable-archive-v1' or c.get('source_protocol') not in (8, 9)
                or not isinstance(c.get('head'), str) or not isinstance(c.get('source_head'), str)
                or not isinstance(c.get('snapshots'), (dict, list)) or not c['snapshots']
                or not isinstance(c.get('pins'), (dict, list)) or not isinstance(c.get('history_truncated'), bool)
                or not isinstance(c.get('omitted'), int) or isinstance(c['omitted'], bool) or c['omitted'] < 0):
            raise StorageError('Invalid portable archive catalog')
        c['pins'] = c['pins'] or {}
        for old, new in c['snapshots'].items():
            check_id(old)
            check_id(new)
        db = _db(self.archive)
        ids = _chain(db, c['head'])
        if (ids[::-1] != list(c['snapshots'].values()) or c['snapshots'].get(c['source_head']) != c['head']
                or len(set(ids)) != len(ids)):
            raise StorageError('Archive lineage mismatch')
        root = json.loads(self.archive.get(ids[-1]))
        if ('history_truncated' in root) != c['history_truncated']:
            raise StorageError('Archive boundary mismatch')
        _pins(c['pins'], {i: i for i in ids})
        for snap in ids:
            verify_snapshot(db, snap)
        return c

    def verify(self):
        lease = self.archive.protect()
        try:
            head = self.archive.head()
            if head is None:
                raise StorageError('Empty archive')
            return self._validate(head)
        finally:
            lease.release()

    def restore(self, dest, approved_catalog, externally_isolated):
        """New prefix only; the caller excludes every other client until independent verification and cutover."""
        if not externally_isolated:
            raise StorageError('Requires isolated v8/v9 destination')
        _security(self.archive, dest)
        lease = self.archive.protect()
        try:
            if self.archive.head() != approved_catalog:
                raise Conflict('Archive approval mismatch')
            c = self._validate(approved_catalog)
            d = dest.control()
            if (d['head'] is not None or d['epoch'] != 0 or d['object_generation'] != 1 or d['writers'] or d['readers']
                    or d['owner'] is not None or d['pins'] or d['queue'] or d['receipts'] or d['gc_intent'] is not None):
                raise Conflict('Restore requires unused destination')
            with dest.writer():
                src, dst = _db(self.archive), _db(dest)
                copy = _remap(src, dst, list(c['snapshots'].values())[::-1], c['history_truncated'],
                              lambda raw: _emit(dest, raw))
                pins = _pins(c['pins'], copy['map'])
                dest.publish_portable_replica(copy['head'], pins)
            return {'catalog': approved_catalog, 'source_to_destination': {k: copy['map'][v] for k, v in c['snapshots'].items()},
                    'pins': pins, 'cutover_performed': False, **copy}
        finally:
            lease.release()

    def reconcile(self, dest, approved_catalog):
        """Read-only after an uncertain restore; never retries or clears writer registration."""
        _security(self.archive, dest)
        lease = self.archive.protect()
        try:
            if self.archive.head() != approved_catalog:
                raise Conflict('Archive approval mismatch')
            c = self._validate(approved_catalog)
            d = dest.control()
            if d['head'] is None:
                return {'status': 'not_observed', 'retry_authorized': False}
            if d['object_generation'] != 1 or d['epoch'] != 0 or d['gc_intent'] is not None:
                raise Conflict('Destination changed after restore')
            src, dst = _db(self.archive), _db(dest)

            def replica(raw):
                oid = dest.initial_replica_id(raw)
                if dest.get(oid) != raw:
                    raise StorageError('Replica mismatch')
                return oid

            copy = _remap(src, dst, list(c['snapshots'].values())[::-1], c['history_truncated'], replica)
            if (d['head'] != copy['head'] or d['pins'] != _pins(c['pins'], copy['map'])
                    or dest.control()['revision'] != d['revision']):
                raise Conflict('Replica publication mismatch or control changed')
            return {'status': 'published_verified', 'retry_authorized': False, 'head': copy['head'],
                    'writer_registrations': len(d['writers']), 'cutover_performed': False}
        finally:
            lease.release()


class RecoveryWitness:
    """Offline disaster-recovery evidence: no write and no online anti-rollback primitive."""

    @staticmethod
    def _store(db, quiesced):
        if not quiesced:
            raise StorageError('External exclusion of ALL clients and in-flight requests required')
        s = db.store
        if not isinstance(s, S3Store):
            raise StorageError('Requires a single v6-v9 binary S3 backend')
        s.gc_scope()
        return s

    @staticmethod
    def _idle(c):
        if (c['head'] is None or c['owner'] is not None or c['gc_barrier'] is not None or c['gc_intent'] is not None
                or c['writers'] or c['readers'] or c['queue'] or c['receipts']):
            raise Conflict('Witness requires nonempty fully drained control')

    @staticmethod
    def _summary(s, c):
        return {'format': 'grugletdb-recovery-witness-v1', 'scope': s.gc_scope(), 'control_format': c['format'],
                'control_sha256': hashlib.sha256(encode_bytes(c)).hexdigest(), 'head': c['head'],
                'epoch': c['epoch'], 'object_generation': c['object_generation'], 'checkpoints': len(c['pins'])}

    @classmethod
    def _inspect(cls, db, s, c, limit):
        if limit < 1 or limit > MAX_MANIFESTS:
            raise StorageError('Invalid witness history limit')
        seen = set()
        for root in [c['head']] + [p['manifest_id'] for p in c['pins'].values()]:
            path, mid = set(), root
            while mid is not None:
                if mid in path:
                    raise StorageError('Witness history cycle')
                if mid in seen:
                    break
                if len(seen) >= limit:
                    raise StorageError('Witness history limit exceeded')
                path.add(mid)
                parent = db.read_manifest(mid)['parent']
                verify_snapshot(db, mid)
                seen.add(mid)
                mid = parent
        if s.control() != c:
            raise Conflict('Control changed during witness inspection')
        return {**cls._summary(s, c), 'manifests': len(seen)}

    @classmethod
    def capture(cls, db, externally_quiesced, limit=MAX_MANIFESTS):
        s = cls._store(db, externally_quiesced)
        c = s.control()
        cls._idle(c)
        return cls._inspect(db, s, c, limit)

    @classmethod
    def verify(cls, db, witness, approved_digest, externally_quiesced, limit=MAX_MANIFESTS):
        check_id(approved_digest)
        if not hmac.compare_digest(approved_digest, hashlib.sha256(encode_bytes(witness)).hexdigest()):
            raise StorageError('Witness approval mismatch')
        if (len(witness) != 9 or witness.get('format') != 'grugletdb-recovery-witness-v1'
                or not isinstance(witness.get('manifests'), int) or isinstance(witness['manifests'], bool)
                or witness['manifests'] < 1 or witness['manifests'] > MAX_MANIFESTS):
            raise StorageError('Invalid recovery witness')
        s = cls._store(db, externally_quiesced)
        c = s.control()
        cls._idle(c)
        if {**cls._summary(s, c), 'manifests': witness['manifests']} != witness:
            raise Conflict('Frozen control differs from approved witness; investigate rollback or other changes')
        if cls._inspect(db, s, c, limit) != witness:
            raise Conflict('Frozen history differs from approved witness')
        return {'status': 'exact_frozen_state_verified', 'manifests': witness['manifests'], 'retry_authorized': False,
                'cutover_authorized': False, 'external_exclusion_verified': False,
                'online_rollback_protection': False}
