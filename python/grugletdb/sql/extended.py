"""x86-64 "long double" arithmetic for printf digits (port of src/Sql/Extended.php).

A value is (m, e) with m a 64-bit mantissa whose top bit is set and value = m * 2^(e - 63); zero is (0, 0).
Every operation rounds the exact result to 64 bits, half to even, as the FPU does.
"""
import math
import struct

ZERO = (0, 0)
TEN = (0xA000000000000000, 3)


def _round(n, exp, sticky=False):
    """The integer n times 2^exp, with `sticky` standing for non-zero bits below it."""
    if n == 0:
        return ZERO
    bl = n.bit_length()
    top = bl - 1
    if bl <= 64:
        return (n << (64 - bl), exp + top)
    shift = bl - 64
    m = n >> shift
    rest = n & ((1 << shift) - 1)
    half = 1 << (shift - 1)
    if rest & half:
        below = (rest & (half - 1)) != 0 or sticky
        if below or (m & 1):
            m += 1
            if m >> 64:
                m = 1 << 63
                top += 1
    return (m, exp + top)


def from_double(v):
    if not v > 0.0:
        return ZERO
    bits = struct.unpack('>Q', struct.pack('>d', v))[0]
    exp = (bits >> 52) & 0x7FF
    m = bits & 0xFFFFFFFFFFFFF
    if exp == 0:
        exp = 1
    else:
        m |= 1 << 52
    return _round(m, exp - 1075)


def to_double(a):
    m, e = a
    if m == 0:
        return 0.0
    top = m >> 11
    rest = m & 0x7FF
    if rest > 0x400 or (rest == 0x400 and top & 1):
        top += 1
    return math.ldexp(float(top), e - 52)


def compare(a, b):
    if a[0] == 0 or b[0] == 0:
        return (a[0] > b[0]) - (a[0] < b[0])
    x = (a[1], a[0])
    y = (b[1], b[0])
    return (x > y) - (x < y)


def mul(a, b):
    if a[0] == 0 or b[0] == 0:
        return ZERO
    return _round(a[0] * b[0], a[1] + b[1] - 126)


def add(a, b):
    if a[0] == 0:
        return b
    if b[0] == 0:
        return a
    if a[1] < b[1]:
        a, b = b, a
    d = a[1] - b[1]
    if d >= 65:
        return a
    return _round((a[0] << d) + b[0], b[1] - 63)


def div(a, b):
    if a[0] == 0 or b[0] == 0:
        return ZERO
    q, r = divmod(a[0] << 65, b[0])
    return _round(q, a[1] - b[1] - 65, r != 0)


def digit(a):
    """Splits off the integer part of a value below 2^31; returns (digit, ten times the rest)."""
    m, e = a
    d = 0
    if m != 0 and e >= 0:
        shift = 63 - e
        d = m >> shift
        frac = m & ((1 << shift) - 1)
        a = ZERO if frac == 0 else _round(frac, e - 63)
    if a[0] != 0:
        a = mul(a, TEN)
    return d, a
