# SPDX-License-Identifier: LGPL-3.0-only
"""Microsecond instants as ISO 8601 text, in plain integer arithmetic so that PHP and Python agree exactly (src/Instant.php)."""
import re
from datetime import datetime, timedelta, timezone

_ISO = re.compile(r'(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,6}))?(Z|[+-]\d{2}:\d{2})\Z', re.ASCII)


def parse(text):
    """'YYYY-MM-DD[T ]hh:mm:ss[.f{1,6}]' followed by Z or +hh:mm / -hh:mm; None when the text is anything else."""
    m = _ISO.match(text)
    if not m:
        return None
    y, mo, d, h, mi, s = (int(x) for x in m.groups()[:6])
    leap = y % 4 == 0 and (y % 100 != 0 or y % 400 == 0)
    days = [31, 29 if leap else 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31]
    if y < 1 or mo < 1 or mo > 12 or d < 1 or d > days[mo - 1] or h > 23 or mi > 59 or s > 59:
        return None
    zone = m.group(8)
    offset = 0
    if zone != 'Z':
        oh, om = int(zone[1:3]), int(zone[4:6])
        if oh > 23 or om > 59:
            return None
        offset = (oh * 3600 + om * 60) * (-1 if zone[0] == '-' else 1)
    a = y - (1 if mo <= 2 else 0)
    era = a // 400
    yoe = a - era * 400
    doy = (153 * (mo + (-3 if mo > 2 else 9)) + 2) // 5 + d - 1
    doe = yoe * 365 + yoe // 4 - yoe // 100 + doy
    epoch_days = era * 146097 + doe - 719468
    fraction = int((m.group(7) or '').ljust(6, '0'))
    return ((epoch_days * 86400 + h * 3600 + mi * 60 + s) - offset) * 1000000 + fraction


def format(micros):
    """UTC, always six fractional digits: 2026-12-20T10:00:00.000000Z."""
    fraction = micros % 1000000
    seconds = (micros - fraction) // 1000000
    moment = datetime(1970, 1, 1, tzinfo=timezone.utc) + timedelta(seconds=seconds)
    return '%04d-%02d-%02dT%02d:%02d:%02d.%06dZ' % (moment.year, moment.month, moment.day, moment.hour,
                                                    moment.minute, moment.second, fraction)
