# SPDX-License-Identifier: LGPL-3.0-only
"""grugletdb-csv-v1: the CSV dialect of the export (port of src/Csv.php; both must produce identical bytes).

RFC 4180 CSV, UTF-8 (TEXT bytes are written as they are), LF line ends, with SQL values that survive a round trip:
NULL is an unquoted empty field, INTEGER a signed 64 bit decimal, REAL the shortest round-trip decimal that always has a
"." or an exponent (format_real), BLOB x'lowercase hex' unquoted, TEXT quoted whenever CSV needs it or whenever it could
read as a non-text value. Values are None, int, float, bytes (TEXT; str is encoded as UTF-8) and sql.values.Blob.
"""
import hashlib
import io
import math
import re

from .sql.values import Blob

FORMAT = 'grugletdb-csv-v1'


class CsvError(ValueError):
    pass


_REAL = re.compile(rb'\A([0-9])(?:\.([0-9]+))?e([+-][0-9]+)\Z')
_NEEDS = re.compile(rb'[,"\r\n]')
_NONTEXT = re.compile(rb"\A(?:[+-]?[0-9.]|[xX]')")
_INT = re.compile(rb'\A(?:0|-?[1-9][0-9]*)\Z')
_REALTEXT = re.compile(rb'\A-?[0-9]+\.[0-9]+(?:e[+-][0-9]+)?\Z')
_BLOB = re.compile(rb"\Ax'((?:[0-9a-f]{2})*)'\Z")


def format_real(v):
    """The shortest decimal text that reads back as the same binary64, in one layout for every runtime."""
    if math.isnan(v) or math.isinf(v):
        raise CsvError('NaN and infinity cannot be stored')
    negative = math.copysign(1.0, v) < 0
    a = abs(v)
    if a == 0.0:
        return '-0.0' if negative else '0.0'
    s = ''
    for p in range(17):
        s = '%.*e' % (p, a)
        if float(s) == a:
            break
    m = _REAL.match(s.encode('ascii'))
    if m is None:
        raise CsvError('Real format')
    digits = (m.group(1) + (m.group(2) or b'')).decode('ascii').rstrip('0')
    x = int(m.group(3))
    n = len(digits)
    if -4 <= x <= 16:
        if x >= 0:
            text = digits + '0' * (x + 1 - n) + '.0' if n <= x + 1 else digits[:x + 1] + '.' + digits[x + 1:]
        else:
            text = '0.' + '0' * (-x - 1) + digits
    else:
        text = digits[0] + '.' + (digits[1:] if n > 1 else '0') + 'e' + ('-' if x < 0 else '+') + str(abs(x))
    return ('-' if negative else '') + text


def encode_field(v):
    if v is None:
        return b''
    if isinstance(v, bool):
        raise CsvError('Unsupported value')
    if isinstance(v, int):
        if not -(1 << 63) <= v < 1 << 63:
            raise CsvError('Integer out of range')
        return str(v).encode('ascii')
    if isinstance(v, float):
        return format_real(v).encode('ascii')
    if isinstance(v, Blob):
        return b"x'" + v.bytes.hex().encode('ascii') + b"'"
    if isinstance(v, str):
        v = v.encode('utf-8')
    if not isinstance(v, (bytes, bytearray)):
        raise CsvError('Unsupported value')
    v = bytes(v)
    if v == b'' or _NEEDS.search(v) or v[:1] == b' ' or v[-1:] == b' ' or _NONTEXT.match(v):
        return b'"' + v.replace(b'"', b'""') + b'"'
    return v


def encode_row(values):
    """One record including its line feed."""
    return b','.join(encode_field(v) for v in values) + b'\n'


def _unquoted(f):
    if f == b'':
        return None
    if _INT.match(f):
        n = int(f)
        if not -(1 << 63) <= n < 1 << 63:
            raise CsvError('Integer out of range: ' + f.decode('ascii'))
        return n
    if _REALTEXT.match(f):
        r = float(f)
        if math.isinf(r):
            raise CsvError('Real out of range: ' + f.decode('ascii'))
        return r
    m = _BLOB.match(f)
    if m:
        return Blob(bytes.fromhex(m.group(1).decode('ascii')))
    if _NONTEXT.match(f) or b'"' in f or b'\r' in f or f[:1] == b' ' or f[-1:] == b' ':
        raise CsvError('Malformed unquoted field')
    return f


def parse_record(rec):
    """Fields of one record without its line feed."""
    fields, n, p = [], len(rec), 0
    while True:
        if p < n and rec[p:p + 1] == b'"':
            buf = []
            p += 1
            while True:
                q = rec.find(b'"', p)
                if q < 0:
                    raise CsvError('Unterminated quoted field')
                buf.append(rec[p:q])
                if q + 1 < n and rec[q + 1:q + 2] == b'"':
                    buf.append(b'"')
                    p = q + 2
                    continue
                p = q + 1
                break
            fields.append(b''.join(buf))
            if p == n:
                break
            if rec[p:p + 1] != b',':
                raise CsvError('Text after closing quote')
            p += 1
        else:
            q = rec.find(b',', p)
            fields.append(_unquoted(rec[p:] if q < 0 else rec[p:q]))
            if q < 0:
                break
            p = q + 1
    return fields


def decode(data):
    """All records of a bytes object."""
    return list(CsvReader(io.BytesIO(data)))


class CsvWriter:
    def __init__(self, stream, hash=False):
        self.stream, self.rows = stream, 0
        self._ctx = hashlib.sha256() if hash else None

    def write_row(self, values):
        line = encode_row(values)
        if self._ctx is not None:
            self._ctx.update(line)
        self.stream.write(line)
        self.rows += 1

    def sha256(self):
        """SHA-256 of everything written so far (only with hash=True)."""
        return self._ctx.hexdigest()


class CsvReader:
    """Streaming reader over a binary file object; iterating yields one list of fields per record."""

    def __init__(self, stream):
        self.stream = stream

    def read_row(self):
        """The next record, or None at the end. A record without a final line feed is accepted."""
        line = self.stream.readline()
        if not line:
            return None
        quotes = line.count(b'"')
        while quotes % 2 == 1:
            more = self.stream.readline()
            if not more:
                raise CsvError('Unterminated quoted field')
            quotes += more.count(b'"')
            line += more
        if line.endswith(b'\n'):
            line = line[:-1]
        return parse_record(line)

    def __iter__(self):
        while True:
            row = self.read_row()
            if row is None:
                return
            yield row
