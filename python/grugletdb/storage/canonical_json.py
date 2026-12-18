"""Canonical JSON encoder: byte-identical to PHP json_encode(JSON_UNESCAPED_SLASHES).

Rules (docs/STORAGE_FORMAT.md, "Canonical JSON"): no whitespace; object keys keep insertion order;
strings are UTF-8 with the escapes below; integers are decimal; an empty object is "[]";
floats use the shortest round-trip digits in PHP's layout (see float_text).
"""
import decimal
import math

_ESCAPES = {'"': '\\"', '\\': '\\\\', '\b': '\\b', '\f': '\\f', '\n': '\\n', '\r': '\\r', '\t': '\\t'}


class CanonicalError(ValueError):
    pass


def float_text(v):
    if not math.isfinite(v):
        raise CanonicalError('non-finite number')
    if v == 0:
        return '-0' if math.copysign(1.0, v) < 0 else '0'
    sign = '-' if v < 0 else ''
    # repr gives the shortest digits that round-trip; only the layout differs from PHP.
    sign_, dig, exp = decimal.Decimal(repr(abs(v))).as_tuple()
    digits = ''.join(map(str, dig)).rstrip('0')
    decpt = len(dig) + exp  # value = 0.DIGITS * 10**decpt
    if not digits:
        digits = '0'
    if decpt < -3 or decpt > 17:
        k = decpt - 1
        body = digits[0] + '.' + (digits[1:] or '0')
        return '%s%se%s%d' % (sign, body, '-' if k < 0 else '+', abs(k))
    if decpt <= 0:
        return sign + '0.' + '0' * (-decpt) + digits
    if len(digits) <= decpt:
        return sign + digits + '0' * (decpt - len(digits))
    return sign + digits[:decpt] + '.' + digits[decpt:]


def _string(s):
    try:
        s.encode('utf-8')
    except UnicodeEncodeError:
        raise CanonicalError('invalid UTF-8')
    out = ['"']
    for ch in s:
        c = ord(ch)
        if ch in _ESCAPES:
            out.append(_ESCAPES[ch])
        elif 0x20 <= c <= 0x7f:
            out.append(ch)
        elif c > 0xffff:
            c -= 0x10000
            out.append('\\u%04x\\u%04x' % (0xd800 | (c >> 10), 0xdc00 | (c & 0x3ff)))
        else:
            out.append('\\u%04x' % c)
    out.append('"')
    return ''.join(out)


def encode(v):
    if v is None:
        return 'null'
    if v is True:
        return 'true'
    if v is False:
        return 'false'
    if isinstance(v, int):
        return str(v)
    if isinstance(v, float):
        return float_text(v)
    if isinstance(v, str):
        return _string(v)
    if isinstance(v, (list, tuple)):
        return '[' + ','.join(encode(i) for i in v) + ']'
    if isinstance(v, dict):
        if not v:
            return '[]'
        return '{' + ','.join(_string(str(k)) + ':' + encode(i) for k, i in v.items()) + '}'
    raise CanonicalError('unsupported JSON value')


def encode_bytes(v):
    return encode(v).encode('ascii')
