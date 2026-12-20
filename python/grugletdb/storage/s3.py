#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
# SigV4 signing follows src/Remote/S3Signer.php (MIT, simple-s3 by Matthieu Napoli, see licenses/simple-s3-MIT.txt).
"""EXPERIMENTAL S3 backend for the Python writer: client of the S3 protocol v9 of src/Remote/S3Store.php.

Path-style requests, no redirects, no write retries; HTTP only on explicit loopback test endpoints. HEAD holds the
control document (grugletdb-control-v6); objects use generation-aware physical IDs. Python registers as a writer
(admission), uploads with If-None-Match: *, validates and publishes with a conditional PUT of the control document, and
pins its snapshot while a transaction reads. Optional AES-256-GCM encryption and the framed range-pack layout.

Not ported (PHP-side): credential refresh. Python commits directly by default; Database(group_commit=True) (or
open_s3_database(..., group_commit=True)) routes commits through the PHP-compatible group queue.
Portable archives and recovery witnesses are in portable.py. Older protocol versions (v1-v8) are refused: the STORAGE_MODE marker does not match.
"""
import base64
import contextlib
import hashlib
import hmac
import http.client
import json
import os
import random
import re
import secrets
import time
import urllib.parse
from datetime import datetime, timezone

from .canonical_json import encode_bytes
from .writer import Conflict, MAX_OBJECT_BYTES, StorageError, UnknownCommit, check_id, object_id

LIMIT = 67108832
MAX_RESPONSE = 67108864
ETAG = re.compile(r'\A"[\x21\x23-\x7e]+"\Z')


class S3Response:
    def __init__(self, status, body, headers):
        self.status, self.body, self.headers = status, body, headers

    def etag(self):
        tag = self.headers.get('etag', '')
        if not ETAG.match(tag):
            raise StorageError('Missing or invalid strong ETag')
        return tag


class S3Signer:
    def __init__(self, access_key_id, secret_key, session_token, region):
        if (not re.fullmatch(r'[A-Za-z0-9]+', access_key_id) or secret_key == '' or not re.fullmatch(r'[a-z0-9-]+', region)
                or (session_token is not None and re.search(r'[\r\n]', session_token))):
            raise ValueError('Invalid S3 credentials or region')
        self._key, self._secret, self._token, self.region = access_key_id, secret_key, session_token, region

    @classmethod
    def from_environment(cls, region):
        access, secret = os.environ.get('AWS_ACCESS_KEY_ID'), os.environ.get('AWS_SECRET_ACCESS_KEY')
        if access is None or secret is None:
            raise ValueError('Missing AWS environment credentials')
        return cls(access, secret, os.environ.get('AWS_SESSION_TOKEN') or None, region)

    def sign(self, verb, uri_path, query, headers, body_hash, timestamp=None, service='s3'):
        if service not in ('s3', 'sts', 'kms'):
            raise ValueError('Unsupported signing service')
        now = datetime.fromtimestamp(time.time() if timestamp is None else timestamp, timezone.utc)
        date, stamp = now.strftime('%Y%m%d'), now.strftime('%Y%m%dT%H%M%SZ')
        scope = '%s/%s/%s/aws4_request' % (date, self.region, service)
        headers = dict(headers)
        headers['x-amz-date'] = stamp
        headers['x-amz-content-sha256'] = body_hash
        if self._token:
            headers['x-amz-security-token'] = self._token
        headers = {k: headers[k] for k in sorted(headers, key=str.lower)}
        names = ';'.join(k.lower() for k in headers)
        lines = ''.join('%s:%s\n' % (k.lower(), v.strip()) for k, v in headers.items())
        canonical = '%s\n%s\n%s\n%s\n%s\n%s' % (verb, uri_path, query, lines, names, body_hash)
        to_sign = 'AWS4-HMAC-SHA256\n%s\n%s\n%s' % (stamp, scope, hashlib.sha256(canonical.encode()).hexdigest())
        k = ('AWS4' + self._secret).encode()
        for part in (date, self.region, service, 'aws4_request'):
            k = hmac.new(k, part.encode(), hashlib.sha256).digest()
        signature = hmac.new(k, to_sign.encode(), hashlib.sha256).hexdigest()
        headers['authorization'] = 'AWS4-HMAC-SHA256 Credential=%s/%s,SignedHeaders=%s,Signature=%s' % (
            self._key, scope, names, signature)
        return headers


class S3HttpTransport:
    """GET and PUT for normal operation; DELETE only through conditional_object_delete (garbage collection)."""

    def __init__(self, signer, endpoint, bucket, timeout=10.0, allow_loopback_http=False):
        u = urllib.parse.urlsplit(endpoint)
        if (not u.hostname or not u.scheme or u.username is not None or u.password is not None or u.query or u.fragment
                or u.path not in ('', '/') or not re.fullmatch(r'[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]', bucket) or timeout <= 0):
            raise ValueError('Invalid S3 endpoint/bucket')
        if u.scheme != 'https' and not (allow_loopback_http and u.scheme == 'http' and u.hostname in ('127.0.0.1', '::1')):
            raise ValueError('S3 requires HTTPS')
        self.signer, self.bucket, self.timeout, self.scheme = signer, bucket, timeout, u.scheme
        self.host = u.netloc
        self.metrics = {'GET': 0, 'PUT': 0, 'DELETE': 0, 'sent_bytes': 0, 'received_bytes': 0}

    def gc_scope(self):
        return hashlib.sha256((self.scheme + '://' + self.host + '/' + self.bucket).encode()).hexdigest()

    def conditional_object_delete(self, key, etag):
        if not re.fullmatch(r'[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*/objects/[0-9a-f]{64}', key):
            raise StorageError('Invalid GC object key')
        S3Response(200, b'', {'etag': etag}).etag()
        return self.request('DELETE', key, {'if-match': etag})

    def request(self, method, key, headers=None, body=b''):
        if method not in ('GET', 'PUT', 'DELETE'):
            raise ValueError('Unsupported method')
        path = '/' + self.bucket + '/' + '/'.join(urllib.parse.quote(p, safe='') for p in key.split('/'))
        headers = {k.lower(): v for k, v in (headers or {}).items()}
        headers['host'] = self.host
        if method == 'PUT':
            headers['content-length'] = str(len(body))
            headers['content-type'] = 'application/octet-stream'
        headers = self.signer.sign(method, path, '', headers, hashlib.sha256(body).hexdigest())
        for k, v in headers.items():
            if re.search(r'[\r\n]', k + v):
                raise StorageError('Invalid HTTP header')
        self.metrics[method] += 1
        self.metrics['sent_bytes'] += len(body)
        cls = http.client.HTTPSConnection if self.scheme == 'https' else http.client.HTTPConnection
        conn = cls(self.host, timeout=self.timeout)
        try:
            try:
                conn.request(method, path, body=body if method == 'PUT' else None, headers=headers)
                resp = conn.getresponse()
                result = {}
                for name, value in resp.getheaders():
                    name = name.lower()
                    if name in result and name in ('etag', 'content-range', 'content-length', 'transfer-encoding',
                                                   'content-encoding'):
                        raise StorageError('Ambiguous S3 response header')
                    result[name] = value.strip()
                if 'transfer-encoding' in result and 'content-length' in result or (
                        'content-encoding' in result and result['content-encoding'].lower() != 'identity'):
                    raise StorageError('Unsupported S3 response framing')
                data = resp.read(MAX_RESPONSE + 1)
            except (OSError, http.client.HTTPException) as e:
                raise StorageError('S3 transport failed (request outcome may be unknown)') from e
            if len(data) > MAX_RESPONSE or resp.status < 200 or (
                    'content-length' in result and (not result['content-length'].isdigit()
                                                    or int(result['content-length']) != len(data))):
                raise StorageError('Incomplete or invalid S3 response')
            self.metrics['received_bytes'] += len(data)
            return S3Response(resp.status, data, result)
        finally:
            conn.close()


def _check_token(token):
    if not isinstance(token, str) or not re.fullmatch(r'[0-9a-f]{32}', token):
        raise StorageError('Invalid control token')


def _check_name(name):
    if not isinstance(name, str) or not re.fullmatch(r'[A-Za-z0-9_-]{1,64}', name):
        raise StorageError('Invalid checkpoint name')


def object_generation(oid):
    """First 16 hex digits of a physical ID: the generation it was written in."""
    check_id(oid)
    g = oid[:16]
    if g == '0' * 16 or g > '7fffffffffffffff':
        raise StorageError('Invalid physical object generation')
    return g


def initial_control():
    return {'format': 'grugletdb-control-v6', 'revision': secrets.token_hex(16), 'head': None, 'epoch': 0,
            'owner': None, 'pins': {}, 'queue': {}, 'receipts': {}, 'readers': {}, 'writers': {},
            'gc_barrier': None, 'object_generation': 1, 'gc_intent': None}


_MAPS = ('pins', 'queue', 'receipts', 'readers', 'writers')
_TAG = re.compile(r'\A"[\x21\x23-\x7e]+"\Z')


def _snapshot(s):
    if s is not None:
        if not isinstance(s, str):
            raise StorageError('Invalid snapshot')
        check_id(s)


def _is_int(v):
    return type(v) is int


def decode_control(data):
    """Strict decoder of grugletdb-control-v6 (DistributedControl::decode with every feature on)."""
    if len(data) > 65536:
        raise StorageError('Oversized control record')
    try:
        c = json.loads(data)
    except ValueError as e:
        raise StorageError('Invalid control record') from e
    if not isinstance(c, dict):
        raise StorageError('Invalid control record')
    for k in _MAPS:  # PHP encodes empty maps as []
        if c.get(k) == []:
            c[k] = {}
    if (len(c) != 13 or c.get('format') != 'grugletdb-control-v6' or not isinstance(c.get('revision'), str)
            or not _is_int(c.get('epoch')) or c['epoch'] < 0 or 'head' not in c or 'owner' not in c
            or not isinstance(c.get('pins'), dict) or len(c['pins']) > 128):
        raise StorageError('Invalid control record')
    _check_token(c['revision'])
    if c['head'] is not None:
        if not isinstance(c['head'], str):
            raise StorageError('Invalid control head')
        check_id(c['head'])
    if c['owner'] is not None:
        if not isinstance(c['owner'], str) or c['epoch'] == 0:
            raise StorageError('Invalid owner')
        _check_token(c['owner'])
    for name, pin in c['pins'].items():
        if (not name.startswith('cp:') or not isinstance(pin, dict) or len(pin) != 2
                or not isinstance(pin.get('manifest_id'), str) or not _is_int(pin.get('created_us'))
                or pin['created_us'] <= 0):
            raise StorageError('Invalid checkpoint')
        _check_name(name[3:])
        check_id(pin['manifest_id'])
    for n in ('queue', 'receipts', 'readers'):
        if not isinstance(c.get(n), dict):
            raise StorageError('Invalid coordination queue')
    if len(c['queue']) > MAX_PENDING or len(c['queue']) + len(c['receipts']) > MAX_RECEIPTS or len(c['readers']) > MAX_READERS:
        raise StorageError('Control capacity exceeded')
    used = 0
    for k, p in c['queue'].items():
        _queue_key(k)
        if (not isinstance(p, dict) or len(p) != 3 or not isinstance(p.get('object'), str) or not _is_int(p.get('bytes'))
                or p['bytes'] < 1 or 'snapshot' not in p or k in c['receipts']):
            raise StorageError('Invalid pending request')
        check_id(p['object'])
        _snapshot(p['snapshot'])
        if p['bytes'] > MAX_QUEUE_BYTES - used:
            raise StorageError('Queue bytes exceeded')
        used += p['bytes']
    for k, p in c['receipts'].items():
        _queue_key(k)
        if (not isinstance(p, dict) or len(p) != 3 or not isinstance(p.get('object'), str)
                or p.get('status') not in ('ok', 'conflict') or 'head' not in p):
            raise StorageError('Invalid receipt')
        check_id(p['object'])
        _snapshot(p['head'])
        if (p['status'] == 'ok') != (p['head'] is not None):
            raise StorageError('Invalid receipt head')
    for k, p in c['readers'].items():
        _queue_key(k)
        if not isinstance(p, dict) or len(p) != 1 or 'snapshot' not in p:
            raise StorageError('Invalid reader pin')
        _snapshot(p['snapshot'])
    if not isinstance(c.get('writers'), dict) or len(c['writers']) > 32 or 'gc_barrier' not in c:
        raise StorageError('Invalid writer admission state')
    for k, v in c['writers'].items():
        if not k.startswith('w:') or v is not True:
            raise StorageError('Invalid writer registration')
        _check_token(k[2:])
    if c['gc_barrier'] is not None:
        if not isinstance(c['gc_barrier'], str):
            raise StorageError('Invalid GC barrier')
        _check_token(c['gc_barrier'])
        if c['owner'] != c['gc_barrier'] or c['writers'] or c['readers'] or c['queue'] or c['receipts']:
            raise StorageError('GC barrier not exclusive')
    gen = c.get('object_generation')
    if not _is_int(gen) or gen < 1 or 'gc_intent' not in c:
        raise StorageError('Invalid object generation')
    refs = [c['head']] + [p['manifest_id'] for p in c['pins'].values()] + [p['snapshot'] for p in c['readers'].values()]
    for p in c['queue'].values():
        refs += [p['object'], p['snapshot']]
    for p in c['receipts'].values():
        refs += [p['object'], p['head']]
    top = '%016x' % gen
    for i in refs:
        if i is not None and object_generation(i) > top:
            raise StorageError('Future object generation in control')
    intent = c['gc_intent']
    if intent is not None:
        if (c['gc_barrier'] is not None or not isinstance(intent, dict) or len(intent) != 4
                or not isinstance(intent.get('digest'), str) or not isinstance(intent.get('targets'), dict)
                or not intent['targets'] or len(intent['targets']) > MAX_GC_TARGETS):
            raise StorageError('Invalid generation GC intent')
        if (not _is_int(intent.get('epoch')) or intent['epoch'] < 1 or intent['epoch'] > c['epoch']
                or not isinstance(intent.get('token'), str)):
            raise StorageError('Invalid online GC identity')
        _check_token(intent['token'])
        check_id(intent['digest'])
        for i, tag in intent['targets'].items():
            if (object_generation(i) >= top or not isinstance(tag, str) or len(tag) > 128 or not _TAG.match(tag)):
                raise StorageError('Invalid generation GC target')
        if any(i is not None and i in intent['targets'] for i in refs):
            raise StorageError('GC target is a control root')
    return c


def _queue_key(k):
    if not isinstance(k, str) or not k.startswith('t:'):
        raise StorageError('Invalid queue key')
    _check_token(k[2:])


MAX_PENDING, MAX_RECEIPTS, MAX_QUEUE_BYTES, MAX_READERS, MAX_GC_TARGETS = 64, 128, 2097152, 64, 128
MAX_GC_INVENTORY = 10000
FRAME, OVERHEAD, MAX_PACK = 16384, 32, 1048576
ADMISSION_WAIT = 5.0
CLEANUP_WAIT, CLEANUP_ATTEMPTS = 5.0, 200
OBJECT_CACHE_BYTES = 4194304


class UnknownBatchCommit(UnknownCommit):
    def __init__(self, transaction_ids, cause):
        super().__init__('Batch outcome unknown; inspect transaction IDs and fence state')
        self.transaction_ids, self.__cause__ = transaction_ids, cause


def _b64(v, nullable):
    if nullable and v is None:
        return None
    try:
        decoded = base64.b64decode(v, validate=True) if isinstance(v, str) else None
    except ValueError:
        decoded = None
    if decoded is None or base64.b64encode(decoded).decode('ascii') != v:
        raise StorageError('Invalid request encoding')
    return decoded


def validate_request(r):
    """DistributedQueue::request: exactly six keys, unique keys, every write validated by a read, 2 MiB at most."""
    if (not isinstance(r, dict) or len(r) != 6 or not isinstance(r.get('id'), str) or 'snapshot' not in r
            or not isinstance(r.get('scanned'), bool)):
        raise StorageError('Invalid queue request')
    _check_token(r['id'])
    _snapshot(r['snapshot'])
    reads = set()
    for name in ('reads', 'writes', 'ranges'):
        if not isinstance(r.get(name), list):
            raise StorageError('Invalid queue request list')
        seen = set()
        for pair in r[name]:
            if not isinstance(pair, list) or len(pair) != 2:
                raise StorageError('Invalid request pair')
            if name == 'ranges':
                _b64(pair[0], True)
                _b64(pair[1], True)
                continue
            key = _b64(pair[0], False)
            _b64(pair[1], True)
            if key in seen:
                raise StorageError('Duplicate request key')
            seen.add(key)
            if name == 'writes' and key not in reads:
                raise StorageError('Write missing read validation')
        if name == 'reads':
            reads = seen
        if name == 'writes' and not seen:
            raise StorageError('Empty write request')
    if len(encode_bytes(r)) > MAX_QUEUE_BYTES:
        raise StorageError('Oversized queue request')


def _frame_purpose(oid, total, index):
    return 's3-pack-frame-v1:%s:%d:%d' % (oid, total, index)


def _frame_total(n):
    return 8 + n + (n + FRAME - 1) // FRAME * OVERHEAD


def _frame_size(total, index):
    return min(FRAME, total - index * FRAME)


class _Lease:
    """Reader pin held while a transaction reads a snapshot (keeps online GC away from its objects)."""

    def __init__(self, store, token, snapshot):
        self.store, self.token, self.snapshot = store, token, snapshot

    def release(self):
        if self.store is not None:
            store, self.store = self.store, None
            store._release_reader(self.token, self.snapshot)


class S3Store:
    """S3 protocol v9 (GrugletDB-s3-v9, grugletdb-control-v6), interchangeable with PHP's S3Store on one prefix.

    Python commits directly by default (writer admission, then a compare-and-swap of the control document); with
    group_commit it joins the same queue as PHP (enqueue, queued_publish, drain_queue) and either runtime may lead a batch. It runs portable backup through portable.py (publish_portable_replica, initial_replica_id). It runs lifecycle recovery (lifecycle_* methods) and the explicit
    garbage-collection cycle (gc_plan, acquire_gc_barrier, begin_gc_intent, sweep_gc_target, finish_gc_intent). A store object serves one thread."""

    def __init__(self, http, prefix, encryption=None, create=False, range_packs=False, adaptive_polling=True):
        if not re.fullmatch(r'[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*', prefix):
            raise ValueError('Use a dedicated nonempty S3 prefix')
        self.http, self.prefix, self.encryption = http, prefix, encryption
        self.framed = bool(range_packs and encryption is not None)
        self.metrics = {'cas_conflicts': 0, 'objects_reused': 0}
        self.unresolved_reader_pins, self.unresolved_writer_pins = {}, {}
        self._wtoken = None
        self._wgen = None
        self._deferred_receipts, self._cleaning = {}, False
        self._poisoned = False
        self._cache, self._cache_bytes = {}, 0
        marker = ('GrugletDB-s3-v9\n%s\n%s\n' % (self.identity_domain(), 'framed' if self.framed else 'classic')).encode()
        r = http.request('GET', self._key('STORAGE_MODE'))
        created = False
        if r.status == 404 and create:
            r = http.request('PUT', self._key('STORAGE_MODE'), {'if-none-match': '*'}, marker)
            if r.status not in (200, 412):
                raise StorageError('Cannot initialize storage mode: HTTP %d' % r.status)
            created = r.status == 200
            r = http.request('GET', self._key('STORAGE_MODE'))
        if r.status != 200 or not hmac.compare_digest(marker, r.body):
            raise StorageError('Missing S3 storage mode or encryption domain mismatch')
        if created:
            r = http.request('PUT', self._key('HEAD'), {'if-none-match': '*'},
                             self._seal('s3-head:' + prefix, encode_bytes(initial_control())))
            if r.status != 200:
                raise StorageError('Incomplete S3 initialization; do not reuse prefix')
        self.head()

    # -- identity and sealing
    def _key(self, suffix):
        return self.prefix + '/' + suffix

    def identity_domain(self):
        return 'plain-sha256' if self.encryption is None else self.encryption.domain()

    def content_id(self, data):
        return object_id(data) if self.encryption is None else self.encryption.object_id(data)

    def _physical_id(self, data, generation):
        return generation + self.content_id(
            b'GrugletDB physical object v8\0' + generation.encode() + b'\0' + self.content_id(data).encode())[:48]

    def _seal(self, purpose, data):
        return data if self.encryption is None else self.encryption.seal(purpose, data)

    def _open(self, purpose, data):
        if self.encryption is None:
            return data
        try:
            return self.encryption.open(purpose, data)
        except StorageError:
            raise
        except Exception as e:
            raise StorageError(str(e)) from e

    # -- objects
    def _encode_object(self, oid, data):
        n = len(data)
        if not self.framed or data[:4] != b'GDP1' or n < 8 or n > MAX_PACK:
            return self._seal('object:' + oid, data)
        out = [b'GDR1', n.to_bytes(4, 'big')]
        for i in range((n + FRAME - 1) // FRAME):
            chunk = data[i * FRAME:(i + 1) * FRAME]
            sealed = self._seal(_frame_purpose(oid, n, i), chunk)
            if len(sealed) != len(chunk) + OVERHEAD or sealed[:4] != b'GDE1':
                raise StorageError('Range packs require GDE1-compatible encryption provider')
            out.append(sealed)
        return b''.join(out)

    def _decode_object(self, oid, raw):
        if not self.framed or raw[:4] != b'GDR1':
            plain = self._open('object:' + oid, raw)
            if self.framed and plain[:4] == b'GDP1' and 8 <= len(plain) <= MAX_PACK:
                raise StorageError('Unframed pack in S3 v2')
            return plain
        if len(raw) < 8:
            raise StorageError('Invalid framed pack header')
        total = int.from_bytes(raw[4:8], 'big')
        if total < 8 or total > MAX_PACK:
            raise StorageError('Invalid framed pack length')
        if len(raw) != _frame_total(total):
            raise StorageError('Framed pack size mismatch')
        pos, plain = 8, []
        for i in range((total - 1) // FRAME + 1):
            n = _frame_size(total, i)
            frame = raw[pos:pos + n + OVERHEAD]
            pos += n + OVERHEAD
            if frame[:4] != b'GDE1':
                raise StorageError('Invalid pack frame')
            chunk = self._open(_frame_purpose(oid, total, i), frame)
            if len(chunk) != n:
                raise StorageError('Invalid frame length')
            plain.append(chunk)
        plain = b''.join(plain)
        if plain[:4] != b'GDP1':
            raise StorageError('Invalid framed pack content')
        return plain

    def get(self, oid, fresh=False):
        check_id(oid)
        data = None if fresh else self._cache.pop(oid, None)
        if data is not None:
            self._cache[oid] = data
            return data
        generation = object_generation(oid)
        intent = self.control()['gc_intent']
        if intent is not None and oid in intent['targets']:
            raise StorageError('Object scheduled for online GC')
        r = self.http.request('GET', self._key('objects/' + oid))
        if r.status != 200:
            raise StorageError('Object read failed: HTTP %d' % r.status)
        data = self._decode_object(oid, r.body)
        if self._physical_id(data, generation) != oid:
            raise StorageError('Object identity mismatch')
        if len(data) <= OBJECT_CACHE_BYTES:
            self._cache_bytes += len(data) - len(self._cache.get(oid, b''))
            self._cache[oid] = data
            while self._cache_bytes > OBJECT_CACHE_BYTES or len(self._cache) > 1024:
                self._cache_bytes -= len(self._cache.pop(next(iter(self._cache))))
        return data

    def put(self, data):
        data = bytes(data)
        c = self._assert_writer_admission()
        if len(data) > LIMIT:
            raise StorageError('S3 object size limit')
        oid = self._physical_id(data, '%016x' % self._wgen)
        if c['gc_intent'] is not None and oid in c['gc_intent']['targets']:
            raise StorageError('Object scheduled for online GC')
        try:
            r = self.http.request('PUT', self._key('objects/' + oid), {'if-none-match': '*'}, self._encode_object(oid, data))
            if r.status == 200:
                return oid
            if r.status == 412:
                if self.get(oid, True) != data:
                    raise StorageError('Physical ID collision')
                self.metrics['objects_reused'] += 1
                return oid
            raise StorageError('Immutable object PUT failed: HTTP %d' % r.status)
        except BaseException:
            self._poisoned = True
            raise

    # -- control document
    def _read_control(self):
        r = self.http.request('GET', self._key('HEAD'))
        if r.status != 200:
            raise StorageError('Control HEAD read failed: HTTP %d' % r.status)
        return decode_control(self._open('s3-head:' + self.prefix, r.body)), r.etag()

    def _write_control(self, control, etag, barrier_operation=False):
        if control['gc_barrier'] is not None and not barrier_operation:
            raise Conflict('GC barrier held')
        control = dict(control, revision=secrets.token_hex(16))
        encoded = encode_bytes(control)
        decode_control(encoded)
        try:
            r = self.http.request('PUT', self._key('HEAD'), {'if-match': etag}, self._seal('s3-head:' + self.prefix, encoded))
        except Exception as e:
            if self._wtoken is not None:
                self._poisoned = True
            raise UnknownCommit('Control update outcome unknown; inspect control state') from e
        if r.status == 200:
            return True
        if r.status in (409, 412):
            return False
        if self._wtoken is not None:
            self._poisoned = True
        raise UnknownCommit('Control update outcome unknown: HTTP %d' % r.status)

    def control(self):
        return self._read_control()[0]

    def head(self):
        return self._read_control()[0]['head']

    @staticmethod
    def _wait(attempt, deadline, base, cap):
        remaining = deadline - time.monotonic()
        if remaining <= 0:
            return False
        ceiling = min(cap, base * (1 << min(10, attempt)), remaining * 1e6)
        time.sleep(random.uniform(ceiling / 2, ceiling) / 1e6)
        return time.monotonic() < deadline

    # -- writer admission
    def _assert_writer_admission(self, observed=None):
        if self._wtoken is None or self._poisoned:
            raise Conflict('Active v9 writer scope required')
        c = observed or self.control()
        if 'w:' + self._wtoken not in c['writers'] or c['gc_barrier'] is not None or c['object_generation'] != self._wgen:
            raise Conflict('Writer admission missing or GC barrier held')
        return c

    @contextlib.contextmanager
    def writer(self):
        """Scope covering uploads and publication; the registration is removed when it closes cleanly."""
        if self._wtoken is not None:
            self._assert_writer_admission()
            yield
            return
        token = secrets.token_hex(16)
        deadline = time.monotonic() + ADMISSION_WAIT
        admitted = False
        for i in range(100):
            c, etag = self._read_control()
            if c['gc_barrier'] is not None:
                raise Conflict('GC barrier held')
            if c['owner'] is not None or len(c['writers']) >= 32:
                if not self._wait(i, deadline, 5000, 150000):
                    break
                continue
            c['writers']['w:' + token] = True
            try:
                if self._write_control(c, etag):
                    admitted = True
                    break
            except UnknownCommit:
                self.unresolved_writer_pins[token] = 'admission unknown; no upload attempted'
                raise
            if not self._wait(i, deadline, 2000, 40000):
                break
        if not admitted:
            raise Conflict('Writer admission contention or capacity')
        self._wgen, self._wtoken, self._poisoned = c['object_generation'], token, False
        try:
            yield
        except UnknownCommit:
            self._poisoned = True
            raise
        finally:
            poisoned = self._poisoned
            self._wgen = self._wtoken = None
            self._poisoned = False
            if poisoned:
                self.unresolved_writer_pins[token] = 'upload/publication uncertain; external exclusion required'
            else:
                self._release_writer(token)
                if self._deferred_receipts and not self._cleaning:
                    try:
                        self.retry_receipt_cleanup()
                    except Exception:
                        pass

    def _release_writer(self, token):
        deadline = time.monotonic() + CLEANUP_WAIT
        for i in range(CLEANUP_ATTEMPTS):
            try:
                c, etag = self._read_control()
                if 'w:' + token not in c['writers']:
                    self.unresolved_writer_pins.pop(token, None)
                    return
                if c['owner'] is None:
                    del c['writers']['w:' + token]
                    if self._write_control(c, etag):
                        self.unresolved_writer_pins.pop(token, None)
                        return
            except UnknownCommit:
                pass
            except Exception:
                break
            if time.monotonic() >= deadline:
                break
            time.sleep(random.uniform(500, min(30000, 1000 * (1 + i))) / 1e6)
        self.unresolved_writer_pins[token] = 'closed writer release not confirmed'

    # -- publication
    def _objects_of(self, manifest_id, fresh):
        """Every object a manifest references (run descriptors and their blocks), not the manifest itself."""
        m = json.loads(self.get(manifest_id, fresh))
        if m.get('format') != 4 or not isinstance(m.get('state'), dict) or 'parent' not in m:
            raise StorageError('Publication must extend confirmed binary history')
        refs = m['state'].get('run_refs')
        if not isinstance(refs, list):
            raise StorageError('Invalid manifest run references')
        out = []
        for ref in refs:
            check_id(ref)
            out.append(ref)
            run = json.loads(self.get(ref, fresh)).get('run')
            if not isinstance(run, dict):
                raise StorageError('Invalid immutable run descriptor')
            last = None
            for block in run['blocks']:
                if block['id'] != last:
                    out.append(check_id(block['id']))
                last = block['id']
        return m['parent'], out

    def _validate_publication(self, base, nxt):
        """Every newly reachable object must exist. Objects already reachable from the confirmed HEAD are live
        roots that no GC intent may target, so only the rest is read afresh."""
        known = set()
        if base is not None:
            known.add(base)
            known.update(self._objects_of(base, False)[1])
        seen = set()
        h = nxt
        while h != base:
            if h is None or h in seen:
                raise StorageError('Publication must extend confirmed binary history')
            seen.add(h)
            parent, objects = self._objects_of(h, True)
            for oid in objects:
                if oid not in known:
                    self.get(oid, True)
                    known.add(oid)
            h = parent

    def compare_and_swap(self, expected, nxt):
        check_id(nxt)
        if self._wtoken is None or self._poisoned:
            raise Conflict('Active v9 writer scope required')
        c, etag = self._read_control()
        self._assert_writer_admission(c)
        if c['head'] != expected or c['owner'] is not None:
            self.metrics['cas_conflicts'] += 1
            return False
        self._validate_publication(expected, nxt)
        c['head'] = nxt
        return self._write_control(c, etag)

    def initial_replica_id(self, data):
        return self._physical_id(data, '0000000000000001')

    def publish_portable_replica(self, head, pins):
        """Publish a whole restored chain and its checkpoint roots in one CAS."""
        if self._wtoken is None or self._poisoned:
            raise Conflict('Active v9 writer scope required')
        c, etag = self._read_control()
        self._assert_writer_admission(c)
        if (c['head'] is not None or c['epoch'] != 0 or c['object_generation'] != 1 or c['owner'] is not None
                or c['gc_barrier'] is not None or c['gc_intent'] is not None or c['pins'] or c['queue']
                or c['receipts'] or c['readers'] or c['writers'] != {'w:' + self._wtoken: True}):
            raise Conflict('Restore destination not exclusively empty')
        self._validate_publication(None, head)
        seen, h = set(), head
        while h is not None:
            if h in seen:
                raise StorageError('Replica cycle')
            seen.add(h)
            h = json.loads(self.get(h))['parent']
        for pin in pins.values():
            if pin.get('manifest_id') not in seen:
                raise StorageError('Replica checkpoint outside restored history')
        c['head'], c['pins'] = head, pins
        if not self._write_control(c, etag):
            raise Conflict('Replica publication raced')

    def publish(self, build, max_retries=100, max_wait=60.0):
        with self.writer():
            deadline = time.monotonic() + max_wait
            i = 0
            while True:
                head = self.head()
                manifest = build(head)
                if self.compare_and_swap(head, manifest):
                    return manifest
                # A queue leader may hold the fence for a whole batch, which on a slow endpoint outlasts the
                # attempts: give up only when both the attempts and the time are spent.
                if i >= max_retries and time.monotonic() >= deadline:
                    break
                time.sleep(random.uniform(0.5, 1) * min(30000, 1000 * (i + 1)) / 1e6)
                i += 1
        raise Conflict('CAS retry budget exhausted')

    # -- group commit queue (same control-v6 queue and receipts as PHP's S3Store; either runtime may lead a batch)
    def enqueue(self, request):
        """Trusted internal encoding. Upload first, then register in the control; an orphan upload is harmless."""
        validate_request(request)
        raw = encode_bytes(request)
        key = 't:' + request['id']
        obj = self.put(raw)
        deadline = time.monotonic() + ADMISSION_WAIT
        for i in range(100):
            c, etag = self._read_control()
            self._assert_writer_admission(c)
            existing = c['queue'].get(key) or c['receipts'].get(key)
            if existing is not None:
                if existing['object'] != obj:
                    raise StorageError('Transaction ID reused with different payload')
                return
            if (c['owner'] is not None or len(c['queue']) >= MAX_PENDING
                    or len(c['queue']) + len(c['receipts']) >= MAX_RECEIPTS
                    or sum(p['bytes'] for p in c['queue'].values()) + len(raw) > MAX_QUEUE_BYTES):
                if not self._wait(i, deadline, 10000, 150000):
                    break
                continue
            c['queue'][key] = {'object': obj, 'bytes': len(raw), 'snapshot': request['snapshot']}
            if self._write_control(c, etag):
                return
            if not self._wait(i, deadline, 2000, 40000):
                break
        raise Conflict('Queue full or coordinator busy; request was not registered')

    def queue_result(self, tx_id):
        """None means absent (not proof of abort); pending cannot be assumed aborted."""
        _check_token(tx_id)
        c = self.control()
        k = 't:' + tx_id
        return c['receipts'].get(k) or ({'status': 'pending'} if k in c['queue'] else None)

    def acknowledge(self, tx_id, obj):
        """Remove only a terminal receipt after consuming it; never reuse that transaction ID."""
        self._acknowledge_receipt(tx_id, obj, None)

    def _acknowledge_receipt(self, tx_id, obj, observed):
        _check_token(tx_id)
        check_id(obj)
        k = 't:' + tx_id
        deadline = time.monotonic() + CLEANUP_WAIT
        for i in range(CLEANUP_ATTEMPTS):
            c, etag = self._read_control()
            receipt = c['receipts'].get(k)
            if receipt is None:
                if k in c['queue']:
                    raise Conflict('Cannot acknowledge pending transaction')
                return
            if receipt['object'] != obj or (observed is not None and receipt != observed):
                raise Conflict('Receipt identity mismatch')
            if c['owner'] is None:
                del c['receipts'][k]
                try:
                    if self._write_control(c, etag):
                        return
                except UnknownCommit:
                    if self._wtoken is not None:
                        raise
            if time.monotonic() >= deadline:
                break
            time.sleep(random.uniform(500, min(30000, 1000 * (1 + i))) / 1e6)
        raise Conflict('Receipt acknowledgement contention')

    def retry_receipt_cleanup(self, limit=4):
        """Retry only exact terminal receipts this store observed, outside writer scopes."""
        if not 1 <= limit <= MAX_RECEIPTS:
            raise ValueError('Receipt cleanup limit 1..128')
        if self._wtoken is not None or self._cleaning:
            raise Conflict('Receipt cleanup requires an idle store')
        self._cleaning = True
        try:
            for tx_id, r in list(self._deferred_receipts.items())[:limit]:
                try:
                    self._acknowledge_receipt(tx_id, r['object'], r)
                    del self._deferred_receipts[tx_id]
                except Exception:
                    pass
        finally:
            self._cleaning = False
        return len(self._deferred_receipts)

    def _remember_receipt(self, tx_id, receipt):
        if tx_id in self._deferred_receipts or len(self._deferred_receipts) < MAX_RECEIPTS:
            self._deferred_receipts[tx_id] = receipt

    def _acquire_observed_fence(self, token, c, etag):
        _check_token(token)
        if c['owner'] is not None:
            raise Conflict('Writer fence already held')
        if c['epoch'] >= 2 ** 63 - 1:
            raise StorageError('Fence epoch exhausted')
        c = dict(c, epoch=c['epoch'] + 1, owner=token)
        if not self._write_control(c, etag):
            raise Conflict('Fence acquisition raced')
        return c['epoch']

    def acquire_fence(self, token):
        c, etag = self._read_control()
        self._assert_writer_admission(c)
        return self._acquire_observed_fence(token, c, etag)

    def release_fence(self, epoch, token):
        c, etag = self._read_control()
        self._assert_writer_admission(c)
        self._assert_owner(c, epoch, token)
        c['owner'] = None
        if not self._write_control(c, etag):
            raise Conflict('Fence release raced')

    def drain_queue(self, plan):
        """Cooperative leader: a frozen queue is planned under the epoch fence. Returns the transactions resolved."""
        if self._wtoken is None:
            with self.writer():
                return self.drain_queue(plan)
        c, etag = self._read_control()
        self._assert_writer_admission(c)
        if not c['queue'] or c['owner'] is not None:
            return 0
        return self._drain_observed(plan, c, etag)

    def _drain_observed(self, plan, before, etag):
        self._assert_writer_admission(before)
        if not before['queue'] or before['owner'] is not None:
            return 0
        token = secrets.token_hex(16)
        try:
            epoch = self._acquire_observed_fence(token, before, etag)
        except Conflict:
            return 0
        # An unknown outcome never releases the fence silently; an administrator reconciles and revokes the epoch.
        c = self.control()
        self._assert_owner(c, epoch, token)
        self._assert_writer_admission(c)
        requests = {}
        for key, p in c['queue'].items():
            raw = self.get(p['object'], True)
            r = json.loads(raw)
            validate_request(r)
            if len(raw) != p['bytes'] or key != 't:' + r['id'] or p['snapshot'] != r['snapshot']:
                raise StorageError('Queue request identity mismatch')
            requests[r['id']] = r
        if not requests:
            self.release_fence(epoch, token)
            return 0
        nxt, results = plan(c['head'], requests)
        if len(results) != len(requests):
            raise StorageError('Incomplete batch results')
        if nxt is not None:
            check_id(nxt)
            self._validate_publication(c['head'], nxt)
        latest, etag = self._read_control()
        self._assert_owner(latest, epoch, token)
        self._assert_writer_admission(latest)
        if latest['head'] != c['head'] or latest['queue'] != c['queue']:
            raise Conflict('Queue changed under fence')
        for tx_id in requests:
            k = 't:' + tx_id
            result = results.get(tx_id)
            if not isinstance(result, dict) or result.get('status') not in ('ok', 'conflict'):
                raise StorageError('Invalid batch result')
            latest['receipts'][k] = {'object': latest['queue'][k]['object'], 'status': result['status'],
                                     'head': result['head'] if result['status'] == 'ok' else None}
            del latest['queue'][k]
        latest['head'] = nxt if nxt is not None else c['head']
        latest['owner'] = None
        try:
            if not self._write_control(latest, etag):
                raise Conflict('Queue publication fenced out')
        except UnknownCommit as e:
            raise UnknownBatchCommit(list(requests), e) from e
        return len(requests)

    def queued_publish(self, request, plan):
        """Bounded synchronous group commit; after enqueue a failure is unknown unless a receipt says otherwise."""
        tx_id, registered, r = request['id'], False, None
        try:
            self.enqueue(request)
            registered = True
            deadline = time.monotonic() + 10.0
            attempt, idle_since, k = 0, None, 't:' + tx_id
            while time.monotonic() < deadline:
                observed, observed_etag = self._read_control()
                r = observed['receipts'].get(k) or ({'status': 'pending'} if k in observed['queue'] else None)
                if r is not None and r['status'] != 'pending':
                    self._remember_receipt(tx_id, r)
                    if r['status'] == 'conflict':
                        raise Conflict('Queued transaction validation conflict')
                    return r['head']
                if r is None:
                    raise StorageError('Registered request disappeared')
                if observed['owner'] is not None:
                    idle_since = None
                    attempt += 1
                    if not self._wait(attempt - 1, deadline, 4000, 100000):
                        break
                    continue
                # Local scheduling only: the CAS of the fence still decides every election.
                now = time.monotonic()
                idle_since = now if idle_since is None else idle_since
                elapsed = int((now - idle_since) * 1e6)
                writers = len(observed['writers'])
                target = min(8, max(2, writers))
                window = 2000 if writers <= 1 else 16000 if writers <= 3 else 45000 if writers <= 7 else 80000
                if len(observed['queue']) < target and elapsed < window:
                    if not self._wait(0, deadline, window - elapsed, window - elapsed):
                        break
                    continue
                preferred = min(observed['queue'])
                grace = window + 20000
                if preferred != k and elapsed < grace:
                    wait = min(10000, grace - elapsed)
                    if not self._wait(0, deadline, wait, wait):
                        break
                    continue
                drained = self._drain_observed(plan, observed, observed_etag)
                if drained > 0:
                    idle_since = None
                if drained == 0:
                    attempt += 1
                    if not self._wait(attempt - 1, deadline, 2000, 80000):
                        break
            raise UnknownCommit('Queued transaction still unresolved; inspect receipt and fence')
        except UnknownCommit as e:
            e.transaction_id = tx_id
            raise
        except Conflict as e:
            if not registered or (r is not None and r['status'] == 'conflict'):
                raise
            u = UnknownCommit('Queued transaction outcome unknown')
            u.transaction_id = tx_id
            raise u from e
        except Exception as e:
            if not registered:
                raise
            u = UnknownCommit('Queued transaction outcome unknown')
            u.transaction_id = tx_id
            raise u from e

    # -- reader pins
    def protect(self):
        token = secrets.token_hex(16)
        deadline = time.monotonic() + ADMISSION_WAIT
        for i in range(100):
            c, etag = self._read_control()
            if c['owner'] is not None:
                if not self._wait(i, deadline, 5000, 200000):
                    break
                continue
            if len(c['readers']) >= MAX_READERS:
                raise StorageError('Reader pin capacity exceeded')
            c['readers']['t:' + token] = {'snapshot': c['head']}
            try:
                if self._write_control(c, etag):
                    return _Lease(self, token, c['head'])
            except UnknownCommit:
                self.unresolved_reader_pins[token] = 'acquisition outcome unknown'
                raise
            if not self._wait(i, deadline, 5000, 200000):
                break
        raise Conflict('Reader registration contention')

    def _release_reader(self, token, snapshot):
        deadline = time.monotonic() + CLEANUP_WAIT
        for i in range(CLEANUP_ATTEMPTS):
            try:
                c, etag = self._read_control()
                k = 't:' + token
                if k not in c['readers']:
                    self.unresolved_reader_pins.pop(token, None)
                    return
                if c['readers'][k]['snapshot'] != snapshot:
                    raise StorageError('Reader snapshot mismatch')
                if c['owner'] is None:
                    del c['readers'][k]
                    if self._write_control(c, etag):
                        self.unresolved_reader_pins.pop(token, None)
                        return
            except UnknownCommit:
                pass
            except Exception:
                break
            if time.monotonic() >= deadline:
                break
            time.sleep(random.uniform(500, min(30000, 1000 * (1 + i))) / 1e6)
        self.unresolved_reader_pins[token] = 'release not confirmed; inspect control'

    # -- checkpoints
    def pin(self, name, source_name=None):
        _check_name(name)
        if source_name is not None:
            _check_name(source_name)
        c, etag = self._read_control()
        if c['owner'] is not None:
            raise Conflict('Writer fence held')
        if 'cp:' + name in c['pins'] or len(c['pins']) >= 128:
            raise StorageError('Duplicate checkpoint or limit')
        if source_name is not None:
            source = c['pins'].get('cp:' + source_name)
            if source is None:
                raise StorageError('Source checkpoint missing')
            manifest = source['manifest_id']
        else:
            manifest = c['head']
            if manifest is None:
                raise StorageError('Empty database')
        c['pins']['cp:' + name] = {'manifest_id': manifest, 'created_us': int(time.time() * 1000000)}
        if not self._write_control(c, etag):
            raise Conflict('Checkpoint publication raced')
        return manifest

    def unpin(self, name, expected_snapshot, expected_revision):
        _check_name(name)
        check_id(expected_snapshot)
        c, etag = self._read_control()
        pin = c['pins'].get('cp:' + name)
        if c['owner'] is not None or c['revision'] != expected_revision or pin is None or pin['manifest_id'] != expected_snapshot:
            raise Conflict('Checkpoint changed or fence held')
        del c['pins']['cp:' + name]
        if not self._write_control(c, etag):
            raise Conflict('Checkpoint removal raced')

    def checkpoints(self):
        return self._read_control()[0]['pins']

    # -- hooks used by Database
    @contextlib.contextmanager
    def staging(self):
        yield

    def try_compaction(self, work):
        return work()

    def collection_due(self, interval):
        return False

    def collection_done(self, retained):
        pass

    def collect(self, mark):
        raise StorageError('Automatic collection is not available on S3; use the explicit GC cycle (gc_plan, acquire_gc_barrier, ...)')

    # -- lifecycle recovery (administrative; same reports and plan format as PHP)
    def _require_lifecycle(self):
        if self._wtoken is not None:
            raise Conflict('Lifecycle recovery cannot run inside a writer scope')

    @staticmethod
    def _lifecycle_summary(c):
        blockers = [k for k in ('writers', 'readers', 'queue', 'receipts') if c[k]]
        blockers += [name for name, key in (('owner', 'owner'), ('gc_barrier', 'gc_barrier'), ('gc_intent', 'gc_intent'))
                     if c[key] is not None]
        return {'format': c['format'], 'revision': c['revision'], 'epoch': c['epoch'],
                'object_generation': c['object_generation'], 'writers': len(c['writers']),
                'readers': len(c['readers']), 'pending': len(c['queue']), 'receipts': len(c['receipts']),
                'receipt_ok': sum(1 for r in c['receipts'].values() if r['status'] == 'ok'),
                'receipt_conflict': sum(1 for r in c['receipts'].values() if r['status'] == 'conflict'),
                'owner_held': c['owner'] is not None, 'barrier_held': c['gc_barrier'] is not None,
                'intent_active': c['gc_intent'] is not None, 'maintenance_blockers': blockers,
                'barrier_ready_at_observation': not blockers, 'client_death_verified': False}

    def lifecycle_status(self):
        self._require_lifecycle()
        return self._lifecycle_summary(self.control())

    def lifecycle_inventory(self):
        self._require_lifecycle()
        c = self.control()
        return {'revision': c['revision'], 'pending': c['queue'], 'receipts': c['receipts']}

    def lifecycle_transaction_status(self, txid, limit=10000):
        """Bounded read-only outcome observation; a receipt or history match is never an instruction to retry."""
        self._require_lifecycle()
        _check_token(txid)
        if not isinstance(limit, int) or limit < 1 or limit > 100000:
            raise StorageError('History scan limit must be 1..100000')
        c = self.control()
        k = 't:' + txid
        receipt = c['receipts'].get(k)
        n, status, reason = 0, 'unknown', 'not_in_available_history'
        if k in c['queue']:
            status, reason = 'pending', 'durable_queue'
        elif receipt is not None:
            status = 'committed' if receipt['status'] == 'ok' else 'conflict'
            reason = 'terminal_receipt'
        else:
            h, seen = c['head'], set()
            try:
                while h is not None and n < limit:
                    if h in seen:
                        raise StorageError('History cycle')
                    seen.add(h)
                    m = json.loads(self.get(h, True))
                    n += 1
                    if (not isinstance(m, dict) or m.get('format') != 4 or m.get('engine') != 'lsm-binary'
                            or 'parent' not in m or not isinstance(m.get('state'), dict)):
                        raise StorageError('Invalid manifest history')
                    parent = m['parent']
                    if parent is not None:
                        if not isinstance(parent, str):
                            raise StorageError('Invalid parent')
                        check_id(parent)
                    if 'history_truncated' in m and (m['history_truncated'] is not True or parent is not None):
                        raise StorageError('Invalid history boundary')
                    tx, txs = m.get('tx'), m.get('txs', [])
                    if tx is not None:
                        if not isinstance(tx, str):
                            raise StorageError('Invalid transaction ID')
                        _check_token(tx)
                    if not isinstance(txs, list):
                        raise StorageError('Invalid batch IDs')
                    for t in txs:
                        if not isinstance(t, str):
                            raise StorageError('Invalid batch ID')
                        _check_token(t)
                    if tx == txid or txid in txs:
                        status, reason = 'committed', 'retained_history_match'
                        break
                    h = parent
                if status == 'unknown' and h is not None:
                    reason = 'scan_limit'
            except StorageError:
                status, reason = 'unknown', 'history_unavailable'
        if self.control()['revision'] != c['revision']:
            status, reason, receipt = 'changed_during_observation', 'control_changed', None
        return {'status': status, 'reason': reason, 'receipt': receipt, 'revision': c['revision'],
                'manifests_examined': n, 'retry_authorized': False}

    def lifecycle_prometheus(self):
        s = self.lifecycle_status()
        out = []
        for k in ('writers', 'readers', 'pending', 'receipts', 'receipt_ok', 'receipt_conflict', 'owner_held',
                  'barrier_held', 'intent_active', 'barrier_ready_at_observation'):
            name = 'grugletdb_remote_' + k
            out += ['# TYPE ' + name + ' gauge', '%s %d' % (name, int(s[k]))]
        return '\n'.join(out) + '\n'

    @staticmethod
    def _lifecycle_after(c):
        if c['gc_barrier'] is not None or c['gc_intent'] is not None:
            raise Conflict('Resolve GC barrier/intent with its own protocol first')
        if not c['writers'] and not c['readers'] and c['owner'] is None:
            raise Conflict('No registrations or owner to recover')
        if c['epoch'] >= 2 ** 63 - 1:
            raise StorageError('Fence epoch exhausted')
        c = dict(c, epoch=c['epoch'] + 1, owner=None, writers={}, readers={})
        return c  # durable pending requests and receipts are preserved

    @staticmethod
    def _lifecycle_digest(c, omit_revision=False):
        if omit_revision:
            c = {k: v for k, v in c.items() if k != 'revision'}
        return hashlib.sha256(encode_bytes(c)).hexdigest()

    def _lifecycle_plan_for(self, c):
        nxt = self._lifecycle_after(c)
        p = {'format': 'grugletdb-lifecycle-recovery-v1', 'scope': self.gc_scope(), 'revision': c['revision'],
             'before': self._lifecycle_digest(c), 'after_without_revision': self._lifecycle_digest(nxt, True),
             'remove_writers': len(c['writers']), 'remove_readers': len(c['readers']),
             'clear_owner': c['owner'] is not None, 'preserve_pending': len(c['queue']),
             'preserve_receipts': len(c['receipts']), 'external_exclusion_required': True,
             'deletion_authorized': False}
        p['digest'] = hashlib.sha256(encode_bytes(p)).hexdigest()
        return p

    def lifecycle_recovery_plan(self):
        self._require_lifecycle()
        return self._lifecycle_plan_for(self.control())

    def _check_lifecycle_plan(self, plan, digest):
        check_id(digest)
        body = {k: v for k, v in plan.items() if k != 'digest'}
        if (plan.get('digest') != digest or not hmac.compare_digest(digest, hashlib.sha256(encode_bytes(body)).hexdigest())
                or body.get('format') != 'grugletdb-lifecycle-recovery-v1' or body.get('scope') != self.gc_scope()):
            raise StorageError('Recovery plan digest or scope mismatch')
        for k in ('before', 'after_without_revision'):
            if not isinstance(body.get(k), str):
                raise StorageError('Invalid recovery plan')
            check_id(body[k])
        if not isinstance(body.get('revision'), str):
            raise StorageError('Invalid recovery revision')
        _check_token(body['revision'])

    def apply_lifecycle_recovery(self, plan, digest, externally_quiesced):
        """One CAS, no retry. All clients and in-flight requests must be excluded externally throughout."""
        self._require_lifecycle()
        if not externally_quiesced:
            raise StorageError('External client and in-flight request exclusion required')
        self._check_lifecycle_plan(plan, digest)
        c, etag = self._read_control()
        if plan != self._lifecycle_plan_for(c):
            raise Conflict('Recovery plan stale; inspect and obtain fresh approval')
        nxt = self._lifecycle_after(c)
        if not self._write_control(nxt, etag):
            raise Conflict('Recovery CAS raced; no automatic retry')
        return {'status': 'applied', 'epoch': nxt['epoch'], 'removed_writers': len(c['writers']),
                'removed_readers': len(c['readers']), 'owner_cleared': c['owner'] is not None,
                'pending_preserved': len(c['queue']), 'receipts_preserved': len(c['receipts']),
                'deletion_authorized': False, 'retry_authorized': False}

    def reconcile_lifecycle_recovery(self, plan, digest):
        """Read-only observation; never claims which actor performed a matching change."""
        self._require_lifecycle()
        self._check_lifecycle_plan(plan, digest)
        c = self.control()
        if self._lifecycle_digest(c) == plan['before']:
            status = 'original_state_observed'
        elif self._lifecycle_digest(c, True) == plan['after_without_revision']:
            status = 'expected_state_observed'
        else:
            status = 'different_state_observed'
        return {'status': status, 'current': self._lifecycle_summary(c), 'retry_authorized': False,
                'deletion_authorized': False}

    # -- garbage collection (same cycle and plan format as PHP's RemoteGarbageCollector)
    @staticmethod
    def _assert_owner(c, epoch, token):
        _check_token(token)
        if epoch < c['epoch']:
            raise Conflict('Writer fenced out')
        if epoch > c['epoch']:
            raise StorageError('Stored epoch lower than claimed epoch')
        if c['owner'] != token:
            raise Conflict('Writer token revoked')

    def gc_scope(self):
        if not isinstance(self.http, S3HttpTransport):
            raise StorageError('GC requires dedicated HTTP transport')
        return hashlib.sha256(encode_bytes([self.http.gc_scope(), self.prefix, self.identity_domain(), self.framed,
                                            'v9'])).hexdigest()

    def acquire_gc_barrier(self, token):
        """Admission and barrier acquisition serialize on HEAD; performs no deletion."""
        _check_token(token)
        c, etag = self._read_control()
        if (c['owner'] is not None or c['writers'] or c['readers'] or c['queue'] or c['receipts']
                or c['gc_intent'] is not None):
            raise Conflict('GC barrier requires drained writers, readers, queue and receipts')
        if c['epoch'] >= 2 ** 63 - 1:
            raise StorageError('Fence epoch exhausted')
        c['epoch'] += 1
        c['owner'] = c['gc_barrier'] = token
        if not self._write_control(c, etag, True):
            raise Conflict('GC barrier acquisition raced')
        return c['epoch']

    def release_gc_barrier(self, epoch, token):
        c, etag = self._read_control()
        self._assert_owner(c, epoch, token)
        if c['gc_barrier'] != token:
            raise Conflict('Not a GC barrier')
        if c['gc_intent'] is not None:
            raise Conflict('GC intent unresolved')
        c['gc_barrier'] = c['owner'] = None
        if not self._write_control(c, etag, True):
            raise Conflict('GC barrier release raced')

    def recoverable_gc_control(self, epoch, token, revision=None):
        self.gc_scope()
        c = self.control()
        self._assert_owner(c, epoch, token)
        if c['gc_barrier'] != token or (revision is not None and revision != c['revision']):
            raise Conflict('GC barrier changed')
        return c

    def _checked_object(self, oid, raw):
        data = self._decode_object(oid, raw)
        if not hmac.compare_digest(oid, self._physical_id(data, object_generation(oid))):
            raise StorageError('Object identity mismatch')
        return data

    def gc_candidate(self, oid):
        """Candidate inventory is advisory; the authoritative GET validates identity and ETag."""
        self.gc_scope()
        check_id(oid)
        r = self.http.request('GET', self._key('objects/' + oid))
        if r.status != 200:
            raise StorageError('GC candidate missing or unreadable; refresh inventory')
        self._checked_object(oid, r.body)
        return {'id': oid, 'etag': r.etag(), 'bytes': len(r.body)}

    def gc_plan(self, inventory, epoch, token):
        """The whole confirmed history stays live; the plan only names unreferenced objects of the inventory."""
        self.gc_scope()
        if not isinstance(inventory, list) or len(inventory) > MAX_GC_INVENTORY:
            raise StorageError('GC inventory must be a bounded list of object IDs')
        unique = set()
        for oid in inventory:
            if not isinstance(oid, str):
                raise StorageError('Invalid inventory ID')
            check_id(oid)
            if oid in unique:
                raise StorageError('Duplicate inventory ID')
            unique.add(oid)
        inventory = sorted(inventory)
        c = self.recoverable_gc_control(epoch, token)
        if c['gc_intent'] is not None:
            raise Conflict('GC intent already active')
        live, manifests = set(), set()
        h = c['head']
        while h is not None:
            if h in manifests:
                raise StorageError('Manifest cycle')
            manifests.add(h)
            live.add(h)
            parent, objects = self._objects_of(h, True)
            for oid in objects:
                if oid not in live:
                    self.get(oid, True)
                live.add(oid)
            h = parent
        for pin in c['pins'].values():
            if pin['manifest_id'] not in manifests:
                raise StorageError('Checkpoint outside confirmed history')
        candidates = [self.gc_candidate(oid) for oid in inventory if oid not in live]
        self.recoverable_gc_control(epoch, token, c['revision'])
        plan = {'format': 'grugletdb-generation-gc-plan-v1', 'scope': self.gc_scope(), 'revision': c['revision'],
                'epoch': epoch, 'head': c['head'], 'manifests': len(manifests), 'live_objects': len(live),
                'checkpoints': len(c['pins']), 'inventory': inventory, 'candidates': candidates,
                'candidate_bytes': sum(x['bytes'] for x in candidates), 'deletion_authorized': False}
        plan['digest'] = hashlib.sha256(encode_bytes(plan)).hexdigest()
        return plan

    def begin_gc_intent(self, plan, epoch, token, digest):
        """Recompute the mark phase; advance the object generation and install the intent atomically."""
        c = self.recoverable_gc_control(epoch, token)
        if c['gc_intent'] is not None:
            raise Conflict('GC intent already active')
        if not isinstance(plan.get('inventory'), list) or plan.get('digest') != digest:
            raise StorageError('GC approval mismatch')
        fresh = self.gc_plan(plan['inventory'], epoch, token)
        if fresh != plan or not hmac.compare_digest(fresh['digest'], digest):
            raise Conflict('GC plan changed')
        if not fresh['candidates']:
            raise StorageError('No GC candidates')
        c, etag = self._read_control()
        self._assert_owner(c, epoch, token)
        if c['gc_barrier'] != token or c['revision'] != fresh['revision'] or c['gc_intent'] is not None:
            raise Conflict('GC intent raced')
        targets = {}
        for a in fresh['candidates']:
            if object_generation(a['id']) > '%016x' % c['object_generation']:
                raise StorageError('Future generation candidate')
            targets[a['id']] = a['etag']
        if len(targets) > MAX_GC_TARGETS:
            raise StorageError('Active GC intent capacity exceeded')
        if c['object_generation'] >= 2 ** 63 - 1:
            raise StorageError('Object generation exhausted')
        c['object_generation'] += 1
        c['gc_intent'] = {'digest': digest, 'targets': targets, 'epoch': epoch, 'token': token}
        c['gc_barrier'] = c['owner'] = None
        if not self._write_control(c, etag, True):
            raise Conflict('GC intent raced')
        return {'digest': digest, 'targets': len(targets), 'barrier_retained': False,
                'object_generation': c['object_generation']}

    def _intent(self, epoch, token, digest):
        c = self.control()
        i = c['gc_intent'] or {}
        if i.get('epoch') != epoch or i.get('token') != token:
            raise Conflict('Online GC identity mismatch')
        if i.get('digest') != digest:
            raise Conflict('GC intent mismatch')
        return c

    def sweep_gc_target(self, epoch, token, digest, oid):
        """Single-target deletion. GET absence is the only success after an ambiguous DELETE."""
        check_id(oid)
        c = self._intent(epoch, token, digest)
        tag = c['gc_intent']['targets'].get(oid)
        if tag is None:
            raise StorageError('Object not in GC intent')
        key = self._key('objects/' + oid)
        r = self.http.request('GET', key)
        if r.status == 404:
            return 'already_absent'
        if r.status != 200 or r.etag() != tag:
            raise StorageError('GC target changed; stop')
        self._checked_object(oid, r.body)
        self._intent(epoch, token, digest)
        r = self.http.conditional_object_delete(key, tag)
        if r.status != 204 or r.body != b'' or self.http.request('GET', key).status != 404:
            raise StorageError('GC DELETE unconfirmed; keep intent, explicitly reconcile')
        self._cache.pop(oid, None)
        return 'deleted'

    def finish_gc_intent(self, epoch, token, digest):
        c = self._intent(epoch, token, digest)
        for oid in c['gc_intent']['targets']:
            if self.http.request('GET', self._key('objects/' + oid)).status != 404:
                raise Conflict('GC target not confirmed absent')
        latest, etag = self._read_control()
        if latest['gc_intent'] != c['gc_intent'] or latest['object_generation'] != c['object_generation']:
            raise Conflict('GC intent changed')
        latest['gc_intent'] = None
        if not self._write_control(latest, etag, True):
            raise Conflict('GC completion raced')


def open_s3_database(http, prefix, encryption=None, create=False, block_size=16384, pack_target=262144, clock=None,
                     range_packs=False, group_commit=False):
    from .writer import BinaryLsm, Database
    store = S3Store(http, prefix, encryption, create, range_packs)
    return Database(store, BinaryLsm(store, block_size, pack_target), clock, 0, 64, group_commit)
