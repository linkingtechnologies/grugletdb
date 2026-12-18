#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Independent read-only SQL layer over reader.py: catalog, rows and O1 secondary indexes.

Written from docs/STORAGE_FORMAT.md (SQL namespace, SQL catalog JSON, GRS1, O1 byte encoding).
It does not parse or evaluate SQL; it exposes the stored tables and checks the indexes.
Text values are bytes, blobs are Blob, integers int, reals float, NULL None.
"""
import json
import math
import struct

from .reader import FormatError


class Blob:
    def __init__(self, data):
        self.data = bytes(data)

    def __eq__(self, other):
        return isinstance(other, Blob) and other.data == self.data

    def __hash__(self):
        return hash(self.data)

    def __repr__(self):
        return 'Blob(%r)' % self.data


def decode_row(raw):
    if len(raw) < 6 or raw[:4] != b'GRS1':
        raise FormatError('SQL row magic')
    count = struct.unpack_from('>H', raw, 4)[0]
    if count > 2000:
        raise FormatError('SQL row field count')
    p, out = 6, []

    def take(n):
        nonlocal p
        if n > len(raw) - p:
            raise FormatError('truncated SQL row')
        v = raw[p:p + n]
        p += n
        return v

    for _ in range(count):
        tag = take(1)[0]
        if tag == 0:
            out.append(None)
        elif tag == 1:
            out.append(struct.unpack('>q', take(8))[0])
        elif tag == 2:
            out.append(struct.unpack('>d', take(8))[0])
        elif tag in (3, 4):
            data = take(struct.unpack('>I', take(4))[0])
            out.append(data if tag == 3 else Blob(data))
        else:
            raise FormatError('unknown SQL row tag')
    if p != len(raw):
        raise FormatError('trailing bytes in SQL row')
    return out


def _escaped(data):
    return data.replace(b'\0', b'\0\xff') + b'\0\0'


def _number(v):
    if v == 0:
        return b'\x30'
    negative = v < 0
    if isinstance(v, float) and math.isinf(v):
        return b'\x10' if negative else b'\x50'
    if isinstance(v, int):
        mag = abs(v)
        e = mag.bit_length() - 1
        sig = mag << (63 - e)
    else:
        m, e2 = math.frexp(abs(v))  # exact: abs(v) = m * 2**e2, 0.5 <= m < 1
        e = e2 - 1
        sig = int(m * 2 ** 64)
    body = struct.pack('>HQ', e + 1074, sig)
    return b'\x20' + bytes(b ^ 0xFF for b in body) if negative else b'\x40' + body


def fold(v, collation):
    if collation is None or not isinstance(v, bytes):
        return v
    if collation == 'NOCASE':
        return bytes(c + 32 if 65 <= c <= 90 else c for c in v)
    if collation == 'RTRIM':
        return v.rstrip(b' ')
    raise FormatError('unknown collation')


def ordered_value(v, collation=None):
    """O1 encoding of one value (NaN is NULL; collation applies to text only)."""
    if isinstance(v, float) and math.isnan(v):
        v = None
    v = fold(v, collation)
    if v is None:
        return b'\x10'
    if isinstance(v, (int, float)):
        return b'\x20' + _number(v)
    if isinstance(v, bytes):
        return b'\x30' + _escaped(v)
    if isinstance(v, Blob):
        return b'\x40' + _escaped(v.data)
    raise FormatError('unsupported value')


def rowid_hex(rowid):
    return '%016x' % ((rowid + (1 << 63)) & 0xFFFFFFFFFFFFFFFF)


def rowid_from_hex(h):
    v = int(h, 16) ^ (1 << 63)
    return v - (1 << 64) if v >= 1 << 63 else v


class SqlReader:
    def __init__(self, snapshot):
        self.snap = snapshot

    @staticmethod
    def _prefix_end(prefix):
        return prefix[:-1] + bytes([prefix[-1] + 1])

    def _range(self, prefix):
        return self.snap.items(prefix, self._prefix_end(prefix))

    def tables(self):
        """Table name (lower case) -> schema dict, in key order."""
        out = {}
        for _, raw in self._range(b'sql:s:'):
            schema = json.loads(raw)
            out[schema['table']] = schema
        return out

    def views(self):
        out = {}
        for _, raw in self._range(b'sql:w:'):
            view = json.loads(raw)
            out[view['name']] = view
        return out

    def rows(self, schema):
        """Yield (rowid, [values]) of a table in rowid order."""
        prefix = ('sql:r:%s:' % schema['id']).encode()
        for key, raw in self._range(prefix):
            row = decode_row(raw)
            if len(row) != len(schema['cols']):
                raise FormatError('row width differs from catalog')
            yield rowid_from_hex(key[len(prefix):].decode('ascii')), row

    def index_entries(self, idx):
        """Yield (tuple-hex-key, rowid, covering values or None) of a secondary index."""
        prefix = ('sql:o1:%s:' % idx['id']).encode()
        for key, raw in self._range(prefix):
            rest = key[len(prefix):].decode('ascii')
            yield rest[:-16], rowid_from_hex(rest[-16:]), (decode_row(raw) if raw else None)

    def check_indexes(self, schema):
        """Rebuild every index entry from the rows; return a list of problems (empty if consistent)."""
        problems = []
        names = [c['name'] for c in schema['cols']]
        rows = list(self.rows(schema))
        for idx in schema.get('indexes', []):
            expected = {}
            guards = {}
            for rowid, row in rows:
                by = dict(zip(names, row))
                parts, null = [], False
                for i, n in enumerate(idx['cols']):
                    v = by[n]
                    null = null or v is None
                    coll = (idx.get('coll') or [None] * len(idx['cols']))[i]
                    parts.append(ordered_value(v, coll).hex() + ':')
                tup = ''.join(parts)
                expected[(tup, rowid)] = [by[n] for n in idx['cols']]
                if idx['unique'] and not null:
                    guards[tup] = rowid_hex(rowid)
            seen = {}
            for tup, rowid, payload in self.index_entries(idx):
                seen[(tup, rowid)] = payload
            if set(seen) != set(expected):
                problems.append('%s: entries differ (missing %d, extra %d)' % (
                    idx['name'], len(set(expected) - set(seen)), len(set(seen) - set(expected))))
                continue
            for k, payload in seen.items():
                if payload is not None and not _same(payload, expected[k]):
                    problems.append('%s: covering payload differs at %r' % (idx['name'], k))
                    break
            if idx['unique']:
                prefix = ('sql:u:%s:' % idx['id']).encode()
                found = {k[len(prefix):].decode(): v.decode() for k, v in self._range(prefix)}
                if found != guards:
                    problems.append('%s: unique guards differ' % idx['name'])
        return problems


def _same(a, b):
    return all((x == y) or (isinstance(x, float) and isinstance(y, float) and math.isnan(x) and math.isnan(y))
               for x, y in zip(a, b)) and len(a) == len(b)
