#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Independent read-only reader for GrugletDB plaintext local stores (lsm-binary, manifest v2/v3/v4).

Written from docs/STORAGE_FORMAT.md and the on-disk layout, sharing no code with the PHP
implementation. Not supported: encrypted stores, legacy manifest v1 (non-binary engines).
Layout: <dir>/HEAD holds the manifest object id; <dir>/objects/<sha256 hex> holds raw bytes.
"""
import base64
import hashlib
import json
import re
import struct
from pathlib import Path

ID = re.compile(r'\A[0-9a-f]{64}\Z')
MAX_BLOCK = 1048576
TOMBSTONE = 0xFFFFFFFF


class FormatError(Exception):
    pass


def check_id(value):
    if not isinstance(value, str) or not ID.match(value):
        raise FormatError('invalid object id')
    return value


def u32(b, p):
    if p < 0 or p + 4 > len(b):
        raise FormatError('truncated integer')
    return struct.unpack_from('>I', b, p)[0]


_HEADER = struct.Struct('>II')


def decode_block(raw):
    """Yield (key, value-or-None) in strictly increasing key order from one GDB3 block."""
    if raw[:4] != b'GDB3':
        raise FormatError('block magic')
    p, prev, n = 4, None, len(raw)
    while p < n:
        if n - p < 8:
            raise FormatError('truncated header')
        klen, vlen = _HEADER.unpack_from(raw, p)
        p += 8
        null = vlen == TOMBSTONE
        if klen > MAX_BLOCK or (not null and vlen > 16777216) or klen + (0 if null else vlen) > n - p:
            raise FormatError('invalid record length')
        key = raw[p:p + klen]
        p += klen
        value = None if null else raw[p:p + vlen]
        p += 0 if null else vlen
        if prev is not None and prev >= key:
            raise FormatError('unsorted block')
        prev = key
        yield key, value


def bloom_has(bits, key):
    if not 8 <= len(bits) <= MAX_BLOCK:
        raise FormatError('invalid bloom')
    digest = hashlib.sha256(key).digest()
    for pos in struct.unpack('>4I', digest[:16]):
        pos %= len(bits) * 8
        if not bits[pos // 8] & (1 << (pos % 8)):
            return False
    return True


class Run:
    def __init__(self, doc):
        self.min = bytes.fromhex(doc['min'])
        self.max = bytes.fromhex(doc['max'])
        self.bits = base64.b64decode(doc['bloom'], validate=True)
        self.count = doc['count']
        self.blocks = doc['blocks']
        for b in self.blocks:
            check_id(b['id'])
        self._firsts = [bytes.fromhex(b['min']) for b in self.blocks]
        self._lasts = [bytes.fromhex(b['max']) for b in self.blocks]

    def find_block(self, key):
        lo, hi = 0, len(self.blocks)
        while lo < hi:
            mid = (lo + hi) // 2
            if self._lasts[mid] < key:
                lo = mid + 1
            else:
                hi = mid
        if lo < len(self.blocks) and self._firsts[lo] <= key:
            return self.blocks[lo]
        return None


class Store:
    def __init__(self, path):
        self.dir = Path(path)
        self._objects = {}
        self.metrics = {'object_reads': 0, 'bloom_skips': 0}

    def object(self, oid):
        check_id(oid)
        if oid not in self._objects:
            data = (self.dir / 'objects' / oid).read_bytes()
            if hashlib.sha256(data).hexdigest() != oid:
                raise FormatError('object identity mismatch')
            self.metrics['object_reads'] += 1
            self._objects[oid] = data
        return self._objects[oid]

    def head(self):
        head = self.dir / 'HEAD'
        if not head.exists():
            return None
        return check_id(head.read_bytes().decode('ascii').strip())

    def descriptor(self, oid):
        doc = json.loads(self.object(oid))
        if doc.get('format') != 'grugletdb-run-v1':
            raise FormatError('run descriptor format')
        return Run(doc['run'])

    def runs(self, manifest_id):
        """Return (manifest, runs newest first)."""
        m = json.loads(self.object(manifest_id))
        fmt, state = m.get('format'), m.get('state') or {}
        if m.get('engine') != 'lsm-binary' or fmt != 4 or m.get('sql_index_format') != 'O1':
            raise FormatError('unsupported engine or manifest format')
        entries = state.get('run_refs')
        if not isinstance(entries, list) or list(state) != ['run_refs']:
            raise FormatError('manifest run list')
        return m, [self.descriptor(e) for e in entries]

    def block(self, ref):
        if 'offset' in ref:
            raw = self.object(ref['id'])
            if ref.get('pack_size') is not None and ref['pack_size'] != len(raw):
                raise FormatError('pack size mismatch')
            if raw[:4] != b'GDP1':
                raise FormatError('pack magic')
            piece = raw[ref['offset']:ref['offset'] + ref['length']]
            if len(piece) != ref['length'] or hashlib.sha256(piece).hexdigest() != ref['sha256']:
                raise FormatError('packed block digest mismatch')
            return piece
        raw = self.object(ref['id'])
        # A single-block pack is stored without its GDP1 prefix.
        return raw


class Snapshot:
    def __init__(self, store, manifest_id):
        self.store = store
        self.manifest_id = manifest_id
        self.manifest, self.runs = store.runs(manifest_id) if manifest_id else ({}, [])

    def get(self, key):
        for run in self.runs:
            if not run.min <= key <= run.max:
                continue
            if not bloom_has(run.bits, key):
                self.store.metrics['bloom_skips'] += 1
                continue
            ref = run.find_block(key)
            if ref is None:
                continue
            for k, v in decode_block(self.store.block(ref)):
                if k == key:
                    return v  # None is a tombstone: newest run wins, stop searching
                if k > key:
                    break
        return None

    def items(self, lo=None, hi=None):
        """Live (key, value) pairs in key order within [lo, hi); newer runs shadow older ones."""
        merged = {}
        for run in reversed(self.runs):  # oldest first so newer runs overwrite
            if (hi is not None and run.min >= hi) or (lo is not None and run.max < lo):
                continue
            for ref in run.blocks:
                if (hi is not None and bytes.fromhex(ref['min']) >= hi) or (lo is not None and bytes.fromhex(ref['max']) < lo):
                    continue
                for k, v in decode_block(self.store.block(ref)):
                    if (lo is None or k >= lo) and (hi is None or k < hi):
                        merged[k] = v
        for k in sorted(merged):
            if merged[k] is not None:
                yield k, merged[k]


def open_head(path):
    store = Store(path)
    return Snapshot(store, store.head())
