"""date(), time(), datetime(), julianday(), unixepoch() and strftime() (port of src/Sql/SqlDate.php).

Arguments are SQL values (None, int, float, bytes, Blob); text results are bytes. A time value is a count of
milliseconds since the Julian-day epoch. `now` is the fixed clock (SqlDate::$now) and `timezone` stands for the
PHP default time zone (date.timezone) that 'localtime' and 'utc' use.
"""
import copy
import datetime as _dt
import math
import time as _time

from . import values
from .printf import format as _sql_format

MAX_JD = 464269060799999
UNIX_EPOCH_MS = 210866760000000
_UNITS = {
    b'second': (4.6427e+14, 1.0),
    b'minute': (7.7379e+12, 60.0),
    b'hour': (1.2897e+11, 3600.0),
    b'day': (5373485.0, 86400.0),
    b'month': (176546.0, 2592000.0),
    b'year': (14713.0, 31536000.0),
}
_SPACE = b' \t\n\v\f\r'

now = None
timezone = 'UTC'


def _now():
    global now
    if now is None:
        now = int(_time.time() * 1000.0) + UNIX_EPOCH_MS
    return now


def _idiv(a, b):
    # PHP intdiv truncates toward zero.
    q = abs(a) // abs(b)
    return q if (a >= 0) == (b >= 0) else -q


def _mod(a, b):
    return a - _idiv(a, b) * b


def _int(f):
    # PHP (int) of a float: truncation, 0 for NaN/Inf, modulo 2^64 when out of range.
    if math.isnan(f) or math.isinf(f):
        return 0
    n = int(f)
    if -(1 << 63) <= n < (1 << 63):
        return n
    n &= (1 << 64) - 1
    return n - (1 << 64) if n >= (1 << 63) else n


def _checked(n):
    # Assigning an out-of-range result to an `int` property is a TypeError in PHP.
    if not -(1 << 63) <= n < (1 << 63):
        raise TypeError('integer overflow')
    return n


def _ch(z, i):
    return z[i:i + 1]


def _digit(c):
    return len(c) == 1 and b'0' <= c <= b'9'


def _is_space(c):
    return c != b'' and c in _SPACE


def _digits(z, at, n, lo, hi):
    part = z[at:at + n]
    if len(part) != n or not part.isdigit() or not part.isascii():
        return None
    v = int(part)
    return None if v < lo or v > hi else v


def _whole_number(z):
    m = values._WHOLE.match(z)
    return None if m is None else float(m.group(1))


def _ci(a, b):
    return a.lower() == b


class _Date:
    __slots__ = ('jd', 'y', 'mo', 'd', 'h', 'mi', 's', 'tz', 'valid_jd', 'valid_ymd', 'valid_hms', 'valid_tz',
                 'raw_s', 'error', 'tz_set')

    def __init__(self):
        self.jd = self.y = self.mo = self.d = self.h = self.mi = self.tz = 0
        self.s = 0.0
        self.valid_jd = self.valid_ymd = self.valid_hms = self.valid_tz = self.raw_s = False
        self.error = self.tz_set = False

    def reset(self):
        self.jd = self.y = self.mo = self.d = self.h = self.mi = self.tz = 0
        self.s = 0.0
        self.valid_jd = self.valid_ymd = self.valid_hms = self.valid_tz = self.raw_s = False
        self.error = self.tz_set = False

    def set_raw(self, r):
        self.s = r
        self.raw_s = True
        if 0.0 <= r < 5373484.5:
            self.jd = _int(r * 86400000.0 + 0.5)
            self.valid_jd = True

    def parse_date_or_time(self, z):
        if self.parse_ymd(z):
            return True
        self.reset()
        if self.parse_hms(z, 0):
            return True
        self.reset()
        if _ci(z, b'now'):
            self.jd = _now()
            self.valid_jd = True
            return True
        n = _whole_number(z)
        if n is not None:
            self.set_raw(n)
            return True
        return False

    def parse_ymd(self, z):
        neg = False
        at = 0
        if _ch(z, 0) == b'-':
            neg = True
            at = 1
        y = _digits(z, at, 4, 0, 14712)
        m = None if y is None or _ch(z, at + 4) != b'-' else _digits(z, at + 5, 2, 1, 12)
        d = None if m is None or _ch(z, at + 7) != b'-' else _digits(z, at + 8, 2, 1, 31)
        if d is None:
            return False
        at += 10
        while at < len(z) and (_is_space(_ch(z, at)) or _ch(z, at) == b'T'):
            at += 1
        if self.parse_hms(z, at):
            pass
        elif at >= len(z):
            self.valid_hms = False
        else:
            return False
        self.valid_jd = False
        self.valid_ymd = True
        self.y = -y if neg else y
        self.mo = m
        self.d = d
        if self.valid_tz:
            self.compute_jd()
        return True

    def parse_hms(self, z, at):
        h = _digits(z, at, 2, 0, 24)
        m = None if h is None or _ch(z, at + 2) != b':' else _digits(z, at + 3, 2, 0, 59)
        if m is None:
            return False
        at += 5
        s = 0
        ms = 0.0
        if _ch(z, at) == b':':
            s = _digits(z, at + 1, 2, 0, 59)
            if s is None:
                return False
            at += 3
            if _ch(z, at) == b'.' and _digit(_ch(z, at + 1)):
                scale = 1.0
                at += 1
                while at < len(z) and _digit(_ch(z, at)):
                    ms = ms * 10.0 + (z[at] - 48)
                    scale *= 10.0
                    at += 1
                ms /= scale
        self.valid_jd = False
        self.raw_s = False
        self.valid_hms = True
        self.h = h
        self.mi = m
        self.s = s + ms
        if not self.parse_timezone(z, at):
            return False
        self.valid_tz = self.tz != 0
        return True

    def parse_timezone(self, z, at):
        while at < len(z) and _is_space(_ch(z, at)):
            at += 1
        self.tz = 0
        c = _ch(z, at)
        if c == b'':
            return True
        if c == b'-' or c == b'+':
            sign = -1 if c == b'-' else 1
            hr = _digits(z, at + 1, 2, 0, 14)
            mn = None if hr is None or _ch(z, at + 3) != b':' else _digits(z, at + 4, 2, 0, 59)
            if mn is None:
                return False
            at += 6
            self.tz = sign * (mn + hr * 60)
        elif c == b'Z' or c == b'z':
            at += 1
        else:
            return False
        while at < len(z) and _is_space(_ch(z, at)):
            at += 1
        self.tz_set = True
        return at >= len(z)

    def compute_jd(self):
        if self.valid_jd:
            return
        if self.valid_ymd:
            y, m, d = self.y, self.mo, self.d
        else:
            y, m, d = 2000, 1, 1
        if y < -4713 or y > 9999 or self.raw_s:
            self.fail()
            return
        if m <= 2:
            y -= 1
            m += 12
        a = _idiv(y, 100)
        b = 2 - a + _idiv(a, 4)
        x1 = _idiv(36525 * (y + 4716), 100)
        x2 = _idiv(306001 * (m + 1), 10000)
        self.jd = _int((x1 + x2 + d + b - 1524.5) * 86400000)
        self.valid_jd = True
        if self.valid_hms:
            self.jd = _checked(self.jd + self.h * 3600000 + self.mi * 60000 + _int(self.s * 1000 + 0.5))
            if self.valid_tz:
                self.jd -= self.tz * 60000
                self.valid_ymd = self.valid_hms = self.valid_tz = False

    def fail(self):
        self.reset()
        self.error = True

    def compute_ymd(self):
        if self.valid_ymd:
            return
        if not self.valid_jd:
            self.y = 2000
            self.mo = 1
            self.d = 1
        elif self.jd < 0 or self.jd > MAX_JD:
            self.fail()
            return
        else:
            z = _idiv(self.jd + 43200000, 86400000)
            a = _int((z - 1867216.25) / 36524.25)
            a = z + 1 + a - _idiv(a, 4)
            b = a + 1524
            c = _int((b - 122.1) / 365.25)
            d = _idiv(36525 * (c & 32767), 100)
            e = _int((b - d) / 30.6001)
            x1 = _int(30.6001 * e)
            self.d = b - d - x1
            self.mo = e - 1 if e < 14 else e - 13
            self.y = c - 4716 if self.mo > 2 else c - 4715
        self.valid_ymd = True

    def compute_hms(self):
        if self.valid_hms:
            return
        self.compute_jd()
        ms = _mod(self.jd + 43200000, 86400000)
        self.s = ms / 1000.0
        s = _int(self.s)
        self.s -= s
        self.h = _idiv(s, 3600)
        s -= self.h * 3600
        self.mi = _idiv(s, 60)
        self.s += s - self.mi * 60
        self.raw_s = False
        self.valid_hms = True

    def compute_ymd_hms(self):
        self.compute_ymd()
        self.compute_hms()

    def clear_fields(self):
        self.valid_ymd = self.valid_hms = self.valid_tz = False

    def to_localtime(self):
        self.compute_jd()
        diff = 0
        jd = self.jd
        if jd < UNIX_EPOCH_MS or jd > 213014145600000:
            x = copy.copy(self)
            x.compute_ymd_hms()
            diff = (2000 + _mod(x.y, 4)) - x.y
            x.y += diff
            x.valid_jd = False
            x.compute_jd()
            jd = x.jd
        ts = _idiv(jd, 1000) - 21086676 * 10000
        utc = _dt.datetime(1970, 1, 1, tzinfo=_dt.timezone.utc) + _dt.timedelta(seconds=ts)
        if timezone == 'UTC':
            local = utc
        else:
            from zoneinfo import ZoneInfo
            local = utc.astimezone(ZoneInfo(timezone))
        self.y = local.year - diff
        self.mo = local.month
        self.d = local.day
        self.h = local.hour
        self.mi = local.minute
        self.s = local.second + _mod(self.jd, 1000) * 0.001
        self.valid_ymd = self.valid_hms = True
        self.valid_jd = self.raw_s = self.valid_tz = self.error = False

    def to_utc(self):
        if self.tz_set:
            return
        self.compute_jd()
        guess = original = self.jd
        error = count = 0
        while True:
            new = _Date()
            guess -= error
            new.jd = guess
            new.valid_jd = True
            new.to_localtime()
            new.compute_jd()
            error = (new.jd - original) & 0xffffffff
            if error >= 0x80000000:
                error -= 0x100000000
            again = error != 0 and count < 3
            count += 1
            if not again:
                break
        self.reset()
        self.jd = guess
        self.valid_jd = True
        self.tz_set = True

    def set_unix(self, seconds):
        self.clear_fields()
        self.jd = _int(seconds * 1000.0 + 210866760000000.0 + 0.5)
        self.valid_jd = True
        self.raw_s = False

    def modifier(self, z, at):
        first = _ch(z, 0).lower()
        if first == b'a':
            if not _ci(z, b'auto') or at > 1:
                return False
            if not self.raw_s or self.valid_jd:
                self.raw_s = False
            elif -210866760000.0 <= self.s <= 253402300799.0:
                self.set_unix(self.s)
            else:
                return False
            return True
        if first == b'j':
            if not _ci(z, b'julianday') or at > 1 or not self.valid_jd or not self.raw_s:
                return False
            self.raw_s = False
            return True
        if first == b'l':
            if not _ci(z, b'localtime'):
                return False
            self.to_localtime()
            return True
        if first == b'u':
            if _ci(z, b'unixepoch') and self.raw_s:
                r = self.s * 1000.0 + 210866760000000.0
                if at > 1 or not (0.0 <= r < 464269060800000.0):
                    return False
                self.set_unix(self.s)
                return True
            if not _ci(z, b'utc'):
                return False
            self.to_utc()
            return True
        if first == b'w':
            if z[:8].lower() != b'weekday ':
                return False
            r = _whole_number(z[8:])
            if r is None or r < 0.0 or r >= 7.0 or float(_int(r)) != r:
                return False
            n = _int(r)
            self.compute_ymd_hms()
            self.valid_tz = False
            self.valid_jd = False
            self.compute_jd()
            day = _mod(_idiv(self.jd + 129600000, 86400000), 7)
            if day > n:
                day -= 7
            self.jd = _checked(self.jd + (n - day) * 86400000)
            self.clear_fields()
            return True
        if first == b's':
            if z[:9].lower() != b'start of ':
                return False
            if not self.valid_jd and not self.valid_ymd and not self.valid_hms:
                return False
            unit = z[9:].lower()
            self.compute_ymd()
            self.valid_hms = True
            self.h = self.mi = 0
            self.s = 0.0
            self.raw_s = False
            self.valid_tz = False
            self.valid_jd = False
            if unit == b'month':
                self.d = 1
            elif unit == b'year':
                self.mo = 1
                self.d = 1
            elif unit != b'day':
                return False
            return True
        if first == b'+' or first == b'-' or _digit(first):
            return self.shift(z)
        return False

    def shift(self, z):
        n = 1
        length = len(z)
        while n < length and _ch(z, n) != b':' and not _is_space(_ch(z, n)):
            n += 1
        r = _whole_number(z[:n])
        if r is None:
            return False
        if _ch(z, n) == b':':
            at = 0 if _digit(_ch(z, 0)) else 1
            t = _Date()
            if not t.parse_hms(z, at):
                return False
            t.compute_jd()
            t.jd -= 43200000
            t.jd -= _idiv(t.jd, 86400000) * 86400000
            if _ch(z, 0) == b'-':
                t.jd = -t.jd
            self.compute_jd()
            self.clear_fields()
            self.jd = _checked(self.jd + t.jd)
            return True
        rest = z[n:].lstrip(_SPACE)
        m = len(rest)
        if m > 10 or m < 3:
            return False
        if rest[m - 1:m].lower() == b's':
            m -= 1
        unit = rest[:m].lower()
        self.compute_jd()
        if unit not in _UNITS:
            self.clear_fields()
            return False
        limit, seconds = _UNITS[unit]
        if not (-limit < r < limit):
            self.clear_fields()
            return False
        rounder = -0.5 if r < 0 else 0.5
        if unit == b'month':
            self.compute_ymd_hms()
            self.mo += _int(r)
            x = _idiv(self.mo - 1, 12) if self.mo > 0 else _idiv(self.mo - 12, 12)
            self.y += x
            self.mo -= x * 12
            self.valid_jd = False
            r -= _int(r)
        elif unit == b'year':
            self.compute_ymd_hms()
            self.y += _int(r)
            self.valid_jd = False
            r -= _int(r)
        self.compute_jd()
        self.jd = _checked(self.jd + _int(r * 1000.0 * seconds + rounder))
        self.clear_fields()
        return True

    def ymd(self):
        return b'%s%04d-%02d-%02d' % (b'-' if self.y < 0 else b'', abs(self.y), self.mo, self.d)


def _parse(args):
    p = _Date()
    if not args:
        p.jd = _now()
        p.valid_jd = True
    else:
        v = args[0]
        if isinstance(v, (int, float)):
            p.set_raw(float(v))
        else:
            if v is None:
                return None
            if not p.parse_date_or_time(values.text(v)):
                return None
        for at, m in enumerate(args[1:]):
            if m is None or not p.modifier(values.text(m), at + 1):
                return None
    p.compute_jd()
    if p.error or p.jd < 0 or p.jd > MAX_JD:
        return None
    return p


def date(args):
    x = _parse(args)
    if x is None:
        return None
    x.compute_ymd()
    return None if x.error else x.ymd()


def time(args):
    x = _parse(args)
    if x is None:
        return None
    x.compute_hms()
    return None if x.error else b'%02d:%02d:%02d' % (x.h, x.mi, _int(x.s))


def datetime(args):
    x = _parse(args)
    if x is None:
        return None
    x.compute_ymd_hms()
    return None if x.error else x.ymd() + b' %02d:%02d:%02d' % (x.h, x.mi, _int(x.s))


def julianday(args):
    x = _parse(args)
    return None if x is None else x.jd / 86400000.0


def unixepoch(args):
    x = _parse(args)
    return None if x is None else _idiv(x.jd, 1000) - 21086676 * 10000


def strftime(fmt, args):
    x = _parse(args)
    if x is None:
        return None
    x.compute_jd()
    x.compute_ymd_hms()
    if x.error:
        return None
    out = []
    n = len(fmt)
    i = 0
    while i < n:
        if fmt[i:i + 1] != b'%':
            out.append(fmt[i:i + 1])
            i += 1
            continue
        i += 1
        c = _ch(fmt, i)
        i += 1
        if c == b'd':
            out.append(b'%02d' % x.d)
        elif c == b'f':
            out.append(_sql_format(b'%06.3f', [min(x.s, 59.999)]))
        elif c == b'H':
            out.append(b'%02d' % x.h)
        elif c == b'W' or c == b'j':
            y = copy.copy(x)
            y.valid_jd = False
            y.mo = 1
            y.d = 1
            y.compute_jd()
            day = _idiv(x.jd - y.jd + 43200000, 86400000)
            if c == b'W':
                wd = _mod(_idiv(x.jd + 43200000, 86400000), 7)
                out.append(b'%02d' % _idiv(day + 7 - wd, 7))
            else:
                out.append(b'%03d' % (day + 1))
        elif c == b'J':
            out.append(_sql_format(b'%.16g', [x.jd / 86400000.0]))
        elif c == b'm':
            out.append(b'%02d' % x.mo)
        elif c == b'M':
            out.append(b'%02d' % x.mi)
        elif c == b's':
            out.append(b'%d' % (_idiv(x.jd, 1000) - 21086676 * 10000))
        elif c == b'S':
            out.append(b'%02d' % _int(x.s))
        elif c == b'w':
            out.append(b'%d' % _mod(_idiv(x.jd + 129600000, 86400000), 7))
        elif c == b'Y':
            out.append(b'%04d' % x.y)
        elif c == b'%':
            out.append(b'%')
        else:
            return None
    return b''.join(out)
