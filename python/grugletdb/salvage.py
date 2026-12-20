# SPDX-License-Identifier: LGPL-3.0-only
"""Corruption-tolerant export of a damaged store. Never writes to, locks or repairs the source.

Exact mirror of src/Salvage.php. Algorithm and guarantees: docs/EXPORT_AND_SALVAGE.md.
"""
import copy
import hashlib
import hmac
import json
import os
import re
import struct

from . import exportimport as ex
from .storage.manifestmetadata import ManifestMetadata
from .storage.writer import BinaryLsm, StorageError

REPORT_FORMAT = 'grugletdb-salvage-report-v1'
_ID = re.compile(r'\A[0-9a-f]{64}\Z')


class RawStore:
    """Read-only object access that verifies identity and records which objects failed and how."""

    def __init__(self, directory, enc):
        self.dir, self.enc = directory, enc
        self.failures = {}
        self.last = None
        self.opened = 0
        self.auth_failures = 0

    def _fail(self, oid, kind):
        self.failures.setdefault(oid, kind)
        self.last = (kind, oid)
        raise StorageError('Object ' + kind + ': ' + oid)

    def get(self, oid):
        if not _ID.match(oid):
            raise StorageError('Invalid object id')
        path = os.path.join(self.dir, 'objects', oid)
        if not os.path.isfile(path):
            self._fail(oid, 'missing')
        try:
            with open(path, 'rb') as f:
                b = f.read()
        except OSError:
            self._fail(oid, 'corrupt')
        if self.enc is not None:
            try:
                b = self.enc.open('object:' + oid, b)
            except Exception:
                self.auth_failures += 1
                self._fail(oid, 'corrupt')
        actual = self.enc.object_id(b) if self.enc is not None else hashlib.sha256(b).hexdigest()
        if not hmac.compare_digest(oid, actual):
            self._fail(oid, 'corrupt')
        self.opened += 1
        return b

    def get_range(self, oid, offset, length):
        return self.get(oid)[offset:offset + length]

    def put(self, data):
        raise StorageError('Read only')

    def head(self):
        try:
            with open(os.path.join(self.dir, 'HEAD'), 'rb') as f:
                b = f.read(257)
        except OSError:
            return None
        if len(b) > 256:
            raise StorageError('HEAD size limit')
        b = self.enc.open('head', b) if self.enc is not None else b
        oid = b.decode('ascii').strip(' \t\n\r\0\x0b')
        if not _ID.match(oid):
            raise StorageError('Invalid object id')
        return oid


def _manifest_ok(m):
    if (not isinstance(m, dict) or m.get('format') != 4 or m.get('engine') != 'lsm-binary'
            or m.get('sql_index_format') != 'O1' or 'parent' not in m or not isinstance(m.get('state'), dict)
            or not isinstance(m['state'].get('run_refs'), list)):
        return False
    for r in m['state']['run_refs']:
        if not isinstance(r, str) or not _ID.match(r):
            return False
    return m['parent'] is None or (isinstance(m['parent'], str) and _ID.match(m['parent']) is not None)


def _decode_block(b):
    if b[:4] != b'GDB3':
        raise StorageError('Block magic')
    p, n, prev, out = 4, len(b), None, []
    while p < n:
        if n - p < 8:
            raise StorageError('Truncated header')
        klen, vlen = struct.unpack_from('>II', b, p)
        p += 8
        null = vlen == 0xffffffff
        if klen > 1048576 or (not null and vlen > 16777216) or klen + (0 if null else vlen) > n - p:
            raise StorageError('Invalid record length')
        k = b[p:p + klen]
        p += klen
        v = None if null else b[p:p + vlen]
        if not null:
            p += vlen
        if prev is not None and prev >= k:
            raise StorageError('Unsorted block')
        prev = k
        out.append((k, v))
    return out


def _read_block(store, b):
    if not isinstance(b, dict) or not isinstance(b.get('id'), str):
        raise StorageError('Invalid block descriptor')
    raw = store.get(b['id'])
    if 'offset' not in b and 'length' not in b:
        return raw
    offset, length = b.get('offset'), b.get('length')
    if (type(offset) is not int or type(length) is not int or offset < 4 or length < 4 or raw[:4] != b'GDP1'
            or offset > len(raw) or length > len(raw) - offset):
        raise StorageError('Invalid packed block range')
    block = raw[offset:offset + length]
    if b.get('sha256') is not None and not hmac.compare_digest(str(b['sha256']), hashlib.sha256(block).hexdigest()):
        raise StorageError('Packed block digest mismatch')
    return block


def _merge(store, manifest, problems):
    """Merge the readable blocks of a snapshot (oldest run first, newer values win), skipping the rest."""
    entries = {}
    for ref in reversed(manifest['state']['run_refs']):
        try:
            d = json.loads(store.get(ref))
            r = d.get('run') if isinstance(d, dict) else None
            if d.get('format') != 'grugletdb-run-v1' or not isinstance(r, dict) or not isinstance(r.get('blocks'), list):
                raise StorageError('Invalid immutable run descriptor')
        except Exception:
            problems.append('run_unreadable:' + ref)
            continue
        for i, b in enumerate(r['blocks']):
            try:
                pairs = _decode_block(_read_block(store, b))
            except Exception:
                problems.append('block_unreadable:' + ref + ':' + str(i))
                continue
            for k, v in pairs:
                if v is None:
                    entries.pop(k, None)
                else:
                    entries[k] = v
    return ex.MemorySource(entries)


def run(directory, out, enc):
    """Returns (report, exit code): 0 full, 4 partial, 1 nothing recovered."""
    if not os.path.isdir(directory) or os.path.islink(directory) or not os.path.isdir(os.path.join(directory, 'objects')):
        raise ex.ExportError('Existing store required')
    ex.ensure_empty_dir(out)
    store = RawStore(directory, enc)
    report = {
        'format': REPORT_FORMAT, 'status': 'failed', 'partial': False, 'encrypted': False, 'chosen_snapshot': None,
        'chosen_time_us': None, 'head': {'id': None, 'problem': None}, 'scanned_objects': False, 'candidates': [],
        'skipped_snapshots': [], 'unreadable_objects': [], 'tables': [], 'rows': 0, 'views': 0, 'problems': [],
        'warnings': [],
    }

    def finish(status, code):
        report['status'] = status
        report['unreadable_objects'] = [{'id': i, 'problem': k} for i, k in sorted(store.failures.items())]
        with open(os.path.join(out, 'report.json'), 'wb') as f:
            f.write((ex.pretty(report) + '\n').encode('utf-8'))
        return report, code

    # Encryption mode: never mistake a wrong key for corruption.
    try:
        with open(os.path.join(directory, 'STORAGE_MODE'), 'rb') as f:
            mode = f.read(257)
    except OSError:
        mode = None
    encrypted = None
    mm = re.fullmatch(rb'GrugletDB-storage-v1\n([^\n]+)\n', mode) if mode is not None else None
    if mm:
        domain = mm.group(1).decode('ascii', 'replace')
        encrypted = domain != 'plain-sha256'
        if enc is not None and enc.domain() != domain:
            report['encrypted'] = encrypted
            report['warnings'].append('The key does not match this store (wrong key); nothing was read.')
            return finish('wrong_key', 1)
    else:
        report['warnings'].append('STORAGE_MODE is missing or unreadable; encryption was detected from the objects.')
        for f in sorted(os.listdir(os.path.join(directory, 'objects'))):
            if not _ID.match(f):
                continue
            with open(os.path.join(directory, 'objects', f), 'rb') as h:
                encrypted = h.read(4) == b'GDE1'
            break
    report['encrypted'] = encrypted is True
    if encrypted is True and enc is None:
        report['warnings'].append('The store is encrypted; a key is required (key required).')
        return finish('key_required', 1)
    if encrypted is False and enc is not None:
        report['warnings'].append('The store is not encrypted but a key was given (wrong key).')
        return finish('wrong_key', 1)

    # Candidate manifests: HEAD and its parent chain first, a scan of objects/ when that is not enough.
    cands, head_problem, head = {}, None, None
    if not os.path.exists(os.path.join(directory, 'HEAD')):
        head_problem = 'missing'
    else:
        try:
            head = store.head()
        except Exception:
            head_problem = 'unreadable'
    report['head'] = {'id': head, 'problem': head_problem}
    broken, cid = False, head
    seen = set()
    while cid is not None and cid not in seen:
        seen.add(cid)
        try:
            m = json.loads(store.get(cid))
            if not _manifest_ok(m):
                raise StorageError('Invalid manifest')
        except Exception:
            broken = True
            break
        cands[cid] = m
        cid = m['parent']
    if head_problem is not None or broken:
        report['scanned_objects'] = True
        report['warnings'].append(
            'HEAD is ' + head_problem + '; manifests were found by scanning objects/.' if head_problem is not None
            else 'The manifest chain from HEAD is broken; manifests were also found by scanning objects/.')
        for f in sorted(os.listdir(os.path.join(directory, 'objects'))):
            if not _ID.match(f) or f in cands:
                continue
            try:
                raw = store.get(f)
                if raw[:1] != b'{':
                    continue
                m = json.loads(raw)
            except Exception:
                continue
            if _manifest_ok(m):
                cands[f] = m
    lst = [(i, m['time_us'] if type(m.get('time_us')) is int else None, m) for i, m in cands.items()]
    lst.sort(key=lambda c: (-1 if c[1] is None else c[1], c[0]), reverse=True)
    report['candidates'] = [{'snapshot': c[0], 'time_us': c[1]} for c in lst]

    # The newest snapshot that reads completely wins.
    meta = ManifestMetadata(store)
    for sid, t, m in lst:
        store.last = None
        reason, d = None, None
        try:
            d = meta.decode_manifest(copy.deepcopy(m), 'lsm-binary', True)
            BinaryLsm(store, 16384, 262144).verify_state(d['state'])
        except Exception:
            reason = 'structure_invalid' if store.last is None else 'object_' + store.last[0]
        if reason is None:
            try:
                r = ex.export(ex.LsmSource(BinaryLsm(store, 16384, 262144), d['state']), out,
                              {'snapshot': sid, 'time_us': t})
                report.update(chosen_snapshot=sid, chosen_time_us=t, tables=r['tables'], rows=r['rows'],
                              views=r['views'])
                return finish('full', 0)
            except Exception:
                reason = 'export_failed'
        report['skipped_snapshots'].append({'snapshot': sid, 'time_us': t, 'reason': reason,
                                            'object': store.last[1] if store.last else None})
    if enc is not None and store.opened == 0 and store.auth_failures > 0:
        report['warnings'].append('No object could be decrypted with the given key (wrong key).')
        return finish('wrong_key', 1)
    if not lst:
        report['warnings'].append('No readable manifest was found; nothing can be recovered.')
        return finish('failed', 1)

    # Best effort from the newest manifest, skipping what cannot be read.
    sid, t, m = lst[0]
    problems = []
    store.last = None
    src = _merge(store, m, problems)
    try:
        r = ex.export(src, out, {'snapshot': sid, 'time_us': t, 'partial': True}, True)
    except Exception:
        report['problems'] = problems
        report['warnings'].append('The surviving data could not be exported.')
        return finish('failed', 1)
    report.update(chosen_snapshot=sid, chosen_time_us=t, partial=True, tables=r['tables'], rows=r['rows'],
                  views=r['views'], problems=problems + r['problems'])
    report['warnings'].append(
        'PARTIAL export: no snapshot was fully readable. Unreadable runs and blocks were skipped, so rows may be '
        'missing, deleted or overwritten rows may reappear, and the data may violate constraints and be '
        'inconsistent between tables.')
    if not r['tables'] and r['views'] == 0:
        ex.wipe(out)
        report.update(partial=False, chosen_snapshot=None, chosen_time_us=None)
        report['warnings'].append('No table could be recovered.')
        return finish('failed', 1)
    return finish('partial', 4)
