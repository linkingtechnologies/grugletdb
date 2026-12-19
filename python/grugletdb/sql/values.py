"""SQL values and their conversions (port of src/Sql/Values.php).

NULL is None, INTEGER is int, REAL is float, TEXT is bytes and BLOB is Blob.
"""
import base64
import math
import re
import struct

INT_MIN = -(1 << 63)
INT_MAX = (1 << 63) - 1
TWO63 = 9223372036854775808.0


class SqlError(Exception):
    pass


class Blob:
    __slots__ = ('bytes',)

    def __init__(self, data):
        self.bytes = bytes(data)

    def __eq__(self, other):
        return isinstance(other, Blob) and other.bytes == self.bytes

    def __hash__(self):
        return hash(self.bytes)

    def __repr__(self):
        return 'Blob(%r)' % self.bytes


_WS = rb'[ \t\r\n\v\f]*'
_NUM = rb'([+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?)'
_PREFIX = re.compile(rb'\A' + _WS + _NUM)
_WHOLE = re.compile(rb'\A' + _WS + _NUM + _WS + rb'\Z')
_INTEGER_PREFIX = re.compile(rb'\A' + _WS + rb'([+-]?[0-9]+)')
_NEAR_HALF = re.compile(rb'\A-?\d\.\d{14}(?:499|500)')
_INT_TEXT = re.compile(rb'\A[+-]?[0-9]+\Z')


def lower(b):
    return b.lower()  # bytes.lower folds ASCII only, as PHP 8 strtolower


def upper(b):
    return b.upper()


def php_number(s):
    """`$s + 0` for a string already known to be numeric."""
    if _INT_TEXT.match(s):
        n = int(s)
        return n if INT_MIN <= n <= INT_MAX else float(n)
    return float(s)


def affinity(type_):
    t = ''.join(c.upper() if c < '\x80' else c for c in type_)  # ASCII-only, as PHP strtoupper
    if 'INT' in t:
        return 'INTEGER'
    if 'CHAR' in t or 'CLOB' in t or 'TEXT' in t:
        return 'TEXT'
    if t == '' or 'BLOB' in t:
        return 'BLOB'
    if 'REAL' in t or 'FLOA' in t or 'DOUB' in t:
        return 'REAL'
    return 'NUMERIC'


def type_of(v):
    if v is None:
        return 'null'
    if isinstance(v, bool):
        raise SqlError('Unsupported value type')
    if isinstance(v, int):
        return 'integer'
    if isinstance(v, float):
        return 'real'
    if isinstance(v, bytes):
        return 'text'
    if isinstance(v, Blob):
        return 'blob'
    raise SqlError('Unsupported value type')


def normalize(v):
    if isinstance(v, bool):
        return int(v)
    if isinstance(v, float) and math.isnan(v):
        return None
    type_of(v)
    return v


def text(v):
    if v is None:
        return None
    if isinstance(v, Blob):
        return v.bytes
    if isinstance(v, float):
        if math.isinf(v):
            return b'Inf' if v > 0 else b'-Inf'
        if v == 0.0:
            return b'0.0'
        if (abs(v) < 1e-8 or abs(v) >= 1e27
                or _NEAR_HALF.match(('%.17e' % v).encode())):
            from .printf import format as sql_format
            return sql_format(b'%!.15g', [v])
        s = ('%.15g' % v).lower()
        mantissa, _, exp = s.partition('e')
        if '.' not in mantissa:
            mantissa += '.0'
        if exp:
            e = int(exp)
            return ('%se%s%02d' % (mantissa, '-' if e < 0 else '+', abs(e))).encode()
        return mantissa.encode()
    if isinstance(v, bytes):
        return v
    return str(v).encode()


def _integral(v):
    return math.isfinite(v) and -TWO63 <= v < TWO63 and math.floor(v) == v


def number(v, prefix=False):
    if v is None:
        return None
    if isinstance(v, (int, float)):
        return v
    if isinstance(v, Blob):
        v = v.bytes
    if not isinstance(v, bytes):
        raise SqlError('Expected numeric value')
    m = (_PREFIX if prefix else _WHOLE).match(v)
    if not m:
        return 0 if prefix else None
    return php_number(m.group(1))


def apply(v, aff):
    if v is None or isinstance(v, Blob) or aff == 'BLOB':
        return v
    if aff == 'TEXT':
        return text(v)
    if isinstance(v, bytes):
        n = number(v)
        if n is None:
            return v
        v = n
    if aff == 'REAL':
        return float(v)
    if isinstance(v, float) and _integral(v):
        return int(v)
    return v


def _truncate(v):
    if math.isnan(v):
        return 0
    return int(v)


def cast(v, type_):
    if v is None:
        return None
    aff = affinity(type_)
    if aff == 'TEXT':
        return text(v)
    if aff == 'BLOB':
        return v if isinstance(v, Blob) else Blob(text(v))
    if aff == 'INTEGER':
        if isinstance(v, int):
            return v
        if isinstance(v, (bytes, Blob)):
            m = _INTEGER_PREFIX.match(text(v))
            if not m:
                return 0
            v = php_number(m.group(1))
        if isinstance(v, int):
            return v
        if v >= TWO63:
            return INT_MAX
        if v <= -TWO63:
            return INT_MIN
        return _truncate(v)
    if aff == 'REAL':
        return float(number(v, True))
    if isinstance(v, (int, float)):
        return v
    n = number(v, True)
    if isinstance(n, float) and _integral(n) and abs(n) < 2251799813685248.0:
        return int(n)
    return n


def integer_key(v):
    v = apply(v, 'INTEGER')
    if not isinstance(v, int):
        raise SqlError('Datatype mismatch: rowid must be integer')
    return v


def truth(v):
    if v is None:
        return None
    return 1 if number(v, True) != 0 else 0


def _rank(v):
    return {'null': 0, 'integer': 1, 'real': 1, 'text': 2, 'blob': 3}[type_of(v)]


def _cmp(a, b):
    return (a > b) - (a < b)


def compare(a, b):
    x = _rank(a)
    y = _rank(b)
    if x != y:
        return _cmp(x, y)
    if x == 0:
        return 0
    if x == 1:
        # Python compares int and float exactly, so no low bits are lost; PHP's <=> answers 1 for NaN.
        if a != a or b != b:
            return 1
        return _cmp(a, b)
    return _cmp(a.bytes if isinstance(a, Blob) else a, b.bytes if isinstance(b, Blob) else b)


def collation(name):
    if name is None:
        return None
    name = name.upper()
    if name not in ('BINARY', 'NOCASE', 'RTRIM'):
        raise SqlError('No such collation sequence: ' + name)
    return None if name == 'BINARY' else name


def fold(v, collation_):
    if collation_ is None or not isinstance(v, bytes):
        return v
    if collation_ == 'NOCASE':
        return lower(v)
    if collation_ == 'RTRIM':
        return v.rstrip(b' ')
    raise SqlError('No such collation sequence: ' + collation_)


def compare_with(a, b, collation_):
    if collation_ is None:
        return compare(a, b)
    return compare(fold(a, collation_), fold(b, collation_))


def compare_affinity(a, b, aa, ba):
    numeric = ('INTEGER', 'REAL', 'NUMERIC')
    if aa in numeric and ba not in numeric:
        b = apply(b, 'NUMERIC')
    elif ba in numeric and aa not in numeric:
        a = apply(a, 'NUMERIC')
    elif aa == 'TEXT' and ba is None:
        b = apply(b, 'TEXT')
    elif ba == 'TEXT' and aa is None:
        a = apply(a, 'TEXT')
    return a, b


def _hex_int(s):
    v = 0
    for c in s:
        v = ((v << 4) | int(c, 16)) & 0xFFFFFFFFFFFFFFFF
    return v - (1 << 64) if v >= 1 << 63 else v


def literal(kind, v):
    if kind == 'text':
        return v
    if kind == 'blob':
        return Blob(bytes.fromhex(v.decode()))
    if kind == 'real':
        return float(v)
    if kind == 'int':
        if lower(v).startswith(b'0x'):
            return _hex_int(v[2:].decode())
        return php_number(v)
    raise SqlError('Unknown literal')


def tag(v):
    t = type_of(v)
    if t == 'null':
        return ['n']
    if t == 'integer':
        return ['i', str(v)]
    if t == 'real':
        return ['r', struct.pack('>d', v).hex()]
    if t == 'text':
        return ['t', base64.b64encode(v).decode()]
    return ['b', base64.b64encode(v.bytes).decode()]


def untag(v):
    if v == ['n']:
        return None
    if not isinstance(v, list) or len(v) != 2 or not all(isinstance(x, str) for x in v):
        raise SqlError('Invalid stored value tag')
    t, raw = v
    if t == 'i':
        try:
            n = int(raw)
        except ValueError:
            raise SqlError('Invalid stored integer')
        if str(n) != raw or not INT_MIN <= n <= INT_MAX:
            raise SqlError('Invalid stored integer')
        return n
    if t == 'r':
        if len(raw) != 16 or any(c not in '0123456789abcdef' for c in raw):
            raise SqlError('Invalid stored real')
        return struct.unpack('>d', bytes.fromhex(raw))[0]
    if t in ('t', 'b'):
        try:
            data = base64.b64decode(raw, validate=True)
        except ValueError:
            raise SqlError('Invalid stored byte string')
        if base64.b64encode(data).decode() != raw:
            raise SqlError('Invalid stored byte string')
        return Blob(data) if t == 'b' else data
    raise SqlError('Unknown stored value type')


def encode_row(row):
    if len(row) > 2000:
        raise SqlError('Row field limit exceeded')
    out = bytearray(b'GRS1' + struct.pack('>H', len(row)))
    for v in row:
        v = normalize(v)
        t = type_of(v)
        size = {'null': 1, 'integer': 9, 'real': 9}.get(t)
        if size is None:
            size = 5 + len(v if t == 'text' else v.bytes)
        if size > 16777216 - len(out):
            raise SqlError('SQL row byte limit')
        if t == 'null':
            out += b'\0'
        elif t == 'integer':
            out += b'\1' + struct.pack('>q', v)
        elif t == 'real':
            out += b'\2' + struct.pack('>d', v)
        elif t == 'text':
            out += b'\3' + struct.pack('>I', len(v)) + v
        else:
            out += b'\4' + struct.pack('>I', len(v.bytes)) + v.bytes
    return bytes(out)


def decode_row(row):
    n = len(row)
    if n < 6 or row[:4] != b'GRS1':
        raise SqlError('Unsupported SQL row format')
    count = struct.unpack('>H', row[4:6])[0]
    if count > 2000:
        raise SqlError('Invalid SQL row field count')
    p = 6
    out = []
    unpack = struct.unpack_from
    for _ in range(count):
        if p >= n:
            raise SqlError('Truncated SQL row')
        t = row[p]
        p += 1
        if t == 0:
            out.append(None)
        elif t == 1 or t == 2:
            if n - p < 8:
                raise SqlError('Truncated SQL row')
            out.append(unpack('>q' if t == 1 else '>d', row, p)[0])
            p += 8
        elif t == 3 or t == 4:
            if n - p < 4:
                raise SqlError('Truncated SQL row')
            k = unpack('>I', row, p)[0]
            p += 4
            if k > n - p:
                raise SqlError('Truncated SQL row')
            v = row[p:p + k]
            p += k
            out.append(v if t == 3 else Blob(v))
        else:
            raise SqlError('Unknown SQL row tag')
    if p != n:
        raise SqlError('Trailing bytes in SQL row')
    return out
