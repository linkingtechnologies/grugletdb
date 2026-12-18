"""Persisted O1 key codec (port of src/Sql/OrderedKey.php)."""
import struct

from . import values
from .values import Blob, SqlError


def _bytes(value):
    return value.replace(b'\0', b'\0\xff') + b'\0\0'


def _number(v):
    if v == 0:
        return b'\x30'
    negative = v < 0
    if isinstance(v, float) and (v == float('inf') or v == float('-inf')):
        return b'\x10' if negative else b'\x50'
    if isinstance(v, int):
        bits = bin(abs(v))[2:]
        exponent = len(bits) - 1
    else:
        raw = ''.join('{:08b}'.format(b) for b in struct.pack('>d', v))
        biased = int(raw[1:12], 2)
        fraction = raw[12:]
        if biased == 0:
            bits = fraction.lstrip('0')
            exponent = len(bits) - 1075
        else:
            bits = '1' + fraction
            exponent = biased - 1023
    # Magnitude = significand * 2^(exponent-63); leading bit is always one.
    bits = bits.ljust(64, '0')
    magnitude = struct.pack('>H', exponent + 1074) + bytes(int(bits[i:i + 8], 2) for i in range(0, 64, 8))
    if negative:
        return b'\x20' + bytes(b ^ 0xFF for b in magnitude)
    return b'\x40' + magnitude


class OrderedKey:
    @staticmethod
    def value(value, collation=None):
        value = values.fold(values.normalize(value), values.collation(collation))
        t = values.type_of(value)
        if t == 'null':
            return b'\x10'
        if t in ('integer', 'real'):
            return b'\x20' + _number(value)
        if t == 'text':
            return b'\x30' + _bytes(value)
        return b'\x40' + _bytes(value.bytes)

    @staticmethod
    def tuple(vals, collations=()):
        if collations and len(vals) != len(collations):
            raise ValueError('O1 tuple/collation arity')
        out = b''
        for i, v in enumerate(vals):
            out += OrderedKey.value(v, collations[i] if i < len(collations) else None)
        return out

    @staticmethod
    def rowid(id_):
        return struct.pack('>Q', (id_ + (1 << 63)) & 0xFFFFFFFFFFFFFFFF)
