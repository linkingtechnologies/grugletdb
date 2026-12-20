# SPDX-License-Identifier: LGPL-3.0-only
"""Local cooperative group commit: port of src/GroupCommit.php (LocalGroupCommit, LocalBatchPolicy).

The queue protocol on disk is PHP's, so PHP and Python writers on one directory lead and join each other's batches
(docs/TRANSACTION_PROTOCOL.md, "Local group commit"):

    <db>/group/request-<id>   sealed "<sha256 of json>\\n<json of the request>", locked exclusively by its owner while
                              it waits; created as .request-<id>, locked, written, synced, then renamed
    <db>/group/result-<id>    sealed json of the outcome, a volatile notification and not the durable commit record
    <db>/group.lock           the gate: exclusive without waiting; whoever holds it leads the queue

Like PHP there is no queue on Windows, where a leader cannot read a request that its owner holds locked: every writer
publishes alone under commit.lock, but still through Database.plan_group (a manifest with `txs`, as PHP writes).
"""
import contextlib
import hashlib
import json
import os
import re
import secrets
import time

from .canonical_json import encode_bytes
from .writer import WINDOWS, Conflict, FileLock, StorageBusy, StorageError, UnknownCommit

if not WINDOWS:
    import fcntl

MAX_REQUEST = 2097152
MAX_REQUESTS = 64
ID32 = re.compile(r'\A[0-9a-f]{32}\Z')
METRICS = ('groups_published', 'transactions_published', 'groups_resolved', 'direct_groups', 'queued_requests',
           'collection_windows', 'requested_wait_us', 'collected_requests', 'collected_bytes',
           'max_collected_requests')


def window_us(pending, nbytes):
    """LocalBatchPolicy::windowUs: no extra waiting for lone or saturated queues."""
    if pending < 0 or nbytes < 0:
        raise ValueError('Queue pressure')
    if pending < 2 or pending >= 16 or nbytes >= 2097152:
        return 0
    if pending >= 8 or nbytes >= 1048576:
        return 250
    return 1000


def metrics(store):
    return store.__dict__.setdefault('group_metrics', dict.fromkeys(METRICS, 0))


def _assert_type(path, directory=False):
    try:
        mode = os.lstat(path).st_mode
    except FileNotFoundError:
        return
    kind = 0o040000 if directory else 0o100000
    if (mode & 0o170000) != kind:
        raise StorageError('Unexpected local file type')


def _queue_dir(store):
    path = store._p('group')
    _assert_type(path, True)
    if not os.path.isdir(path):
        try:
            os.mkdir(path, 0o700)
        except OSError:
            if not os.path.isdir(path):
                raise StorageError('Create group queue')
    return path


def _gate(store):
    """The queue gate, or None when another process leads."""
    try:
        return FileLock(store._p('group.lock'), True, True).acquire()
    except StorageBusy:
        return None


def _requests(directory):
    return sorted(e.name for e in os.scandir(directory) if e.name.startswith('request-'))


def _write_result(store, directory, tid, result):
    final = os.path.join(directory, 'result-' + tid)
    tmp = os.path.join(directory, '.result-' + secrets.token_hex(16))
    data = store._seal('result:' + tid, encode_bytes(result))
    try:
        with open(tmp, 'wb') as f:
            f.write(data)
        os.rename(tmp, final)
    except OSError:
        with contextlib.suppress(OSError):
            os.unlink(tmp)
        raise StorageError('Write group result')


def _read_result(store, directory, tid):
    path = os.path.join(directory, 'result-' + tid)
    _assert_type(path)
    try:
        with open(path, 'rb') as f:
            data = f.read()
    except FileNotFoundError:
        return None
    except OSError:
        raise StorageError('Read group result')
    return _decode(store._unseal('result:' + tid, data))


def _decode(data):
    try:
        value = json.loads(data)
    except ValueError:
        raise StorageError('Invalid JSON object')
    if not isinstance(value, (dict, list)):
        raise StorageError('Expected JSON array or object')
    return value


def _outcome(r):
    if r['status'] == 'ok':
        return r['head']
    if r['status'] == 'conflict':
        raise Conflict(r['message'])
    raise UnknownCommit(r['message'])


def _failpoint(store, name):
    hook = getattr(store, 'failpoint', None)
    if hook is not None:
        hook(name)


def publish_requests(store, requests, plan):
    """Shared by queued and uncontended execution: recovery barrier, object sync, directory sync, HEAD, outcomes."""
    m = metrics(store)
    out = {}
    with store.lock(True):
        try:
            # Re-establish directory durability if the previous leader died after the rename.
            store._sync_dir(store.dir)
            head = store._read_head()
            if head is not None:
                store._mark_initialized()
            store.defer_dir_sync, store.dir_dirty = True, False
            nxt, out = plan(head, requests)
            store._finish_batch()
            if nxt is not None:
                store._publish_locked(nxt)
                m['groups_published'] += 1
                m['transactions_published'] += sum(1 for r in out.values() if r.get('head') == nxt)
            else:
                m['groups_resolved'] += 1
            _failpoint(store, 'after_group_publish')
        except Exception as e:
            # Windows publishes one request at a time, and a refused file means that none of it was published.
            if isinstance(e, StorageBusy) and WINDOWS:
                raise
            # Conservative: a lost acknowledgement must never be treated as an abort.
            out = {tid: {'status': 'unknown', 'message': str(e)} for tid in requests}
        finally:
            store.defer_dir_sync = store.dir_dirty = False
    return out


def _collect(store, directory):
    """Frozen, ordered, bounded requests of live owners; abandoned and answered ones are dropped."""
    requests, total = {}, 0
    for name in _requests(directory):
        tid = name[8:]
        if not ID32.match(tid):
            continue
        path = os.path.join(directory, name)
        _assert_type(path)
        try:
            fd = os.open(path, os.O_RDWR)
        except OSError:
            continue
        try:
            try:
                fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
            except BlockingIOError:
                pass
            except OSError:
                raise StorageError('Inspect group owner lock')
            else:
                # Its owner is gone: the request is never replayed.
                for stale in (path, os.path.join(directory, 'result-' + tid)):
                    with contextlib.suppress(OSError):
                        os.unlink(stale)
                continue
            # Already answered: a leader stopped between the notification and the removal.
            if _read_result(store, directory, tid) is not None:
                with contextlib.suppress(OSError):
                    os.unlink(path)
                continue
            size = os.fstat(fd).st_size
            if size > MAX_REQUEST + 97:
                raise StorageError('Oversized group request')
            if len(requests) >= MAX_REQUESTS or (requests and total + size > MAX_REQUEST):
                break
            raw = b''
            while len(raw) < size:
                chunk = os.read(fd, size - len(raw))
                if not chunk:
                    break
                raw += chunk
            if len(raw) != size:
                raise StorageError('Read group request')
        finally:
            os.close(fd)
        raw = store._unseal('request:' + tid, raw)
        if raw[64:65] != b'\n':
            raise StorageError('Group request checksum header')
        body = raw[65:]
        if hashlib.sha256(body).hexdigest().encode('ascii') != raw[:64]:
            raise StorageError('Object checksum mismatch: ' + raw[:64].decode('ascii', 'replace'))
        r = _decode(body)
        if not isinstance(r, dict) or r.get('id') != tid:
            raise StorageError('Group request identity')
        requests[tid] = r
        total += size
    return requests, total


def _lead(store, directory, plan):
    m = metrics(store)
    # Brief collection window outside the commit lock; a lone writer is never delayed.
    pending = _requests(directory)
    depth = len(pending)
    if getattr(store, 'adaptive_local_group', True):
        nbytes = 0
        if 2 <= depth < 16:
            for name in pending:
                if not re.match(r'\Arequest-[0-9a-f]{32}\Z', name):
                    continue
                path = os.path.join(directory, name)
                _assert_type(path)
                with contextlib.suppress(OSError):
                    nbytes += os.path.getsize(path)
                if nbytes >= 2097152:
                    break
        window = window_us(depth, nbytes)
    else:
        window = 500 if 1 < depth < 64 else 0
    if window > 0:
        m['collection_windows'] += 1
        m['requested_wait_us'] += window
        time.sleep(window / 1e6)
    _failpoint(store, 'before_group_collect')
    requests, total = _collect(store, directory)
    if not requests:
        return
    m['collected_requests'] += len(requests)
    m['collected_bytes'] += total
    m['max_collected_requests'] = max(m['max_collected_requests'], len(requests))
    out = publish_requests(store, requests, plan)
    # The result comes first: a request leaves the queue only once its owner can learn the outcome.
    for tid, r in out.items():
        _write_result(store, directory, tid, r)
        with contextlib.suppress(OSError):
            os.unlink(os.path.join(directory, 'request-' + tid))
    _failpoint(store, 'after_group_notify')


def _withdraw(store, directory, tid):
    """A request that left the queue needs no gate; one still queued is removed under it, so no leader reads it."""
    path = os.path.join(directory, 'request-' + tid)
    while os.path.exists(path):
        gate = _gate(store)
        if gate is not None:
            try:
                with contextlib.suppress(OSError):
                    os.unlink(path)
            finally:
                gate.release()
            break
        time.sleep(0.0005)
    with contextlib.suppress(OSError):
        os.unlink(os.path.join(directory, 'result-' + tid))


def publish(store, request, plan):
    """GroupCommitStore::groupPublish: commit `request` through the local queue; returns the new HEAD."""
    tid = request['id']
    if not isinstance(tid, str) or not ID32.match(tid):
        raise StorageError('Bad transaction id')
    body = encode_bytes(request)
    if len(body) > MAX_REQUEST:
        raise StorageError('Oversized group request')
    m = metrics(store)
    if WINDOWS:
        m['direct_groups'] += 1
        return _outcome(publish_requests(store, {tid: request}, plan)[tid])
    directory = _queue_dir(store)
    # An uncontended caller runs its batch synchronously under the same gate; it never bypasses queued requests.
    if getattr(store, 'fast_local_group', True) and getattr(store, 'failpoint', None) is None:
        gate = _gate(store)
        if gate is not None:
            try:
                if not _requests(directory):
                    m['direct_groups'] += 1
                    return _outcome(publish_requests(store, {tid: request}, plan)[tid])
            finally:
                gate.release()
    data = store._seal('request:' + tid, hashlib.sha256(body).hexdigest().encode('ascii') + b'\n' + body)
    m['queued_requests'] += 1
    path = os.path.join(directory, 'request-' + tid)
    tmp = os.path.join(directory, '.request-' + tid)
    try:
        fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o666)
    except OSError:
        raise StorageError('Create group request')
    published = False
    try:
        try:
            fcntl.flock(fd, fcntl.LOCK_EX)
        except OSError:
            raise StorageError('Lock group request')
        view = memoryview(data)
        while view:
            n = os.write(fd, view)
            if n <= 0:
                raise StorageError('Write group request')
            view = view[n:]
        # The owner keeps this handle open while peers consume the file.
        if store.durable:
            os.fsync(fd)
        # From the attempt onward a peer might already have consumed it.
        published = True
        try:
            os.rename(tmp, path)
        except OSError:
            raise UnknownCommit('Group request publication uncertain')
        while True:
            r = _read_result(store, directory, tid)
            if r is not None:
                return _outcome(r)
            gate = _gate(store)
            if gate is not None:
                try:
                    if _read_result(store, directory, tid) is None:
                        _lead(store, directory, plan)
                finally:
                    gate.release()
            else:
                time.sleep(0.0005)
    except (Conflict, UnknownCommit):
        raise
    except Exception as e:
        if published:
            raise UnknownCommit('Group outcome unknown') from e
        raise
    finally:
        # Never replay a rejected request.
        if published:
            with contextlib.suppress(Exception):
                _withdraw(store, directory, tid)
        with contextlib.suppress(OSError):
            os.unlink(tmp)
        os.close(fd)
