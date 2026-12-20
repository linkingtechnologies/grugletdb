# SPDX-License-Identifier: LGPL-3.0-only
"""Operational reports of a local store (port of src/Operations.php and LocalStore::forInspection).

inspect/transaction_status return the same dictionaries as PHP, key for key; only `elapsed_ms` and the filesystem
figures of an inventory depend on the machine. The inspection store never creates, repairs or writes a file.
"""
import os
import re
import shutil
import stat
import time
from pathlib import Path

from ..sql import integrity
from .phpcompat import json_decode
from .writer import (BinaryLsm, Database, FileLock, LocalStore, StorageBusy, StorageError, check_id)

SCHEMA = 1
_TXID = re.compile(r'\A[0-9a-f]{32}\Z')
_OBJECT = re.compile(r'\A[0-9a-f]{64}\Z')
_REQUEST = re.compile(r'\Arequest-[0-9a-f]{32}\Z')
_RESULT = re.compile(r'\Aresult-[0-9a-f]{32}\Z')


class InvalidArguments(ValueError):
    """PHP InvalidArgumentException."""


def decode(raw):
    """Codec::decode: a JSON object or list, else StorageError."""
    try:
        v = json_decode(raw)
    except ValueError as e:
        raise StorageError('Invalid JSON object') from e
    if not isinstance(v, (dict, list)):
        raise StorageError('Expected JSON array or object')
    return v


def _local_type(path, directory=False):
    try:
        mode = os.lstat(path).st_mode
    except OSError:
        return
    if (not stat.S_ISDIR(mode)) if directory else (not stat.S_ISREG(mode)):
        raise StorageError('Unexpected local file type')


class _ExistingLock(FileLock):
    """Non-blocking lock on a lock file that must already exist: never creates it, never takes it exclusively."""

    def __init__(self, path, exclusive=False):
        super().__init__(path, exclusive, True)

    def acquire(self):
        _local_type(self.path)
        if self.exclusive:
            raise StorageError('Inspection store is read only')
        if not os.path.isfile(self.path):
            raise StorageError('Open lock')
        try:
            return super().acquire()
        except StorageBusy:
            raise
        except OSError as e:
            raise StorageError('Open lock') from e


class NonBlockingStore(LocalStore):
    """LocalStore opened as PHP's `nonBlockingOpen: true`: a busy commit lock raises StorageBusy instead of waiting."""

    def lock(self, exclusive):
        return FileLock(self._p('commit.lock'), exclusive, True)

    def try_protect(self):
        try:
            return FileLock(self._p('maintenance.lock'), False, True).acquire()
        except StorageBusy:
            return None


class InspectionStore(LocalStore):
    """LocalStore::forInspection: existing store only, shared non-blocking locks, no writes."""

    def __init__(self, path, encryption=None):
        self.dir, self.durable, self.encryption = Path(path), False, encryption
        self.max_physical = 67108832 + (0 if encryption is None else 32)
        self._mode = b'GrugletDB-storage-v1\n' + (b'plain-sha256' if encryption is None
                                                  else encryption.domain().encode('ascii')) + b'\n'
        self.defer_dir_sync = False
        self._objects = {}
        self._object_bytes = 0
        self.dir_dirty = False
        _local_type(str(path).rstrip('/\\') or '/', True)
        _local_type(self._p('objects'), True)
        if not os.path.isdir(self.dir) or not os.path.isdir(self._p('objects')):
            raise StorageError('Existing store required')
        with self.lock(False):
            _local_type(self._p('STORAGE_MODE'))
            if not os.path.exists(self._p('STORAGE_MODE')):
                raise StorageError('Existing storage mode required')
            with open(self._p('STORAGE_MODE'), 'rb') as f:
                if f.read(257) != self._mode:
                    raise StorageError('Storage encryption mode or key mismatch')

    def lock(self, exclusive):
        return _ExistingLock(self._p('commit.lock'), exclusive)

    def protect(self):
        return _ExistingLock(self._p('maintenance.lock')).acquire()

    def try_protect(self):
        try:
            return self.protect()
        except StorageBusy:
            return None

    def put(self, data):
        raise StorageError('Inspection store is read only')

    def has_initialization_marker(self):
        _local_type(self._p('INITIALIZED'))
        return os.path.isfile(self._p('INITIALIZED'))

    def operational_inventory(self, limit=100000):
        """Approximate bounded inventory; never reads payloads or reports file names."""
        if limit < 1 or limit > 1000000:
            raise InvalidArguments('Inventory limit')
        out = {'object_files': 0, 'object_bytes': 0, 'queue_requests': 0, 'queue_results': 0, 'entries_examined': 0,
               'complete': True}
        for name in ('objects', 'group'):
            directory = self._p(name)
            _local_type(directory, True)
            if not os.path.isdir(directory):
                if name == 'objects':
                    raise StorageError('Missing objects')
                continue
            with os.scandir(directory) as entries:
                for entry in entries:
                    if out['entries_examined'] >= limit:
                        out['complete'] = False
                        break
                    out['entries_examined'] += 1
                    try:
                        st = os.lstat(entry.path)
                    except OSError:
                        continue
                    if not stat.S_ISREG(st.st_mode):
                        continue
                    if name == 'objects' and _OBJECT.match(entry.name):
                        out['object_files'] += 1
                        out['object_bytes'] += st.st_size
                    elif name == 'group' and _REQUEST.match(entry.name):
                        out['queue_requests'] += 1
                    elif name == 'group' and _RESULT.match(entry.name):
                        out['queue_results'] += 1
                else:
                    continue
                break
        try:
            usage = shutil.disk_usage(str(self.dir))
            out['filesystem_free_bytes'], out['filesystem_total_bytes'] = usage.free, usage.total
        except OSError:
            out['filesystem_free_bytes'] = out['filesystem_total_bytes'] = None
        return out


def for_inspection(path, encryption=None):
    return InspectionStore(path, encryption)


def _database(store):
    return Database(store, BinaryLsm(store, 16384, 262144), compact_threshold=0)


def inspect(store, level='health', limit=100000):
    """Stable redacted report. A successful metadata probe is not a full data or writeability check."""
    if level not in ('health', 'inspect', 'quick', 'verify'):
        raise InvalidArguments('Inspection level')
    if limit < 1 or limit > 1000000:
        raise InvalidArguments('Inventory limit')
    start = time.perf_counter_ns()
    lease = store.try_protect()
    if lease is None:
        raise StorageBusy('Maintenance busy')
    try:
        head = store.head()
        r = {'schema': SCHEMA, 'scope': 'local_store', 'level': level, 'status': 'empty' if head is None else 'ok',
             'initialized': head is not None, 'encrypted': store.identity_domain() != 'plain-sha256',
             'initialization_marker_present': store.has_initialization_marker()}
        if head is not None and not r['initialization_marker_present']:
            r['status'] = 'degraded'
            r['reason'] = 'initialization_marker_missing'
        if head is not None:
            m = decode(store.get(head))
            engine = m.get('engine') if isinstance(m, dict) else None
            if engine != 'lsm-binary':
                raise StorageError('Unsupported manifest engine')
            db = _database(store)
            state = db.read_manifest(head)['state']
            r['engine'] = engine
            r['manifest_format'] = m['format']
            r['runs'] = len(state['runs'])
            if level in ('quick', 'verify'):
                i = integrity.check(db, level == 'verify', head, lease=False)
                # Exclude snapshot IDs, names, raw messages; return explicit counts only.
                r['integrity'] = {k: i[k] for k in ('sql_checked', 'visible_keys', 'tables', 'rows', 'indexes',
                                                    'index_entries', 'unique_guards')}
        if level == 'inspect':
            r['inventory'] = store.operational_inventory(limit)
            r['checkpoint_count'] = len(store.checkpoints())
        r['elapsed_ms'] = (time.perf_counter_ns() - start) / 1e6
        return r
    finally:
        lease.release()


def _tx_ids(v):
    return isinstance(v, str) and _TXID.match(v) is not None


def transaction_status(store, txid, limit=100000):
    """Explicit durable reconciliation, never resubmits; absence is not proof of abort."""
    if not _tx_ids(txid) or limit < 1 or limit > 1000000:
        raise InvalidArguments('Transaction lookup arguments')
    lease = store.try_protect()
    if lease is None:
        raise StorageBusy('Maintenance busy')
    n = 0
    status, reason = 'unknown', 'history_unavailable'
    try:
        try:
            head = store._durable_head()
            seen = set()
            while head is not None and n < limit:
                if head in seen:
                    raise StorageError('Manifest cycle')
                seen.add(head)
                m = decode(store.get(head))
                n += 1
                fmt = m.get('format') if isinstance(m, dict) else None
                if (not isinstance(m, dict) or type(fmt) is not int or fmt not in (1, 2, 3, 4) or 'parent' not in m
                        or not isinstance(m.get('state'), (dict, list))):
                    raise StorageError('Invalid history')
                tx = m.get('tx')
                txs = m.get('txs')
                if txs is None or txs == {}:
                    txs = []
                if (tx is not None and not _tx_ids(tx)) or not isinstance(txs, list):
                    raise StorageError('Invalid transaction metadata')
                if any(not _tx_ids(t) for t in txs):
                    raise StorageError('Invalid transaction metadata')
                parent = m['parent']
                if parent is not None:
                    if not isinstance(parent, str):
                        raise StorageError('Invalid parent')
                    check_id(parent)
                if tx == txid or txid in txs:
                    status, reason = 'committed', 'durable_history_match'
                    break
                head = parent
            if status != 'committed':
                if head is None:
                    status, reason = 'not_found', 'not_in_available_history'
                else:
                    reason = 'scan_limit'
        except StorageBusy:
            raise
        except StorageError:
            status, reason = 'unknown', 'history_or_barrier_unavailable'
        return {'schema': SCHEMA, 'scope': 'local_store', 'status': status, 'reason': reason,
                'manifests_examined': n, 'safe_to_retry': False}
    finally:
        lease.release()
