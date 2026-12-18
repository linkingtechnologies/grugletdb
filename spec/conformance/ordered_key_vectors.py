#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Independent O1 candidate oracle using exact rational arithmetic, not PHP bit extraction."""
import json
import math
import pathlib
import random
import sqlite3
import struct
import subprocess

ROOT = pathlib.Path(__file__).resolve().parents[2]

def value(tag):
    kind, raw = tag
    if kind == 'n':
        return None
    if kind == 'i':
        return int(raw)
    if kind == 'r':
        v = struct.unpack('>d', bytes.fromhex(raw))[0]
        return None if math.isnan(v) else v
    return bytes.fromhex(raw)

def key(tag, coll=None):
    kind, _ = tag
    v = value(tag)
    if v is None:
        return b'\x10'
    if kind in ('i', 'r'):
        if v == 0:
            return b'\x20\x30'
        if v == math.inf:
            return b'\x20\x50'
        if v == -math.inf:
            return b'\x20\x10'
        num, den = abs(v).as_integer_ratio()
        exponent = num.bit_length() - den.bit_length()
        shift = 63 - exponent
        sig, rem = divmod(num << max(shift, 0), den << max(-shift, 0))
        assert not rem and 1 << 63 <= sig < 1 << 64
        mag = struct.pack('>HQ', exponent + 1074, sig)
        return b'\x20\x20' + bytes(x ^ 255 for x in mag) if v < 0 else b'\x20\x40' + mag
    if kind == 't':
        if coll == 'NOCASE':
            v = v.lower()
        elif coll == 'RTRIM':
            v = v.rstrip(b' ')
    return (b'\x30' if kind == 't' else b'\x40') + v.replace(b'\0', b'\0\xff') + b'\0\0'

def sql_value(tag):
    v = value(tag)
    return v.decode('utf-8') if tag[0] == 't' else v

def main():
    tags = [('n', ''), *[('i', str(i)) for i in
        [-2**63, -2**63+1, -2**53-1, -2**53, -1, 0, 1, 2**53-1, 2**53, 2**53+1, 2**63-1]]]
    for bits in ['0000000000000000','8000000000000000','0000000000000001',
                 '8000000000000001','000fffffffffffff','0010000000000000',
                 '7fefffffffffffff','ffefffffffffffff','7ff0000000000000',
                 'fff0000000000000','7ff8000000000001','fff8000000000001']:
        tags.append(('r', bits))
    for v in [-2.0**63, 2.0**63, -1.0, 1.0, 0.5, -0.5, 2.0**53]:
        tags.append(('r', struct.pack('>d', v).hex()))
    for v in [b'', b'a', b'A', b'aa', b'z', b'a ', b'A ', b'a\0b', b'a\0c',
              b'A\0B', b'\0', b'\xff', b'\0\xff', 'É'.encode(), 'é'.encode()]:
        tags.extend((kind, v.hex()) for kind in ('t', 'b'))
    rng = random.Random(20261212)
    for _ in range(256):
        bits = rng.getrandbits(64)
        tags.extend([('i', str(bits - (1 << 64) if bits >> 63 else bits)),
                     ('r', bits.to_bytes(8, 'big').hex())])
    collations = [None, 'BINARY', 'NOCASE', 'RTRIM']
    vectors = [{'values': [tag], 'collations': [c]} for c in collations for tag in tags]
    for _ in range(256):
        vectors.append({'values': rng.choices(tags, k=3), 'collations': rng.choices(collations, k=3)})
    expected = [b''.join(key(t,c) for t,c in zip(x['values'],x['collations'])).hex() for x in vectors]
    ids = [-2**63, -2**63+1, -1, 0, 1, 2**63-1]
    expected_ids = [(i + 2**63).to_bytes(8, 'big').hex() for i in ids]
    payload = {'vectors': vectors, 'rowids': list(map(str, ids))}
    result = subprocess.run(['php','-n',str(ROOT/'spec/conformance/ordered_key_check.php')],
                            input=json.dumps(payload), text=True, capture_output=True, check=True)
    actual = json.loads(result.stdout)
    assert actual['keys'] == expected, 'PHP/Python vector mismatch'
    assert actual['rowids'] == expected_ids, 'PHP/Python rowid mismatch'
    assert actual['invalid'] == 7, 'negative input checks'
    db = sqlite3.connect(':memory:')
    checked = 0
    # Invalid UTF-8 TEXT is covered by byte vectors, not Python's SQLite text binding.
    sql_tags = []
    for t in tags:
        try:
            sql_value(t)
        except UnicodeDecodeError:
            continue
        sql_tags.append(t)
    for coll in ['BINARY','NOCASE','RTRIM']:
        db.execute('DROP TABLE IF EXISTS sample')
        db.execute('CREATE TABLE sample(id INTEGER PRIMARY KEY, v)')
        # NUL/NOCASE is an explicit unresolved semantic gate, not certified here.
        active = [t for t in sql_tags if not (coll == 'NOCASE' and t[0] == 't' and b'\0' in value(t))]
        db.executemany('INSERT INTO sample VALUES (?,?)', [(i,sql_value(t)) for i,t in enumerate(active)])
        actual_order = [i for i, in db.execute(f'SELECT id FROM sample ORDER BY v COLLATE {coll}, id')]
        expected_order = sorted(range(len(active)), key=lambda i:(key(active[i],coll),i))
        assert actual_order == expected_order, f'SQLite ordering mismatch: {coll}'
        # Adjacent comparisons test equality as well as ordering.
        for a,b in zip(actual_order,actual_order[1:]):
            equal, = db.execute(f'SELECT ? COLLATE {coll} IS ?', (sql_value(active[a]),sql_value(active[b]))).fetchone()
            assert bool(equal) == (key(active[a],coll)==key(active[b],coll)), f'SQLite equality mismatch: {coll}'
            checked += 1
    a,b = ('t','610062'),('t','610063')
    oracle, = db.execute('SELECT ? COLLATE NOCASE = ?', (sql_value(a),sql_value(b))).fetchone()
    codec = key(a,'NOCASE') == key(b,'NOCASE')
    print(f'OPEN NUL/NOCASE activation gate: SQLite equality={oracle}, O1 equality={int(codec)}')
    print(f'PASS O1 independent vectors: {len(vectors)} tuples, {len(ids)} rowids, 7 invalid inputs; SQLite {sqlite3.sqlite_version}, {checked} adjacent comparisons (restricted domain)')

if __name__ == '__main__':
    main()
