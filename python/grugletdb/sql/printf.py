"""printf()/format(), quote() and the rounding of round() as SQLite 3.40.1 does them (port of src/Sql/SqlPrintf.php).

Text is bytes. Digits are computed in x86-64 long double arithmetic, see extended.py.
"""
import math
import struct

from . import extended as ext
from . import values
from .values import Blob, SqlError

LIMIT = 16777216
SQLITE_LENGTH = 1000000000
ROUND = [5.0e-01, 5.0e-02, 5.0e-03, 5.0e-04, 5.0e-05, 5.0e-06, 5.0e-07, 5.0e-08, 5.0e-09, 5.0e-10]
DIGITS = b'0123456789'


def _c_string(s):
    end = s.find(b'\0')
    return s if end < 0 else s[:end]


def _int32(v):
    v &= 0xFFFFFFFF
    return v - 0x100000000 if v >= 0x80000000 else v


def _bounded(digits):
    v = 0
    for d in digits:
        v = (v * 10 + (d - 48)) & 0x7FFFFFFF
    return v


def _bytes_of(s, count):
    n = len(s)
    at = 0
    while count > 0 and at < n:
        c = s[at]
        at += 1
        if c >= 0xC0:
            while at < n and (s[at] & 0xC0) == 0x80:
                at += 1
        count -= 1
    return at


def _spn(s, chars, start):
    i = start
    while i < len(s) and s[i] in chars:
        i += 1
    return i - start


def _continuations(text):
    return sum(1 for b in text if 0x80 <= b <= 0xBF)


class _Args:
    def __init__(self, args):
        self.args = args
        self.used = 0

    def _next(self):
        v = self.args[self.used]
        self.used += 1
        return v

    def int(self):
        if self.used >= len(self.args):
            return 0
        r = values.cast(self._next(), 'INTEGER')
        return 0 if r is None else r

    def real(self):
        if self.used >= len(self.args):
            return 0.0
        r = values.cast(self._next(), 'REAL')
        return 0.0 if r is None else r

    def text(self):
        if self.used >= len(self.args):
            return None
        return values.text(self._next())


def format(fmt, args):
    """None when nothing at all was written, as the SQL function answers."""
    fmt = _c_string(fmt)
    a = _Args(args)
    out = None

    def add(b):
        nonlocal out
        out = (out or b'') + b

    n = len(fmt)
    i = 0
    while i < n:
        if fmt[i:i + 1] != b'%':
            run = fmt.find(b'%', i)
            run = (n if run < 0 else run) - i
            add(fmt[i:i + run])
            i += run
            if i >= n:
                break
        i += 1
        if i >= n:
            add(b'%')
            break
        left = alt = alt2 = zero = comma = False
        prefix = b''
        width = 0
        precision = -1
        while i < n:
            c = fmt[i:i + 1]
            if c == b'-':
                left = True
            elif c == b'+':
                prefix = b'+'
            elif c == b' ':
                prefix = b' '
            elif c == b'#':
                alt = True
            elif c == b'!':
                alt2 = True
            elif c == b'0':
                zero = True
            elif c == b',':
                comma = True
            elif c == b'l':
                i += 1
                if fmt[i:i + 1] == b'l':
                    i += 1
                break
            elif b'1' <= c <= b'9':
                k = _spn(fmt, DIGITS, i)
                width = _bounded(fmt[i:i + k])
                i += k
                nxt = fmt[i:i + 1]
                if nxt != b'.' and nxt != b'l':
                    break
                i -= 1
            elif c == b'*':
                width = _int32(a.int())
                if width < 0:
                    left = True
                    width = -width if width >= -2147483647 else 0
                nxt = fmt[i + 1:i + 2]
                if nxt != b'.' and nxt != b'l':
                    i += 1
                    break
            elif c == b'.':
                i += 1
                if fmt[i:i + 1] == b'*':
                    precision = _int32(a.int())
                    if precision < 0:
                        precision = -precision if precision >= -2147483647 else -1
                    i += 1
                else:
                    k = _spn(fmt, DIGITS, min(i, n))
                    precision = _bounded(fmt[i:i + k])
                    i += k
                if fmt[i:i + 1] != b'l':
                    break
                i -= 1
            else:
                break
            i += 1
        c = fmt[i:i + 1]
        if c != b'' and c in b'dirouxXpfeEgGcsqQwz%':
            if len(out or b'') + width >= SQLITE_LENGTH:
                return None
            if precision >= SQLITE_LENGTH - 10 and c in b'dirouxXpc':
                return None
            if ((width > 100000 or precision > 100000) and c in b'dirouxXpfeEgGc'
                    and (width > 100000 or alt or (c != b'g' and c != b'G'))):
                raise SqlError('printf width too large')
        characters = False
        if c != b'' and c in b'dirouxXp':
            text = _integer(c, a.int(), prefix, width, precision, alt, zero, comma)
        elif c != b'' and c in b'feEgG':
            text = _real(c, a.real(), prefix, width, precision, left, alt, alt2, zero)
        elif c == b'%':
            text = b'%'
        elif c == b'n':
            text = b''
            width = 0
        elif c == b'c':
            s = a.text() or b''
            one = b'\0' if s == b'' else s[0:1]
            if (one[0] & 0xC0) == 0xC0:
                k = 1
                while k < 4 and k < len(s) and (s[k] & 0xC0) == 0x80:
                    one += s[k:k + 1]
                    k += 1
            if precision > 1:
                width -= precision - 1
                if width > 1 and not left:
                    add(b' ' * (width - 1))
                    width = 0
                add(one * (precision - 1))
            text = one
            characters = True
        elif c == b's' or c == b'z':
            text = _c_string(a.text() or b'')
            if precision >= 0:
                text = text[:_bytes_of(text, precision) if alt2 else precision]
            characters = alt2
        elif c == b'q' or c == b'Q' or c == b'w':
            s = a.text()
            null = s is None
            s = (b'NULL' if c == b'Q' else b'(NULL)') if null else _c_string(s)
            if precision >= 0:
                s = s[:_bytes_of(s, precision) if alt2 else precision]
            quote = b'"' if c == b'w' else b"'"
            text = s.replace(quote, quote + quote)
            if c == b'Q' and not null:
                text = b"'" + text + b"'"
            characters = alt2
        else:
            return out
        if characters and width > 0:
            width += _continuations(text)
        fill = width - len(text)
        if fill > 100000:
            raise SqlError('printf width too large')
        if fill > 0:
            text = text + b' ' * fill if left else b' ' * fill + text
        add(text)
        if len(out) > LIMIT:
            raise SqlError('SQL value byte limit')
        i += 1
    return out


def round(v, decimals):
    if v < -4503599627370496.0 or v > 4503599627370496.0:
        return v
    if v != v:
        return 0.0  # PHP: (float)(int)NAN, and (float)"NaN" is 0
    decimals = max(0, min(30, decimals))
    if decimals == 0:
        return float(int(v + (-0.5 if v < 0 else 0.5)))
    if _plain(abs(v), decimals):
        return float('%.*f' % (decimals, v or 0.0))  # PHP sprintf prints -0.0 without its sign
    return float(format(b'%.*f', [decimals, v]))


def _plain(v, decimals):
    """True when C rounds v >= 0 to these decimals as SQLite does, so the slow arithmetic is not needed."""
    if decimals > 30 or not (v * 10.0 ** decimals < 1e11):
        return False
    cut = ('%.*f' % (decimals + 4, v))[-4:]
    return cut < '4998' or cut > '5001'


def quote(v):
    if v is None:
        return b'NULL'
    if isinstance(v, Blob):
        return b"X'" + v.bytes.hex().upper().encode() + b"'"
    if isinstance(v, bytes):
        return b"'" + _c_string(v).replace(b"'", b"''") + b"'"
    if isinstance(v, int):
        return str(v).encode()
    short = format(b'%!.15g', [v])
    return short if math.isinf(v) or float(short) == v else format(b'%!.20e', [v])


def _integer(c, v, prefix, width, precision, alt, zero, comma):
    if c in b'dir':
        if v < 0:
            prefix = b'-'
        digits = str(abs(v)).encode()
    else:
        prefix = b''
        u = v & 0xFFFFFFFFFFFFFFFF
        digits = {b'u': b'%d', b'x': b'%x', b'X': b'%X', b'o': b'%o', b'p': b'%X'}[c] % u
    if v == 0:
        alt = False
    if c == b'r':
        magnitude = abs(v) % 100
        last = magnitude % 10
        digits += [b'th', b'st', b'nd', b'rd'][0 if last >= 4 or magnitude // 10 == 1 else last]
    if zero and precision < width - len(prefix):
        precision = width - len(prefix)
    if precision > len(digits):
        digits = b'0' * (precision - len(digits)) + digits
    if comma and c in b'diu':
        rev = digits[::-1]
        digits = b','.join(rev[k:k + 3] for k in range(0, len(rev), 3))[::-1]
    lead = b''
    if alt:
        lead = {b'x': b'0x', b'X': b'0X', b'o': b'0', b'p': b'0x'}.get(c, b'')
    return lead + prefix + digits


def _zeros(body, sign, width, left, zero):
    if not zero or left or len(body) >= width:
        return body
    return body[:sign] + b'0' * (width - len(body)) + body[sign:]


def _real(c, v, prefix, width, precision, left, alt, alt2, zero):
    if math.isnan(v):
        return b'NaN'
    if precision < 0:
        precision = 6
    if v < 0.0:
        v = -v
        prefix = b'-'
    generic = c in b'gG'
    precision = min(precision, 100000000)
    if generic and precision > 0:
        precision -= 1
    at = precision & 0xFFF
    rounder = ROUND[at % 10]
    while at >= 10:
        rounder *= 1.0e-10
        at -= 10
    if generic and not alt:
        precision = min(precision, 400)
    if math.isinf(v):
        return prefix + b'Inf'
    if c == b'f' and not alt and not alt2 and _plain(v, precision):
        return _zeros(prefix + ('%.*f' % (precision, v)).encode(), len(prefix), width, left, zero)
    value = ext.from_double(v)
    if c == b'f':
        binary = ((struct.unpack('>q', struct.pack('>d', v))[0] >> 52) & 0x7FF) - 1023
        third = -((-binary) // 3) if binary < 0 else binary // 3
        if precision + third < 15:
            rounder = ext.to_double(ext.add(ext.from_double(rounder),
                                            ext.mul(value, ext.from_double(3e-16))))
        value = ext.add(value, ext.from_double(rounder))
    exp = 0
    if value[0] != 0:
        scale = ext.from_double(1.0)
        for factor, step in ((1e100, 100), (1e10, 10), (10.0, 1)):
            f = ext.from_double(factor)
            while exp <= 350 and ext.compare(value, ext.mul(f, scale)) >= 0:
                scale = ext.mul(scale, f)
                exp += step
        value = ext.div(value, scale)
        while ext.compare(value, ext.from_double(1e-8)) < 0:
            value = ext.mul(value, ext.from_double(1e8))
            exp -= 8
        while ext.compare(value, ext.from_double(1.0)) < 0:
            value = ext.mul(value, ext.from_double(10.0))
            exp -= 1
        if exp > 350:
            return prefix + b'Inf'
    if c != b'f':
        value = ext.add(value, ext.from_double(rounder))
        if ext.compare(value, ext.from_double(10.0)) >= 0:
            value = ext.mul(value, ext.from_double(0.1))
            exp += 1
    trim = alt2
    exponential = c in b'eE'
    if generic:
        trim = not alt
        if exp < -4 or exp > precision:
            exponential = True
        else:
            precision -= exp
    significant = 26 if alt2 else 16

    def digits(count):
        nonlocal value, significant
        out = b''
        while count > 0 and significant > 0:
            d, value = ext.digit(value)
            out += b'%d' % d
            count -= 1
            significant -= 1
        return out + b'0' * count if count > 0 else out

    whole = 0 if exponential else exp
    point = precision > 0 or alt or alt2
    body = prefix + (b'0' if whole < 0 else digits(whole + 1))
    if point:
        body += b'.'
    leading = max(0, -whole - 1)
    body += b'0' * leading + digits(precision - leading)
    if trim and point:
        body = body.rstrip(b'0')
        if body.endswith(b'.'):
            body = body + b'0' if alt2 else body[:-1]
    if exponential:
        body += (b'E' if c in b'EG' else b'e') + (b'-' if exp < 0 else b'+') + b'%02d' % abs(exp)
    return _zeros(body, len(prefix), width, left, zero)
