#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Python key/value writer for plaintext local GrugletDB stores (manifest v4, engine lsm-binary).

A faithful port of the PHP reference (src/BinaryEngine.php build/compact, src/Storage.php LocalStore,
src/Database.php manifest/compact, src/Transaction.php commit), written from docs/STORAGE_FORMAT.md
("Write protocol (local store)"). Given the same operations and a DeterministicClock it produces the
same bytes as PHP (checked by spec/conformance/cross_write.py).

Local group commit (src/GroupCommit.php) is in groupcommit.py; S3 is in s3.py.
Keys and values are bytes; None as a value is a deletion.
"""
import base64
import collections
import contextlib
import hashlib
import heapq
import json
import os
import re
import secrets
import struct
import sys
import time
from pathlib import Path

from . import instant  # noqa: E402
from . import reader  # noqa: E402  (block decoding only)
from .canonical_json import encode_bytes  # noqa: E402
from .encryption import EncryptionError  # noqa: E402

MAX_OBJECT_BYTES = 67108832
MAX_QUEUE_REQUEST = 2097152
OBJECT_CACHE_BYTES = 4194304
ID = re.compile(r'\A[0-9a-f]{64}\Z')
WINDOWS = os.name == 'nt'
STORAGE_MODE = b'GrugletDB-storage-v1\nplain-sha256\n'
INITIALIZED = b'GrugletDB-initialized-v1\n'


class StorageError(Exception):
    pass


class StorageBusy(StorageError):
    pass


class UnknownCommit(StorageError):
    transaction_id = None


class Conflict(Exception):
    pass


def check_id(v):
    if not isinstance(v, str) or not ID.match(v):
        raise StorageError('Invalid object identifier')
    return v


def object_id(data):
    return hashlib.sha256(data).hexdigest()


# ---------------------------------------------------------------- clocks

class SystemClock:
    def now_micros(self):
        return int(time.time() * 1000000)

    def random_bytes(self, n):
        return secrets.token_bytes(n)

    def random_int(self, lo, hi):
        return lo + secrets.randbelow(hi - lo + 1)

    def sleep_micros(self, us):
        time.sleep(us / 1e6)


class DeterministicClock:
    """Same sequences as PHP DeterministicClock."""

    def __init__(self, start_micros=1700000000000000, step_micros=1000):
        self.start, self.step, self.counter, self.slept = start_micros, step_micros, 0, 0

    def now_micros(self):
        now = self.start
        self.start += self.step
        return now

    def random_bytes(self, n):
        out = b''
        while len(out) < n:
            out += hashlib.sha256(('clock-bytes:%d' % self.counter).encode()).digest()
            self.counter += 1
        return out[:n]

    def random_int(self, lo, hi):
        value = int.from_bytes(hashlib.sha256(('clock-int:%d' % self.counter).encode()).digest()[:4], 'big')
        self.counter += 1
        return lo + value % (hi - lo + 1)

    def sleep_micros(self, us):
        self.slept += us


# ---------------------------------------------------------------- file locks (flock on POSIX, LockFileEx on Windows)

if WINDOWS:
    import ctypes
    import msvcrt
    from ctypes import wintypes

    class _Overlapped(ctypes.Structure):
        _fields_ = [('Internal', ctypes.c_size_t), ('InternalHigh', ctypes.c_size_t), ('Offset', wintypes.DWORD),
                    ('OffsetHigh', wintypes.DWORD), ('hEvent', wintypes.HANDLE)]

    _k32 = ctypes.WinDLL('kernel32', use_last_error=True)
    _k32.LockFileEx.argtypes = [wintypes.HANDLE, wintypes.DWORD, wintypes.DWORD, wintypes.DWORD, wintypes.DWORD,
                                ctypes.POINTER(_Overlapped)]
    _k32.UnlockFileEx.argtypes = [wintypes.HANDLE, wintypes.DWORD, wintypes.DWORD, wintypes.DWORD,
                                  ctypes.POINTER(_Overlapped)]
    ERROR_LOCK_VIOLATION = 33
else:
    import fcntl


class FileLock:
    """Advisory lock on a file, compatible with PHP flock() on the same platform (Windows: one byte at offset 0)."""

    def __init__(self, path, exclusive, nonblocking=False):
        self.path, self.exclusive, self.nonblocking = str(path), exclusive, nonblocking
        self.fd = None

    def acquire(self):
        fd = os.open(self.path, os.O_RDWR | os.O_CREAT | getattr(os, 'O_BINARY', 0), 0o666)
        try:
            if WINDOWS:
                handle = msvcrt.get_osfhandle(fd)
                flags = (2 if self.exclusive else 0) | (1 if self.nonblocking else 0)
                if not _k32.LockFileEx(handle, flags, 0, 1, 0, ctypes.byref(_Overlapped())):
                    if ctypes.get_last_error() == ERROR_LOCK_VIOLATION and self.nonblocking:
                        raise StorageBusy('lock busy')
                    raise StorageError('Acquire lock')
            else:
                op = (fcntl.LOCK_EX if self.exclusive else fcntl.LOCK_SH) | (fcntl.LOCK_NB if self.nonblocking else 0)
                try:
                    fcntl.flock(fd, op)
                except BlockingIOError:
                    raise StorageBusy('lock busy')
        except BaseException:
            os.close(fd)
            raise
        self.fd = fd
        return self

    def release(self):
        if self.fd is None:
            return
        try:
            if WINDOWS:
                _k32.UnlockFileEx(msvcrt.get_osfhandle(self.fd), 0, 1, 0, ctypes.byref(_Overlapped()))
            else:
                fcntl.flock(self.fd, fcntl.LOCK_UN)
        finally:
            os.close(self.fd)
            self.fd = None

    def __enter__(self):
        return self.acquire()

    def __exit__(self, *exc):
        self.release()


# ---------------------------------------------------------------- local store

class LocalStore:
    def __init__(self, path, durable=True, encryption=None, compaction_byte_budget=8388608):
        if compaction_byte_budget < 0:
            raise ValueError('compactionByteBudget')
        self.compaction_byte_budget = compaction_byte_budget
        self.dir = Path(path)
        self.durable = durable
        self.encryption = encryption
        self.max_physical = MAX_OBJECT_BYTES + (0 if encryption is None else 32)
        self._mode = b'GrugletDB-storage-v1\n' + (b'plain-sha256' if encryption is None
                                                  else encryption.domain().encode('ascii')) + b'\n'
        self.defer_dir_sync = False
        self._objects = {}
        self._object_bytes = 0
        self.dir_dirty = False
        self.dir.mkdir(mode=0o700, parents=True, exist_ok=True)
        (self.dir / 'objects').mkdir(mode=0o700, exist_ok=True)
        if self.durable:
            self._sync_dir(self.dir)
        self._check_mode()

    # -- helpers
    def stored_run_bytes(self, runs):
        """Physical bytes of each run's distinct block objects (PHP LocalStore::storedRunBytes)."""
        sizes, result = {}, []
        for run in runs:
            seen, total = set(), 0
            for b in run['blocks']:
                oid = check_id(b['id'])
                if oid in seen:
                    continue
                seen.add(oid)
                if oid not in sizes:
                    try:
                        n = os.path.getsize(self.dir / 'objects' / oid)
                    except OSError:
                        n = -1
                    if n < 1 or n > self.max_physical:
                        raise StorageError('Invalid compaction object size')
                    sizes[oid] = n
                total += sizes[oid]
            result.append(total)
        return result

    def object_id(self, data):
        return object_id(data) if self.encryption is None else self.encryption.object_id(data)

    def identity_domain(self):
        return 'plain-sha256' if self.encryption is None else self.encryption.domain()

    def _seal(self, purpose, data):
        if self.encryption is None:
            return data
        try:
            return self.encryption.seal(purpose, data)
        except EncryptionError as e:
            raise StorageError(str(e))

    def _unseal(self, purpose, data):
        if self.encryption is None:
            return data
        try:
            return self.encryption.open(purpose, data)
        except EncryptionError as e:
            raise StorageError(str(e))

    def _p(self, name):
        return str(self.dir / name)

    def _sync_dir(self, path):
        if WINDOWS or not self.durable:
            return  # Windows cannot fsync a directory
        fd = os.open(str(path), os.O_RDONLY)
        try:
            os.fsync(fd)
        finally:
            os.close(fd)

    def _write_temp(self, directory, data):
        path = os.path.join(str(directory), '.tmp-' + secrets.token_hex(16))
        fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | getattr(os, 'O_BINARY', 0), 0o666)
        try:
            view = memoryview(data)
            while view:
                n = os.write(fd, view)
                if n <= 0:
                    raise StorageError('Short write')
                view = view[n:]
            if self.durable:
                os.fsync(fd)
        except BaseException:
            os.close(fd)
            with contextlib.suppress(OSError):
                os.unlink(path)
            raise
        os.close(fd)
        return path

    @staticmethod
    def _replace(tmp, path):
        # Windows refuses to replace a file another program holds open: retry for about two seconds.
        pause = 0.001
        while True:
            try:
                os.replace(tmp, path)
                return True
            except OSError:
                if not WINDOWS or pause > 1.024:
                    return False
                time.sleep(pause)
                pause *= 2

    @staticmethod
    def _abandon(tmp, error):
        with contextlib.suppress(OSError):
            os.unlink(tmp)
        return error

    def lock(self, exclusive):
        return FileLock(self._p('commit.lock'), exclusive)

    # Local group commit (groupcommit.py); a failpoint is a test hook called with the stage name.
    failpoint = None
    fast_local_group = True
    adaptive_local_group = True

    def group_publish(self, request, plan):
        """Commit a batch request through the PHP-compatible local group queue; returns the new HEAD."""
        from . import groupcommit
        return groupcommit.publish(self, request, plan)

    def writer(self):
        """Scope around uploads and publication; remote stores register a writer here."""
        return contextlib.nullcontext()

    def protect(self):
        """Shared maintenance lease: keeps garbage collection from deleting objects in use."""
        return FileLock(self._p('maintenance.lock'), False).acquire()

    # -- mode and initialization marker
    def _check_mode(self):
        marker, mode = os.path.isfile(self._p('INITIALIZED')), self._p('STORAGE_MODE')
        if marker and os.path.isfile(mode):
            with self.lock(False):
                if Path(mode).read_bytes()[:257] != self._mode:
                    raise StorageError('Storage encryption mode or key mismatch')
                self._read_head()
                return
        with self.lock(True):
            if os.path.exists(mode):
                if Path(mode).read_bytes()[:257] != self._mode:
                    raise StorageError('Storage encryption mode or key mismatch')
                if self._read_head() is not None:
                    self._mark_initialized()
                return
            if self.encryption is not None:
                if (os.path.exists(self._p('HEAD')) or any(os.scandir(self.dir / 'objects'))
                        or os.path.isdir(self._p('group'))):
                    raise StorageError('Encryption requires a new empty database directory')
            elif self._read_head() is not None:
                self._mark_initialized()
            tmp = self._write_temp(self.dir, self._mode)
            if not self._replace(tmp, mode):
                raise self._abandon(tmp, StorageError('Publish storage mode'))
            self._sync_dir(self.dir)

    def _mark_initialized(self):
        path = self._p('INITIALIZED')
        if os.path.isfile(path):
            return
        tmp = self._write_temp(self.dir, INITIALIZED)
        if not self._replace(tmp, path):
            raise self._abandon(tmp, StorageError('Publish initialization marker'))
        self._sync_dir(self.dir)

    # -- objects
    def get(self, oid):
        check_id(oid)
        data = self._objects.pop(oid, None)
        if data is not None:
            self._objects[oid] = data
            return data
        path = self._p('objects/' + oid)
        try:
            with open(path, 'rb') as f:
                data = f.read(MAX_OBJECT_BYTES + 33)
        except FileNotFoundError:
            raise StorageError('Missing object: ' + oid)
        if len(data) > self.max_physical:
            raise StorageError('Local object size limit')
        data = self._unseal('object:' + oid, data)
        if len(data) > MAX_OBJECT_BYTES:
            raise StorageError('Local object size limit')
        if self.object_id(data) != oid:
            raise StorageError('Object identity mismatch')
        self._remember(oid, data)
        return data

    def _remember(self, oid, data):
        # Objects are immutable and content-addressed: an identity-checked copy stays valid.
        if len(data) <= OBJECT_CACHE_BYTES and oid not in self._objects:
            self._object_bytes += len(data)
            self._objects[oid] = data
            while self._object_bytes > OBJECT_CACHE_BYTES or len(self._objects) > 1024:
                self._object_bytes -= len(self._objects.pop(next(iter(self._objects))))

    def _object_barrier(self):
        if self.defer_dir_sync:
            self.dir_dirty = True
        else:
            self._sync_dir(self.dir / 'objects')

    def _finish_batch(self):
        if self.dir_dirty:
            self._sync_dir(self.dir / 'objects')
        self.dir_dirty = False
        self.defer_dir_sync = False

    def put(self, data):
        data = bytes(data)
        if len(data) > MAX_OBJECT_BYTES:
            raise StorageError('Local object size limit')
        oid = self.object_id(data)
        path = self._p('objects/' + oid)
        if os.path.isfile(path):
            self.get(oid)
            self._object_barrier()
            return oid
        sealed = self._seal('object:' + oid, data)
        if len(sealed) > MAX_OBJECT_BYTES + 32:
            raise StorageError('Local physical object size limit')
        tmp = self._write_temp(self.dir / 'objects', sealed)
        if not self._replace(tmp, path):
            raise self._abandon(tmp, StorageError('Publish immutable object'))
        self._remember(oid, data)
        self._object_barrier()
        return oid

    @contextlib.contextmanager
    def staging(self):
        """Coalesce the directory barrier of the objects staged inside (compaction output)."""
        if self.defer_dir_sync:
            raise RuntimeError('Nested object batch')
        self.defer_dir_sync, self.dir_dirty = True, False
        try:
            yield
            self._finish_batch()
        finally:
            self.defer_dir_sync = self.dir_dirty = False

    # -- HEAD
    def _read_head(self):
        head, marker = self._p('HEAD'), self._p('INITIALIZED')
        try:
            with open(head, 'rb') as f:
                data = f.read(257)
        except FileNotFoundError:
            if os.path.exists(marker):
                raise StorageError('Initialized database HEAD missing')
            return None
        if len(data) > 256:
            raise StorageError('HEAD size limit')
        try:
            return check_id(self._unseal('head', data).decode('ascii').strip())
        except UnicodeDecodeError:
            raise StorageError('Invalid object identifier')

    def head(self):
        with self.lock(False):
            return self._read_head()

    def _publish_locked(self, nxt):
        self.get(nxt)
        tmp = self._write_temp(self.dir, self._seal('head', (nxt + '\n').encode('ascii')))
        if not self._replace(tmp, self._p('HEAD')):
            raise self._abandon(tmp, UnknownCommit('HEAD publication uncertain'))
        try:
            self._sync_dir(self.dir)
            self._mark_initialized()
        except Exception as e:
            raise UnknownCommit('HEAD published, durability unknown') from e

    def compare_and_swap(self, expected, nxt):
        if self.defer_dir_sync:
            raise RuntimeError('Publication inside object batch')
        with self.lock(True):
            if self._read_head() != expected:
                return False
            self._publish_locked(nxt)
            return True

    def publish(self, build):
        """Run build(head) under the exclusive commit lock and publish its manifest."""
        if self.defer_dir_sync:
            raise RuntimeError('Publication inside object batch')
        with self.lock(True):
            self.defer_dir_sync, self.dir_dirty = True, False
            try:
                nxt = build(self._read_head())
                self._finish_batch()
                self._publish_locked(nxt)
                return nxt
            finally:
                self.defer_dir_sync = self.dir_dirty = False

    def try_compaction(self, work):
        try:
            lease = FileLock(self._p('compaction.lock'), True, True).acquire()
        except StorageBusy:
            return False
        try:
            return work()
        finally:
            lease.release()

    # -- garbage collection
    def _durable_head(self):
        with self.lock(True):
            head = self._read_head()
            self._sync_dir(self.dir)
            if head is not None:
                self._mark_initialized()
            return head

    @staticmethod
    def _unlink_patiently(path):
        pause = 0.001
        while True:
            try:
                os.unlink(path)
                return True
            except OSError:
                if not WINDOWS or pause > 1.024:
                    return False
                time.sleep(pause)
                pause *= 2

    def collect(self, mark):
        """Delete objects outside mark(head, ids) and stale temporary files, as src/Storage.php LocalStore::collect."""
        try:
            lease = FileLock(self._p('maintenance.lock'), True, True).acquire()
        except StorageBusy:
            return {'busy': True, 'deleted': 0, 'bytes': 0}
        try:
            objects = self.dir / 'objects'
            ids = {}
            for entry in os.scandir(objects):
                if ID.match(entry.name) and entry.is_file(follow_symlinks=False):
                    ids[entry.name] = True
            live = mark(self._durable_head(), ids)
            deleted = size = 0
            for oid in ids:
                if oid in live:
                    continue
                path = str(objects / oid)
                try:
                    length = os.path.getsize(path)
                except OSError:
                    length = 0
                if not self._unlink_patiently(path):
                    if WINDOWS:
                        continue
                    raise StorageError('GC unlink: ' + oid)
                deleted += 1
                size += length
            temps = 0
            for base in (objects, self.dir):
                for entry in os.scandir(base):
                    if re.match(r'\A\.tmp-[0-9a-f]{32}\Z', entry.name) and entry.is_file(follow_symlinks=False):
                        if not self._unlink_patiently(entry.path):
                            if WINDOWS:
                                continue
                            raise StorageError('GC temp unlink')
                        temps += 1
                self._sync_dir(base)
            group = self.dir / 'group'
            if group.is_dir():
                for entry in os.scandir(group):
                    if (re.match(r'\A(?:request-|result-|\.request-|\.result-)[0-9a-f]{32}\Z', entry.name)
                            and entry.is_file(follow_symlinks=False)):
                        try:
                            os.unlink(entry.path)
                        except OSError:
                            raise StorageError('GC queue unlink')
                        temps += 1
            self._objects.clear()
            self._object_bytes = 0
            return {'busy': False, 'deleted': deleted, 'bytes': size, 'retained': len(live), 'temps': temps}
        finally:
            lease.release()

    def collection_due(self, interval):
        """Advisory automatic-GC bookkeeping: GC_PENDING counts commits, GC_LIVE the objects kept last time."""
        pending = self._p('GC_PENDING')
        try:
            with open(pending, 'ab') as f:
                f.write(b'.')
            commits = os.path.getsize(pending)
        except OSError:
            return False
        if commits < interval:
            return False
        try:
            live = int(Path(self._p('GC_LIVE')).read_bytes()[:20] or 0)
        except (OSError, ValueError):
            live = 0
        return commits >= live // 8

    def collection_done(self, retained):
        with contextlib.suppress(OSError):
            os.unlink(self._p('GC_PENDING'))
        with contextlib.suppress(OSError):
            Path(self._p('GC_LIVE')).write_bytes(str(retained).encode('ascii'))

    def checkpoints(self):
        path = Path(self._p('CHECKPOINTS'))
        if not path.exists():
            return {}
        data = json.loads(self._unseal('checkpoints', path.read_bytes()))
        pins = data.get('pins') if isinstance(data, dict) else None
        if pins == []:
            pins = {}  # PHP writes an empty catalog as a JSON list
        if not isinstance(data, dict) or data.get('format') != 1 or not isinstance(pins, dict):
            raise StorageError('Checkpoint catalog format')
        for name, pin in pins.items():
            if (not re.match(r'\Acp:[A-Za-z0-9_-]{1,64}\Z', name) or not isinstance(pin, dict)
                    or not isinstance(pin.get('manifest_id'), str)):
                raise StorageError('Invalid checkpoint')
            check_id(pin['manifest_id'])
        return pins

    def _change_checkpoint(self, name, create, source_name=None):
        if not re.match(r'\A[A-Za-z0-9_-]{1,64}\Z', name):
            raise ValueError('Checkpoint name')
        key = 'cp:' + name
        lease = self.protect()
        try:
            with self.lock(True):
                pins = self.checkpoints()
                if create:
                    if key in pins:
                        raise Conflict('Checkpoint already exists')
                    if source_name is not None:
                        source = pins.get('cp:' + source_name)
                        if source is None:
                            raise StorageError('Source checkpoint missing')
                        oid = source['manifest_id']
                    else:
                        oid = self._read_head()
                        if oid is None:
                            raise StorageError('Empty database')
                    self.get(oid)
                    pins[key] = {'manifest_id': oid, 'created_us': int(time.time() * 1000000)}
                else:
                    if key not in pins:
                        raise StorageError('Unknown checkpoint')
                    oid = pins.pop(key)['manifest_id']
                tmp = self._write_temp(self.dir, self._seal('checkpoints',
                                                            encode_bytes({'format': 1, 'pins': pins})))
                if not self._replace(tmp, self._p('CHECKPOINTS')):
                    raise self._abandon(tmp, UnknownCommit('Checkpoint catalog publication uncertain'))
                try:
                    self._sync_dir(self.dir)
                except Exception as e:
                    raise UnknownCommit('Checkpoint catalog published, durability unknown') from e
                return oid
        finally:
            lease.release()

    def create_checkpoint(self, name, source_name=None):
        return self._change_checkpoint(name, True, source_name)

    def delete_checkpoint(self, name):
        self._change_checkpoint(name, False)

    def has_verified_object(self, oid):
        """Reuse an already durable object in an incremental archive after verifying it."""
        check_id(oid)
        if not os.path.isfile(self._p('objects/' + oid)):
            return False
        self.get(oid)
        return True


# ---------------------------------------------------------------- engine (BinaryLsm)

def _positions(key, length):
    return [h % (length * 8) for h in struct.unpack('>4I', hashlib.sha256(key).digest()[:16])]


def bloom_add(bits, key):
    for p in _positions(key, len(bits)):
        bits[p // 8] |= 1 << (p % 8)


def bloom_has(bits, key):
    if not 8 <= len(bits) <= 1048576:
        raise StorageError('Invalid bloom')
    return all(bits[p // 8] & (1 << (p % 8)) for p in _positions(key, len(bits)))


def record(k, v):
    if len(k) > 1048576 or (v is not None and len(v) > 16777216):
        raise StorageError('Record size limit')
    return struct.pack('>II', len(k), 0xFFFFFFFF if v is None else len(v)) + k + (v or b'')


class BinaryLsm:
    def __init__(self, store, block_size=16384, pack_target=0, cache_bytes=16777216):
        if block_size < 256 or pack_target < 0 or pack_target > 1048576 or (pack_target and pack_target < block_size):
            raise ValueError('block/cache size')
        self.store, self.block_size, self.pack_target = store, block_size, pack_target
        self.cache_bytes, self._cache, self._cached = cache_bytes, collections.OrderedDict(), 0
        self._decoded_cache, self._blooms = collections.OrderedDict(), {}

    def name(self):
        return 'lsm-binary'

    def empty(self):
        return {'runs': []}

    # -- building
    def build(self, entries, estimated_count):
        blocks, pending = [], []
        buf, pack = bytearray(b'GDB3'), bytearray(b'GDP1')
        first = last = lo = hi = None
        bits = bytearray(max(8, min(1048576, -(-estimated_count * 5 // 4))))
        count = 0

        def flush_pack():
            nonlocal pack
            if not pending:
                return
            if len(pending) == 1:
                b = pending[0]
                for f in ('offset', 'length', 'sha256'):
                    del b[f]
                b['id'] = self.store.put(bytes(pack[4:]))
                blocks.append(b)
            else:
                oid = self.store.put(bytes(pack))
                for b in pending:
                    b['id'] = oid
                    b['pack_size'] = len(pack)
                    blocks.append(b)
            pending.clear()
            pack = bytearray(b'GDP1')

        def flush():
            nonlocal buf, first, pack
            if first is None:
                return
            b = {'min': first.hex(), 'max': last.hex()}
            # Large individual records and singleton packs retain the ordinary block format.
            if not self.pack_target or len(buf) + 4 > self.pack_target:
                flush_pack()
                b['id'] = self.store.put(bytes(buf))
                blocks.append(b)
            else:
                if len(pack) + len(buf) > self.pack_target:
                    flush_pack()
                b['offset'] = len(pack)
                b['length'] = len(buf)
                b['sha256'] = object_id(bytes(buf))
                pending.append(b)
                pack += buf
            buf = bytearray(b'GDB3')
            first = None

        for k, v in entries:
            if hi is not None and hi >= k:
                raise StorageError('Unsorted run')
            rec = record(k, v)
            if first is not None and len(buf) + len(rec) > self.block_size:
                flush()
            if first is None:
                first = k
            last = k
            if lo is None:
                lo = k
            hi = k
            buf += rec
            bloom_add(bits, k)
            count += 1
        flush()
        flush_pack()
        if not count:
            return None
        return {'min': lo.hex(), 'max': hi.hex(), 'blocks': blocks,
                'bloom': base64.b64encode(bytes(bits)).decode('ascii'), 'count': count}

    def prepare(self, writes):
        run = self.build(((k, writes[k]) for k in sorted(writes)), len(writes))
        if run is None:
            raise StorageError('Empty run')
        return run

    def attach(self, state, run):
        return {**state, 'runs': [run] + state['runs']}

    def apply(self, state, writes):
        return self.attach(state, self.prepare(writes)) if writes else state

    # -- reading
    def _object(self, oid):
        """Immutable content-addressed bytes of a block or pack, kept in a small LRU so a pack is not re-read and
        re-verified for every block it holds."""
        cache = self._cache
        raw = cache.get(oid)
        if raw is not None:
            cache.move_to_end(oid)
            return raw
        raw = self.store.get(oid)
        if self.cache_bytes and len(raw) <= self.cache_bytes // 4:
            cache[oid] = raw
            self._cached += len(raw)
            while self._cached > self.cache_bytes:
                self._cached -= len(cache.popitem(last=False)[1])
        return raw

    def _decoded(self, ref):
        """Decoded records of a block; blocks are immutable and digest-checked, so the decoded form can be reused."""
        key = (ref['id'], ref.get('offset'), ref.get('sha256'))
        cache = self._decoded_cache
        records = cache.get(key)
        if records is None:
            records = list(reader.decode_block(self.block_bytes(ref)))
            cache[key] = records
            if len(cache) > 128:
                cache.popitem(last=False)
        else:
            cache.move_to_end(key)
        return records

    def _bloom_bits(self, text):
        bits = self._blooms.get(text)
        if bits is None:
            bits = base64.b64decode(text, validate=True)
            if len(self._blooms) >= 4096:
                self._blooms.clear()
            self._blooms[text] = bits
        return bits

    def block_bytes(self, ref):
        raw = self._object(ref['id'])
        if 'offset' in ref:
            if ref.get('pack_size') is not None and ref['pack_size'] != len(raw):
                raise StorageError('pack size mismatch')
            if raw[:4] != b'GDP1':
                raise StorageError('pack magic')
            piece = raw[ref['offset']:ref['offset'] + ref['length']]
            if len(piece) != ref['length'] or object_id(piece) != ref['sha256']:
                raise StorageError('packed block digest mismatch')
            return piece
        return raw

    def get(self, state, key):
        hexkey = key.hex()
        for r in state['runs']:
            if hexkey < r['min'] or hexkey > r['max']:
                continue
            if not bloom_has(self._bloom_bits(r['bloom']), key):
                continue
            bs = r['blocks']
            lo, hi = 0, len(bs) - 1
            while lo < hi:
                m = (lo + hi) // 2
                if hexkey <= bs[m]['max']:
                    hi = m
                else:
                    lo = m + 1
            b = bs[lo]
            if hexkey < b['min'] or hexkey > b['max']:
                continue
            for k, v in self._decoded(b):
                if k == key:
                    return v
                if k > key:
                    break
        return None

    def _run(self, r, lo, hi):
        lox = None if lo is None else lo.hex()
        hix = None if hi is None else hi.hex()
        if (lox is not None and r['max'] < lox) or (hix is not None and r['min'] >= hix):
            return
        for b in r['blocks']:
            if (lox is not None and b['max'] < lox) or (hix is not None and b['min'] >= hix):
                continue
            for k, v in self._decoded(b):
                if hi is not None and k >= hi:
                    break
                if lo is None or k >= lo:
                    yield k, v

    def merge_range(self, state, lo, hi, keep_tombstones=False):
        """Ascending merge of all runs; the newest run (lowest index) wins a tie."""
        runs = state['runs']
        if len(runs) == 1:
            for k, v in self._run(runs[0], lo, hi):
                if v is not None or keep_tombstones:
                    yield k, v
            return
        its = [((k, i, v) for k, v in self._run(r, lo, hi)) for i, r in enumerate(state['runs'])]
        last = None
        for k, _, v in heapq.merge(*its, key=lambda t: (t[0], t[1])):
            if k == last:
                continue
            last = k
            if v is not None or keep_tombstones:
                yield k, v

    def rows(self, state):
        return self.merge_range(state, None, None)

    def range(self, state, lo, hi, reverse=False):
        items = self.merge_range(state, lo, hi)
        return reversed(list(items)) if reverse else items

    # -- verification
    def verify_state(self, state):
        """Every physical record, tombstones and shadowed values included; bounds, counts, Bloom filters and pack
        coverage must agree with the decoded keys (PHP BinaryEngine::verifyState)."""
        runs = state.get('runs')
        if not isinstance(runs, list):
            raise StorageError('Invalid run list')
        n_runs = n_blocks = records = tombstones = 0
        for r in runs:
            if (not isinstance(r, dict) or not isinstance(r.get('blocks'), list) or not r['blocks']
                    or not isinstance(r.get('count'), int) or isinstance(r['count'], bool) or r['count'] < 1
                    or not isinstance(r.get('bloom'), str)):
                raise StorageError('Invalid run descriptor')
            try:
                bits = base64.b64decode(r['bloom'], validate=True)
            except ValueError:
                bits = None
            if bits is None or not 8 <= len(bits) <= 1048576:
                raise StorageError('Invalid bloom')
            first = last = None
            count = 0
            pack_id = pack_raw = None
            pack_end = 0
            seen = set()
            for b in r['blocks']:
                if not isinstance(b, dict) or not isinstance(b.get('id'), str):
                    raise StorageError('Invalid block descriptor')
                check_id(b['id'])
                packed = 'offset' in b or 'length' in b
                if not packed or pack_id != b['id']:
                    if pack_id is not None and pack_end != len(pack_raw):
                        raise StorageError('Packed block coverage mismatch')
                    pack_id = pack_raw = None
                    pack_end = 0
                if packed:
                    if pack_id is None:
                        if b['id'] in seen:
                            raise StorageError('Noncontiguous pack')
                        seen.add(b['id'])
                        pack_id = b['id']
                        pack_raw = self.store.get(pack_id)
                        pack_end = 4
                    if pack_raw[:4] != b'GDP1' or (b.get('pack_size') is not None and b['pack_size'] != len(pack_raw)):
                        raise StorageError('pack magic')
                    raw = pack_raw[b['offset']:b['offset'] + b['length']]
                    if len(raw) != b['length'] or object_id(raw) != b['sha256']:
                        raise StorageError('packed block digest mismatch')
                    if b['offset'] != pack_end:
                        raise StorageError('Packed block coverage mismatch')
                    pack_end += b['length']
                else:
                    raw = self.store.get(b['id'])
                b_first = b_last = None
                try:
                    decoded = list(reader.decode_block(raw))
                except reader.FormatError as e:
                    raise StorageError('Block magic' if 'magic' in str(e) else 'Block format: ' + str(e)) from e
                for k, v in decoded:
                    if last is not None and last >= k:
                        raise StorageError('Overlapping or unsorted blocks')
                    if not bloom_has(bits, k):
                        raise StorageError('Bloom false negative')
                    if first is None:
                        first = k
                    if b_first is None:
                        b_first = k
                    b_last = last = k
                    count += 1
                    if v is None:
                        tombstones += 1
                if b_first is None or b.get('min') != b_first.hex() or b.get('max') != b_last.hex():
                    raise StorageError('Block bounds mismatch')
                n_blocks += 1
            if pack_id is not None and pack_end != len(pack_raw):
                raise StorageError('Packed block coverage mismatch')
            if count != r['count'] or r.get('min') != first.hex() or r.get('max') != last.hex():
                raise StorageError('Run bounds/count mismatch')
            records += count
            n_runs += 1
        return {'runs': n_runs, 'blocks': n_blocks, 'records': records, 'tombstones': tombstones}

    # -- compaction
    def compact(self, state):
        r = self.build(self.rows(state), sum(x['count'] for x in state['runs']))
        return {'runs': [] if r is None else [r]}

    def compact_slice(self, state, offset, length):
        runs = state['runs']
        if offset < 0 or length < 2 or offset + length > len(runs):
            raise ValueError('Compaction slice')
        piece = {'runs': runs[offset:offset + length]}
        # A partial merge must keep deletion markers unless it includes the oldest run.
        r = self.build(self.merge_range(piece, None, None, offset + length < len(runs)),
                       sum(x['count'] for x in piece['runs']))
        return {'runs': runs[:offset] + ([] if r is None else [r]) + runs[offset + length:]}


# ---------------------------------------------------------------- database and transactions

def compaction_candidates(runs, start, max_runs=32, ratio=4):
    n, minimum = 0, None
    for r in runs[start:]:
        if n >= max_runs:
            break
        if minimum is not None and r['count'] > minimum * ratio:
            break
        minimum = r['count'] if minimum is None else min(minimum, r['count'])
        n += 1
    return n


def compaction_select(runs):
    """Port of CompactionPolicy::select: first group of >=4 similar runs, else a full merge."""
    for i in range(len(runs) - 3):
        n = compaction_candidates(runs, i)
        if n >= 4:
            return i, n
    return 0, len(runs)


def compaction_select_adaptive(runs, threshold, max_runs=32):
    """Port of CompactionPolicy::selectAdaptive."""
    count = len(runs)
    if threshold < 8 or max_runs < 2 or count < threshold:
        raise ValueError('Adaptive compaction threshold')
    for i in range(count - 3):
        n = compaction_candidates(runs, i, max_runs)
        if n >= 4:
            return i, n
    return 0, min(max_runs, count - max(2, threshold // 2) + 1)


def compaction_select_bytes(sizes, threshold, budget, max_runs=32):
    """Port of CompactionPolicy::selectBytes: similar-size tier within the byte budget, else a bounded newest prefix,
    else the cheapest adjacent pair."""
    count = len(sizes)
    if threshold < 8 or count < threshold or max_runs < 2 or budget < 1:
        raise ValueError('Byte compaction policy')
    for size in sizes:
        if not isinstance(size, int) or isinstance(size, bool) or size < 1:
            raise ValueError('Run byte size')
    for i in range(count - 3):
        total, low, n, j = 0, None, 0, i
        while j < count and n < max_runs:
            size = sizes[j]
            if size > budget - total or (n and size / 4 > low):
                break
            total += size
            low = size if low is None else min(low, size)
            n += 1
            j += 1
        if n >= 4:
            return i, n
    target = min(max_runs, count - max(2, threshold // 2) + 1)
    total, n = 0, 0
    while n < target and sizes[n] <= budget - total:
        total += sizes[n]
        n += 1
    if n >= 2:
        return 0, n
    best, cost = 0, sizes[0] + sizes[1]
    for i in range(1, count - 1):
        candidate = sizes[i] + sizes[i + 1]
        if candidate < cost:
            best, cost = i, candidate
    return best, 2


def same_runs(a, b):
    strip = lambda r: {k: v for k, v in r.items() if k != '_ref'}  # noqa: E731
    return len(a) == len(b) and all(strip(x) == strip(y) for x, y in zip(a, b))


class Database:
    def __init__(self, store, engine, clock=None, collect_every=0, retain=64, group_commit=False,
                 compact_threshold=32):
        if collect_every < 0 or retain < 1 or compact_threshold < 0:
            raise ValueError('collect_every/retain/compact_threshold')
        if group_commit and not hasattr(store, 'queued_publish') and not hasattr(store, 'group_publish'):
            raise ValueError('group_commit requires an S3 or local store')
        self.store, self.engine, self.clock = store, engine, clock or SystemClock()
        self.collect_every, self.retain = collect_every, retain
        self.group_commit = group_commit
        self.compact_threshold = compact_threshold
        self.maintenance_error = None
        self.journal = None
        self._states = {}

    def attach_journal(self, directory, sync=False):
        """Opt-in incremental CSV journal (docs/JOURNAL.md); the module is only imported when requested."""
        from ..journal import Journal
        self.journal = Journal(self, directory, sync)
        return self.journal

    # -- manifest
    def read_manifest(self, oid):
        m = json.loads(self.store.get(oid))
        if m.get('format') != 4:
            raise StorageError('Invalid or incompatible manifest format')
        if m.get('sql_index_format') != 'O1' or m.get('engine') != 'lsm-binary':
            raise StorageError('Invalid O1 manifest')
        if not isinstance(m.get('state'), dict) or 'parent' not in m:
            raise StorageError('Invalid manifest format')
        if m['parent'] is not None:
            if not isinstance(m['parent'], str):
                raise StorageError('Invalid parent identifier')
            check_id(m['parent'])
        if 'history_truncated' in m and (m['history_truncated'] is not True or m['parent'] is not None):
            raise StorageError('Invalid history boundary')
        refs = m['state'].get('run_refs')
        if not isinstance(refs, list) or list(m['state']) != ['run_refs']:
            raise StorageError('Invalid manifest run references')
        runs = []
        for ref in refs:
            doc = json.loads(self.store.get(check_id(ref)))
            if doc.get('format') != 'grugletdb-run-v1' or not isinstance(doc.get('run'), dict):
                raise StorageError('Invalid immutable run descriptor')
            run = doc['run']
            from .rundescriptor import RunDescriptor
            RunDescriptor.from_array(run, True)
            run['_ref'] = ref
            runs.append(run)
        m['state'] = {'runs': runs}
        return m

    def state(self, head):
        """State of a snapshot. Manifests are immutable, so the last few are kept; callers must not mutate them."""
        if head is None:
            return self.engine.empty()
        state = self._states.get(head)
        if state is None:
            state = self.read_manifest(head)['state']
            if len(self._states) >= 8:
                self._states.pop(next(iter(self._states)))
            self._states[head] = state
        return state

    def pack(self, state):
        refs = []
        for r in state['runs']:
            if '_ref' in r:
                refs.append(r['_ref'])
            else:
                refs.append(self.store.put(encode_bytes({'format': 'grugletdb-run-v1', 'run': r})))
        return {'run_refs': refs}

    def manifest(self, parent, state, tx, txs=None):
        previous = json.loads(self.store.get(parent)) if parent is not None else None
        now = max(self.clock.now_micros(), (previous['time_us'] if previous else 0) + 1)
        m = {'format': 4, 'engine': self.engine.name(), 'parent': parent, 'tx': tx, 'time_us': now,
             'state': self.pack(state), 'sql_index_format': 'O1'}
        if txs is not None:
            m['txs'] = txs
        return self.store.put(encode_bytes(m))

    def plan_group(self, head, requests):
        """One ordered batch of compatible queued transactions, one immutable run and one HEAD (PHP planGroup)."""
        previous = json.loads(self.store.get(head)) if head is not None else None
        state = self.engine.empty() if head is None else self.read_manifest(head)['state']
        overlay, accepted, out, base_reads = {}, [], {}, {}
        needed = {r['snapshot'] or '' for r in requests.values()}
        seen, prior = set(), {}
        h, m = head, previous
        while h is not None and needed:
            if h != head:
                m = json.loads(self.store.get(h))
            seen.add(h)
            for tid in ([m['tx']] if m.get('tx') is not None else []) + (m.get('txs') or []):
                if tid in requests:
                    prior[tid] = h
            needed.discard(h)
            h = m.get('parent')
        if h is None:
            seen.add('')
        for tid, r in requests.items():
            if tid in prior:
                out[tid] = {'status': 'ok', 'head': prior[tid]}
                continue
            snapshot = r['snapshot']
            if snapshot != head and (snapshot or '') not in seen:
                raise StorageError('Group snapshot not in history')
            conflict = r['scanned'] and (snapshot != head or bool(accepted))
            for a, b in r['ranges']:
                if conflict:
                    break
                lo = None if a is None else base64.b64decode(a)
                hi = None if b is None else base64.b64decode(b)
                if snapshot != head and not self.same_range(self.state(snapshot), state, lo, hi):
                    conflict = True
                    break
                if any((lo is None or k >= lo) and (hi is None or k < hi) for k in overlay):
                    conflict = True
                    break
            for key, val in r['reads']:
                if conflict:
                    break
                k = base64.b64decode(key)
                v = None if val is None else base64.b64decode(val)
                if k in overlay:
                    current = overlay[k]
                elif snapshot == head:
                    continue
                else:
                    if k not in base_reads:
                        base_reads[k] = self.engine.get(state, k)
                    current = base_reads[k]
                if current != v:
                    conflict = True
                    break
            if conflict:
                out[tid] = {'status': 'conflict', 'message': 'Group read/write or scan conflict'}
                continue
            for key, val in r['writes']:
                overlay[base64.b64decode(key)] = None if val is None else base64.b64decode(val)
            accepted.append(tid)
        if not accepted:
            return None, out
        nxt = self.engine.attach(state, self.engine.prepare(overlay))
        manifest = self.manifest(head, nxt, None, accepted)
        for tid in accepted:
            out[tid] = {'status': 'ok', 'head': manifest}
        return manifest, out

    def committed(self, txid):
        """True when found in visible history. For S3 anything else is None: a queued request may still commit."""
        lease = self.store.protect()
        try:
            s3 = hasattr(self.store, 'queue_result')
            if s3:
                c = self.store.control()
                if 't:' + txid in c['queue']:
                    return None
                head = c['head']
            else:
                head = self.store.head()
            while head is not None:
                m = json.loads(self.store.get(head))
                if m.get('tx') == txid or txid in (m.get('txs') or []):
                    return True
                if 'history_truncated' in m:
                    return None
                head = m.get('parent')
            return None if s3 else False
        finally:
            lease.release()

    # -- operations
    def begin(self):
        return Transaction(self)

    def mutate_key(self, key, mutate, max_retries=100):
        """Single-key read/modify/write; `mutate` gets the current value (or None) and returns bytes or None to delete. It must be retry-safe."""
        if max_retries < 0:
            raise ValueError('maxRetries')
        i = 0
        while True:
            t = self.begin()
            value = mutate(t.get(key))
            if value is None:
                t.delete(key)
            elif isinstance(value, (bytes, bytearray)):
                t.put(key, bytes(value))
            else:
                raise ValueError('Mutator must return bytes or None')
            try:
                return t.commit()
            except Conflict:
                if i >= max_retries:
                    raise
                self.clock.sleep_micros(self.clock.random_int(50, min(5000, 100 * (i + 1))))
                i += 1

    HISTORY_COLLECTED = 'Snapshot not available: history was collected (see checkpoints and collectEvery)'

    def history(self, limit=100):
        """Newest first, from HEAD down the parent chain. Ends silently where garbage collection removed older history."""
        if limit < 1:
            raise ValueError('limit must be at least 1')
        lease = self.store.protect()
        try:
            out = []
            oid = self.store.head()
            while oid is not None and len(out) < limit:
                try:
                    m = json.loads(self.store.get(oid))
                except StorageError:
                    if out:
                        break
                    raise
                us = int(m.get('time_us') or 0)
                tx = m.get('tx')
                if tx is None and m.get('txs'):
                    tx = ','.join(m['txs'])
                out.append({'snapshot': oid, 'parent': m.get('parent'), 'time_us': us,
                            'time': instant.format(us), 'tx': tx})
                if 'history_truncated' in m:
                    break
                oid = m.get('parent')
            return out
        finally:
            lease.release()

    def resolve_snapshot(self, kind, value):
        """Manifest id for a time travel clause: kind is timestamp (value in microseconds), snapshot or checkpoint."""
        lease = self.store.protect()
        try:
            if kind == 'checkpoint':
                if not isinstance(self.store, LocalStore):
                    raise StorageError('Checkpoints are not available for this store')
                pin = self.store.checkpoints().get('cp:' + value)
                if pin is None:
                    raise StorageError('Unknown checkpoint: ' + value)
                return pin['manifest_id']
            if kind == 'snapshot':
                try:
                    m = json.loads(self.store.get(value))
                except StorageError:
                    raise StorageError(self.HISTORY_COLLECTED) from None
                if not isinstance(m, dict) or 'parent' not in m:
                    raise StorageError('Not a snapshot: ' + value)
                return value
            oid = self.store.head()
            if oid is None:
                raise StorageError('No commit at or before ' + instant.format(value))
            while True:
                try:
                    m = json.loads(self.store.get(oid))
                except StorageError:
                    raise StorageError(self.HISTORY_COLLECTED) from None
                if int(m.get('time_us') or 0) <= value:
                    return oid
                if 'history_truncated' in m:
                    raise StorageError(self.HISTORY_COLLECTED)
                oid = m.get('parent')
                if oid is None:
                    raise StorageError('No commit at or before ' + instant.format(value))
        finally:
            lease.release()

    def same_range(self, a, b, lo, hi):
        return list(self.engine.range(a, lo, hi)) == list(self.engine.range(b, lo, hi))

    def compact(self, minimum_runs=2, offset=None, length=None):
        """Merge all runs (or the slice offset..offset+length) into one. False if nothing to do or beaten."""
        lease = self.store.protect()
        try:
            return self.store.try_compaction(lambda: self._compact(minimum_runs, offset, length))
        finally:
            lease.release()

    def _compact(self, minimum_runs, offset, length):
        head = self.store.head()
        if head is None:
            return False
        base = self.state(head)
        if len(base['runs']) < minimum_runs:
            return False
        with self.store.writer(), self.store.staging():
            if offset is None:
                merged = self.engine.compact(base)
                offset, length = 0, len(base['runs'])
            else:
                merged = self.engine.compact_slice(base, offset, length)

        def build(current):
            now = base if current == head else self.state(current)
            n = len(base['runs'])
            extra = len(now['runs']) - n
            # A concurrent writer may prepend runs; a competing compaction invalidates this merge.
            if extra < 0 or not same_runs(now['runs'][extra:], base['runs']):
                raise Conflict('Compaction base replaced')
            return self.manifest(current, {'runs': now['runs'][:extra] + merged['runs']}, None)

        try:
            with self.store.writer():
                for _ in range(8):
                    current = self.store.head()
                    nxt = build(current)
                    if self.store.compare_and_swap(current, nxt):
                        return True
            return False
        except Conflict:
            return False

    def remote_reachability(self):
        from .remotehistory import reachability
        return reachability(self)

    def items(self, head=None):
        head = head or self.store.head()
        return list(self.engine.rows(self.state(head)))

    def compact_if_due(self, head=None):
        """Automatic tiered compaction after a write commit; same policy as PHP, errors are recorded only."""
        threshold = self.compact_threshold
        if threshold < 8:
            return
        try:
            head = head or self.store.head()
            if head is None:
                return
            runs = self.state(head)['runs']
            if len(runs) < threshold:
                return
            if isinstance(self.store, LocalStore):
                if self.store.compaction_byte_budget > 0:
                    sizes = self.store.stored_run_bytes(runs)
                    offset, length = compaction_select_bytes(sizes, threshold, self.store.compaction_byte_budget)
                else:
                    offset, length = compaction_select_adaptive(runs, threshold)
            else:
                offset, length = compaction_select(runs)
            self.compact(threshold, offset, length)
        except Exception as e:
            self.maintenance_error = str(e)

    def collect_if_due(self):
        """Automatic GC after a write commit; never blocks and never turns a committed write into an error."""
        if self.collect_every == 0:
            return
        try:
            if not self.store.collection_due(self.collect_every):
                return
            result = self.collect(self.retain)
            if not result['busy']:
                self.store.collection_done(result['retained'])
        except Exception as e:
            self.maintenance_error = str(e)

    def collect(self, retain=8):
        """Keep the newest `retain` manifests with their runs and blocks plus every checkpointed lineage."""
        if retain < 1:
            raise ValueError('retain')

        def mark(head, ids):
            pins = self.store.checkpoints()
            roots = {}
            if head is not None:
                roots[head] = self.read_manifest(head)
            for pin in pins.values():
                roots.setdefault(pin['manifest_id'], None)
            for oid in roots:
                if roots[oid] is None:
                    roots[oid] = self.read_manifest(oid)
            pending = {p['manifest_id'] for p in pins.values()}
            live = {}
            i = 0
            while head is not None and (i < retain or pending):
                if head not in ids:
                    if i == 0 or pending:
                        raise StorageError('Missing retained history')
                    break
                if head in live:
                    raise StorageError('Manifest cycle')
                m = roots.get(head) or self.read_manifest(head)
                live[head] = True
                for run in m['state']['runs']:
                    last = None
                    for block in run['blocks']:
                        if block['id'] != last:
                            self._keep(live, block['id'])
                        last = block['id']
                    self._keep(live, run['_ref'])
                pending.discard(head)
                head = m['parent']
                i += 1
            if pending:
                raise StorageError('Checkpoint not in current lineage')
            return live

        return self.store.collect(mark)

    def _keep(self, live, oid):
        if oid not in live:
            self.store.get(oid)
        live[oid] = True


_HEAD = object()


class Transaction:
    def __init__(self, db, snapshot=_HEAD):
        self.db = db
        self.reads, self.writes, self.ranges, self.scanned, self.closed = {}, {}, {}, False, False
        self.cas_retries = 0
        self.id = db.clock.random_bytes(16).hex()
        self.lease = db.store.protect()
        try:
            self.snapshot = db.store.head() if snapshot is _HEAD else snapshot
            self.base_state = db.state(self.snapshot)
        except BaseException:
            self._release()
            raise

    def _release(self):
        if self.lease is not None:
            self.lease.release()
            self.lease = None

    def _active(self):
        if self.closed:
            raise RuntimeError('Transaction closed')

    def get(self, key):
        self._active()
        if key in self.writes:
            return self.writes[key]
        if key not in self.reads:
            self.reads[key] = self.db.engine.get(self.base_state, key)
        return self.reads[key]

    def put(self, key, value):
        self.get(key)
        self.writes[bytes(key)] = bytes(value)

    def delete(self, key):
        self.get(key)
        self.writes[bytes(key)] = None

    def _overlay(self, items, lo, hi):
        merged = dict(items)
        for k, v in self.writes.items():
            if (lo is None or k >= lo) and (hi is None or k < hi):
                merged[k] = v
        return [(k, merged[k]) for k in sorted(merged) if merged[k] is not None]

    def rows(self):
        self._active()
        self.scanned = True
        return self._overlay(self.db.engine.rows(self.base_state), None, None)

    def range(self, lo, hi, reverse=False):
        self._active()
        if lo is not None and hi is not None and lo >= hi:
            return []
        self.ranges[(lo, hi)] = (lo, hi)
        out = self._overlay(self.db.engine.range(self.base_state, lo, hi), lo, hi)
        return out[::-1] if reverse else out

    def rollback(self):
        self.closed = True
        self._release()

    def commit(self):
        self._active()
        wrote = bool(self.writes)
        result = self._commit()
        if wrote:
            if self.db.journal is not None and isinstance(result, str):
                self.db.journal.record(self.writes, result, self.id)
            self.db.compact_if_due(result if isinstance(result, str) else None)
            self.db.collect_if_due()
        return result

    def batch_request(self):
        """The queue request of this transaction; byte-identical to PHP's Transaction::batchRequest."""
        enc = lambda b: None if b is None else base64.b64encode(b).decode('ascii')  # noqa: E731
        pairs = lambda m: [[enc(k), enc(v)] for k, v in m.items()]  # noqa: E731
        return {'id': self.id, 'snapshot': self.snapshot, 'scanned': self.scanned,
                'ranges': [[enc(lo), enc(hi)] for lo, hi in self.ranges.values()],
                'reads': pairs(self.reads), 'writes': pairs(self.writes)}

    def _request_within(self, limit):
        """The batch request if its encoding fits in limit bytes, else None (a cheap lower bound first)."""
        bound = sum(4 * len(k) // 3 + 4 * len(v or b'') // 3 for m in (self.writes, self.reads) for k, v in m.items())
        if bound > limit:
            return None
        request = self.batch_request()
        return request if len(encode_bytes(request)) <= limit else None

    def _commit_queued(self):
        request = self.batch_request()
        if len(encode_bytes(request)) > MAX_QUEUE_REQUEST:
            raise StorageError('Queued write exceeds 2 MiB limit')
        with self.db.store.writer():
            return self.db.store.queued_publish(request, self.db.plan_group)

    def _commit(self):
        db = self.db
        try:
            if not self.writes:
                return self.snapshot
            if db.group_commit and hasattr(db.store, 'queued_publish'):
                try:
                    return self._commit_queued()
                except UnknownCommit as e:
                    e.transaction_id = self.id
                    raise
            if db.group_commit and hasattr(db.store, 'group_publish'):
                request = self._request_within(MAX_QUEUE_REQUEST)
                # A larger request keeps the individual commit path, like PHP.
                if request is not None:
                    try:
                        return db.store.group_publish(request, db.plan_group)
                    except UnknownCommit as e:
                        e.transaction_id = self.id
                        raise

            def build(head):
                state = self.base_state if head == self.snapshot else db.state(head)
                if head != self.snapshot:
                    if self.scanned:
                        raise Conflict('Scan snapshot changed')
                    for lo, hi in self.ranges.values():
                        if not db.same_range(self.base_state, state, lo, hi):
                            raise Conflict('Range changed')
                    for k, v in self.reads.items():
                        if db.engine.get(state, k) != v:
                            raise Conflict('Read/write conflict: %r' % k)
                return db.manifest(head, db.engine.attach(state, prepared), self.id)

            try:
                with db.store.writer():
                    prepared = db.engine.prepare(self.writes)
                    return db.store.publish(build)
            except UnknownCommit as e:
                e.transaction_id = self.id
                raise
        finally:
            self.closed = True
            self._release()


def open_database(path, block_size=16384, pack_target=262144, clock=None, durable=True, collect_every=0, retain=64,
                  encryption=None, compact_threshold=32, group_commit=True, journal=None, journal_sync=False):
    """Same defaults as PHP openDatabase('lsm-o1'): local group commit on (group_commit=False commits alone).

    Automatic compaction follows PHP (compact_threshold=32; 0 disables, values below 8 do nothing); automatic GC is off unless collect_every > 0 (PHP's openSql uses 256 commits and retain 64)."""
    store = LocalStore(path, durable, encryption)
    db = Database(store, BinaryLsm(store, block_size, pack_target), clock, collect_every, retain,
                  group_commit=group_commit, compact_threshold=compact_threshold)
    if journal is not None:
        db.attach_journal(journal, journal_sync)
    return db
