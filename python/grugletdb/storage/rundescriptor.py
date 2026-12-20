"""Typed, validated form of one immutable run descriptor (src/RunDescriptor.php: BlockRef and RunDescriptor).

from_array is the single validator and rejects exactly what PHP rejects, with the same messages; to_array emits the
canonical key order. Bounds are lowercase hex of the raw key bytes.
"""
import re

from .phpcompat import base64_decode_strict
from .writer import StorageError, check_id

_INT64 = (-(1 << 63), (1 << 63) - 1)


def _is_int(v):
    return isinstance(v, int) and not isinstance(v, bool) and _INT64[0] <= v <= _INT64[1]


def valid_bound(hex_text):
    return (isinstance(hex_text, str) and len(hex_text) <= 2097152 and len(hex_text) % 2 == 0
            and re.fullmatch(r'[0-9a-f]*', hex_text) is not None)


def _check_id(v):
    try:
        check_id(v)
    except StorageError:
        raise StorageError('Invalid object id') from None


class BlockRef:
    def __init__(self, id, min, max, sha256=None, offset=None, length=None, pack_size=None):
        self.id, self.min, self.max, self.sha256 = id, min, max, sha256
        self.offset, self.length, self.pack_size = offset, length, pack_size

    @classmethod
    def from_array(cls, b, allow_packed):
        if (not isinstance(b, dict) or not isinstance(b.get('id'), str) or not isinstance(b.get('min'), str)
                or not isinstance(b.get('max'), str)):
            raise StorageError('Invalid block reference')
        _check_id(b['id'])
        if not valid_bound(b['min']) or not valid_bound(b['max']) or b['min'] > b['max']:
            raise StorageError('Block bounds mismatch')
        if 'sha256' in b:
            if not isinstance(b['sha256'], str) or b.get('offset') is None or b.get('length') is None:
                raise StorageError('Invalid block digest')
            _check_id(b['sha256'])
        if 'pack_size' in b and (b.get('sha256') is None or not _is_int(b['pack_size'])
                                 or b['pack_size'] < 8 or b['pack_size'] > 1048576):
            raise StorageError('Invalid pack size')
        if 'offset' in b or 'length' in b:
            o, n = b.get('offset'), b.get('length')
            if (not allow_packed or not _is_int(o) or not _is_int(n) or o < 4 or n < 4 or o > 1048576
                    or n > 1048576 - o or (b.get('pack_size') is not None and o + n > b['pack_size'])):
                raise StorageError('Invalid packed block reference')
        return cls(b['id'], b['min'], b['max'], b.get('sha256'), b.get('offset'), b.get('length'), b.get('pack_size'))

    def is_packed(self):
        return self.offset is not None or self.length is not None

    def to_array(self):
        a = {'min': self.min, 'max': self.max}
        if self.offset is not None:
            a['offset'] = self.offset
        if self.length is not None:
            a['length'] = self.length
        if self.sha256 is not None:
            a['sha256'] = self.sha256
        a['id'] = self.id
        if self.pack_size is not None:
            a['pack_size'] = self.pack_size
        return a


class RunDescriptor:
    def __init__(self, min, max, blocks, bloom, count):
        self.min, self.max, self.blocks, self.bloom, self.count = min, max, blocks, bloom, count

    valid_bound = staticmethod(valid_bound)

    @classmethod
    def from_array(cls, r, allow_packed):
        if (not isinstance(r, dict) or '_ref' in r or not isinstance(r.get('blocks'), list) or not r['blocks']
                or not isinstance(r.get('min'), str) or not isinstance(r.get('max'), str)
                or not isinstance(r.get('bloom'), str) or not _is_int(r.get('count')) or r['count'] < 1):
            raise StorageError('Invalid immutable run descriptor')
        if (not valid_bound(r['min']) or not valid_bound(r['max']) or r['min'] > r['max']
                or len(r['bloom'].encode('utf-8')) > 1398104):
            raise StorageError('Invalid run bounds or bloom')
        bits = base64_decode_strict(r['bloom'])
        if bits is None or len(bits) < 8 or len(bits) > 1048576:
            raise StorageError('Invalid bloom')
        blocks, previous = [], None
        for b in r['blocks']:
            if not isinstance(b, (dict, list)):
                raise StorageError('Invalid block reference')
            block = BlockRef.from_array(b, allow_packed)
            if previous is not None and previous >= block.min:
                raise StorageError('Block bounds mismatch')
            previous = block.max
            blocks.append(block)
        if blocks[0].min != r['min'] or previous != r['max'] or len(blocks) > r['count']:
            raise StorageError('Run bounds/count mismatch (Block bounds)')
        return cls(r['min'], r['max'], blocks, r['bloom'], r['count'])

    def is_packed(self):
        return any(b.is_packed() for b in self.blocks)

    def to_array(self):
        return {'min': self.min, 'max': self.max, 'blocks': [b.to_array() for b in self.blocks],
                'bloom': self.bloom, 'count': self.count}
