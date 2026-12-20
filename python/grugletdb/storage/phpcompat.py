"""Small helpers that reproduce the exact behaviour of the PHP functions the remote code relies on."""
import json
import re


def base64_decode_strict(value):
    """PHP base64_decode($value, true): None where PHP returns false. Whitespace is skipped, padding is optional."""
    if isinstance(value, str):
        try:
            value = value.encode('latin-1')
        except UnicodeEncodeError:
            return None
    alphabet = b'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/'
    table = {c: i for i, c in enumerate(alphabet)}
    out = bytearray()
    acc = bits = n = padding = 0
    for ch in value:
        if ch == 0x3d:
            padding += 1
            continue
        if ch in (0x20, 0x09, 0x0d, 0x0a):
            continue
        v = table.get(ch)
        if v is None or padding:
            return None
        acc = (acc << 6) | v
        bits += 6
        n += 1
        if bits >= 8:
            bits -= 8
            out.append((acc >> bits) & 0xff)
            acc &= (1 << bits) - 1
    if n % 4 == 1 or (padding and (padding > 2 or (n + padding) % 4 != 0)):
        return None
    return bytes(out)


def _reject_constant(name):
    raise ValueError('constant ' + name)


def _depth_ok(value, depth, limit):
    stack = [(value, 1)]
    while stack:
        v, d = stack.pop()
        if isinstance(v, str):
            try:
                v.encode('utf-8')
            except UnicodeEncodeError:
                return False
        elif isinstance(v, (dict, list)):
            if d >= limit:
                return False
            for x in (v.keys() if isinstance(v, dict) else ()):
                try:
                    x.encode('utf-8')
                except UnicodeEncodeError:
                    return False
            stack.extend((x, d + 1) for x in (v.values() if isinstance(v, dict) else v))
    return True


def json_decode(data, depth=512):
    """PHP json_decode($data, true, $depth, JSON_THROW_ON_ERROR); raises ValueError where PHP throws."""
    try:
        text = data.decode('utf-8') if isinstance(data, (bytes, bytearray)) else data
        value = json.loads(text, parse_constant=_reject_constant)
    except (ValueError, RecursionError) as e:
        raise ValueError('JSON error') from e
    if not _depth_ok(value, 1, depth):
        raise ValueError('JSON error')
    return value


_DIM = (31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31)


def utc_timestamp(year, month, day, hour, minute, second):
    """Seconds since the epoch of a proleptic Gregorian UTC date; None where PHP DateTimeImmutable warns or fails."""
    leap = year % 4 == 0 and (year % 100 != 0 or year % 400 == 0)
    if not (1 <= month <= 12 and 1 <= day <= _DIM[month - 1] + (month == 2 and leap)
            and hour <= 23 and minute <= 59 and second <= 59):
        return None
    y = year - (month <= 2)
    era = y // 400
    yoe = y - era * 400
    doy = (153 * (month + (-3 if month > 2 else 9)) + 2) // 5 + day - 1
    doe = yoe * 365 + yoe // 4 - yoe // 100 + doy
    days = era * 146097 + doe - 719468
    return days * 86400 + hour * 3600 + minute * 60 + second


def is_php_int_key(key):
    """True when PHP turns this array key into an integer (canonical decimal within int64)."""
    return bool(re.fullmatch(r'0|-?[1-9][0-9]{0,18}', key)) and -(1 << 63) < int(key) < (1 << 63)
