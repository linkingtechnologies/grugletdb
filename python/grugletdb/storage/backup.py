# SPDX-License-Identifier: LGPL-3.0-only
"""Archives of local stores (port of src/Backup.php BackupRepository).

An archive is a local store whose HEAD is a catalog (`grugletdb-archive-v1`) listing snapshots, never a live database
manifest. Archives are interchangeable with PHP's: either runtime restores, verifies, retains and collects the other's.
"""
import time

from .canonical_json import encode_bytes
from .operations import InvalidArguments, decode
from .writer import BinaryLsm, Conflict, Database, StorageError, check_id


def _database(store):
    return Database(store, BinaryLsm(store, 16384, 262144), compact_threshold=0)


def _objects(state):
    """ManifestMetadata::objects: the blocks of every run, then the run descriptor."""
    for run in state['runs']:
        last = None
        for block in run['blocks']:
            if block['id'] != last:
                yield block['id']
            last = block['id']
        if '_ref' in run:
            yield run['_ref']


def _manifest(store, oid):
    try:
        m = _database(store).read_manifest(oid)
    except (ValueError, KeyError, TypeError, AttributeError) as e:
        raise StorageError('Invalid binary manifest') from e
    if 'history_truncated' in m and (m['history_truncated'] is not True or m['parent'] is not None):
        raise StorageError('Invalid history boundary')
    if not isinstance(m['state'].get('runs'), list):
        raise StorageError('Invalid binary manifest')
    if m['parent'] is not None:
        check_id(m['parent'])
    t = m.get('time_us')
    if t is not None and (type(t) is not int or t <= 0):
        raise StorageError('Invalid manifest time')
    return m


def _elapsed(start):
    return (time.perf_counter_ns() - start) / 1e6


def _plus(left, right):
    """PHP array union: keys of the left operand win."""
    out = dict(left)
    for k, v in right.items():
        out.setdefault(k, v)
    return out


def backup_database(db, dest, snapshot=None):
    """Database::backup for local stores: copy one snapshot into an empty destination store and publish it."""
    if db.store.identity_domain() != dest.identity_domain():
        raise StorageError('Backup encryption domain mismatch; explicit migration required')
    lease = db.store.protect()
    dest_lease = None
    try:
        dest_lease = dest.protect()
        if dest.head() is not None:
            raise StorageError('Backup destination must be empty')
        if snapshot is None:
            snapshot = db.store.head()
        if snapshot is None:
            return None
        for oid in _objects(db.read_manifest(snapshot)['state']):
            if dest.put(db.store.get(oid)) != oid:
                raise StorageError('Backup checksum')
        if dest.put(db.store.get(snapshot)) != snapshot:
            raise StorageError('Backup manifest checksum')
        if not dest.compare_and_swap(None, snapshot):
            raise Conflict('Destination changed')
        return snapshot
    finally:
        if dest_lease is not None:
            dest_lease.release()
        lease.release()


class BackupRepository:
    def __init__(self, archive):
        self.archive = archive  # a LocalStore

    def _domain(self, db):
        try:
            from .s3 import S3Store
        except ImportError:
            S3Store = ()
        if S3Store and isinstance(db.store, S3Store):
            raise StorageError('v8 archive remapping not supported')
        if db.store.identity_domain() != self.archive.identity_domain():
            raise StorageError('Backup encryption domain mismatch')
        if not isinstance(db.engine, BinaryLsm):
            raise StorageError('Backup requires binary engine and coordinated store')
        if not hasattr(db.store, 'protect'):
            raise StorageError('Source must support maintenance protection')

    def _catalog(self, head):
        if head is None:
            return {'format': 'grugletdb-archive-v1', 'entries': []}
        c = decode(self.archive.get(head))
        if (not isinstance(c, dict) or c.get('format') != 'grugletdb-archive-v1'
                or not isinstance(c.get('entries'), list) or not c['entries']):
            raise StorageError('Not a backup repository')
        seen = set()
        last = last_time = None
        for entry in c['entries']:
            if (not isinstance(entry, dict) or not isinstance(entry.get('snapshot'), str) or 'time_us' not in entry
                    or 'parent' not in entry):
                raise StorageError('Invalid backup entry')
            oid = check_id(entry['snapshot'])
            if entry['parent'] is not None:
                if not isinstance(entry['parent'], str):
                    raise StorageError('Invalid object id')
                check_id(entry['parent'])
            if oid in seen or (last is not None and entry['parent'] != last):
                raise StorageError('Archive history discontinuity')
            t = entry['time_us']
            if t is not None and (type(t) is not int or t <= 0 or (last_time is not None and t <= last_time)):
                raise StorageError('Archive time order')
            if t is None and last_time is not None:
                raise StorageError('Missing timestamp in timed history')
            seen.add(oid)
            last, last_time = oid, t
        return c

    def entries(self):
        lease = self.archive.protect()
        try:
            return self._catalog(self.archive.head())['entries']
        finally:
            lease.release()

    def capture(self, source, incremental=False):
        """Full starts a fresh archive at one consistent snapshot; incremental follows every parent since its last
        capture."""
        self._domain(source)
        start = time.perf_counter_ns()
        source_lease = source.store.protect()
        dest_lease = None
        try:
            dest_lease = self.archive.protect()
            old = self.archive.head()
            catalog = self._catalog(old)
            entries = catalog['entries']
            if incremental != (old is not None):
                raise StorageError('Full backup required first' if incremental else 'Full requires empty archive')
            base = entries[-1]['snapshot'] if entries else None
            head = source.store.head()
            if head is None:
                raise StorageError('Empty database')
            cursor, new, seen = head, [], set()
            while cursor != base:
                if cursor is None or cursor in seen:
                    raise StorageError('Incremental history gap or divergent source')
                seen.add(cursor)
                m = _manifest(source.store, cursor)
                new.append({'snapshot': cursor, 'parent': m['parent'], 'time_us': m.get('time_us')})
                if not incremental:
                    break
                cursor = m['parent']
            if not new:
                return {'snapshot': head, 'new_snapshots': 0, 'copied_objects': 0, 'reused_objects': 0,
                        'copied_payload_bytes': 0, 'elapsed_ms': _elapsed(start)}
            counts = {'copied': 0, 'reused': 0, 'bytes': 0}
            visited = set()

            def copy(oid):
                if oid in visited:
                    return
                visited.add(oid)
                data = source.store.get(oid)
                if self.archive.has_verified_object(oid):
                    counts['reused'] += 1
                    return
                if self.archive.put(data) != oid:
                    raise StorageError('Backup identity mismatch')
                counts['copied'] += 1
                counts['bytes'] += len(data)

            for entry in reversed(new):
                oid = entry['snapshot']
                for obj in _objects(_manifest(source.store, oid)['state']):
                    copy(obj)
                copy(oid)
                entries.append(entry)
            catalog['entries'] = entries
            catalog['captured_us'] = source.clock.now_micros()
            nxt = self.archive.put(encode_bytes(catalog))
            self._catalog(nxt)  # validate ordering before publication
            if not self.archive.compare_and_swap(old, nxt):
                raise Conflict('Archive catalog changed')
            return {'snapshot': head, 'new_snapshots': len(new), 'copied_objects': counts['copied'],
                    'reused_objects': counts['reused'], 'copied_payload_bytes': counts['bytes'],
                    'elapsed_ms': _elapsed(start)}
        finally:
            if dest_lease is not None:
                dest_lease.release()
            source_lease.release()

    @staticmethod
    def _selected(entries, snapshot, time_us):
        if not entries:
            raise StorageError('Empty archive')
        if snapshot is not None and time_us is not None:
            raise InvalidArguments('Choose snapshot or time')
        if snapshot is not None:
            for e in entries:
                if e['snapshot'] == snapshot:
                    return e
            raise StorageError('Snapshot not retained')
        if time_us is None:
            return entries[-1]
        last = entries[-1]['time_us']
        if last is None or time_us > last:
            raise StorageError('Time outside archived coverage')
        best = None
        for e in entries:
            if e['time_us'] is None:
                continue
            if e['time_us'] > time_us:
                break
            best = e
        if best is None:
            raise StorageError('Time outside archived coverage')
        return best

    def _verify_entries(self, entries):
        ids, nbytes = set(), 0
        for e in entries:
            oid = e['snapshot']
            m = _manifest(self.archive, oid)
            if m['parent'] != e['parent'] or m.get('time_us') != e['time_us']:
                raise StorageError('Catalog manifest mismatch')
            for block in _objects(m['state']):
                if block not in ids:
                    nbytes += len(self.archive.get(block))
                    ids.add(block)
            if oid not in ids:
                nbytes += len(self.archive.get(oid))
                ids.add(oid)
        return {'snapshots': len(entries), 'objects': len(ids), 'payload_bytes': nbytes}

    def verify(self):
        lease = self.archive.protect()
        try:
            entries = self._catalog(self.archive.head())['entries']
            if not entries:
                raise StorageError('Empty archive')
            return self._verify_entries(entries)
        finally:
            lease.release()

    def restore(self, destination, snapshot=None, time_us=None):
        if destination.identity_domain() != self.archive.identity_domain():
            raise StorageError('Restore encryption domain mismatch')
        start = time.perf_counter_ns()
        lease = self.archive.protect()
        try:
            entry = self._selected(self._catalog(self.archive.head())['entries'], snapshot, time_us)
            verified = self._verify_entries([entry])
            decode(self.archive.get(entry['snapshot']))
            backup_database(_database(self.archive), destination, entry['snapshot'])
            return _plus(_plus(entry, verified), {'elapsed_ms': _elapsed(start)})
        finally:
            lease.release()

    def retain(self, count):
        """Keep a contiguous suffix. Garbage collection is a separate, conservative operation."""
        if count < 1:
            raise InvalidArguments('Retention must keep at least one snapshot')
        lease = self.archive.protect()
        try:
            old = self.archive.head()
            c = self._catalog(old)
            if not c['entries']:
                raise StorageError('Empty archive')
            removed = max(0, len(c['entries']) - count)
            if not removed:
                return 0
            c['entries'] = c['entries'][-count:]
            oid = self.archive.put(encode_bytes(c))
            if not self.archive.compare_and_swap(old, oid):
                raise Conflict('Archive catalog changed')
            return removed
        finally:
            lease.release()

    def collect(self):
        def mark(head, ids):
            if head is None:
                raise StorageError('Empty archive')
            entries = self._catalog(head)['entries']
            self._verify_entries(entries)
            live = {head: True}
            for e in entries:
                live[e['snapshot']] = True
                for block in _objects(_manifest(self.archive, e['snapshot'])['state']):
                    live[block] = True
            return live

        return self.archive.collect(mark)
