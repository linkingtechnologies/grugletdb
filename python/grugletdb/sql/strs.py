"""String helpers: AST and catalog text is str (utf-8 surrogateescape); keys and TEXT values are bytes."""


def b(s):
    return s if isinstance(s, (bytes, bytearray)) else s.encode('utf-8', 'surrogateescape')


def s(x):
    return x.decode('utf-8', 'surrogateescape') if isinstance(x, (bytes, bytearray)) else x


_LOWER = {c: c + 32 for c in range(65, 91)}
_UPPER = {c: c - 32 for c in range(97, 123)}


def lc(x):
    """PHP strtolower (ASCII only)."""
    return x.translate(_LOWER)


def uc(x):
    """PHP strtoupper (ASCII only)."""
    return x.translate(_UPPER)
