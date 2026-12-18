#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""'localtime' and 'utc' against the stdlib SQLite in several time zones.

SQLite takes the zone from the C library (the TZ variable), GrugletDB from PHP's date.timezone, so each engine runs
in a process with the same zone set its own way. The values include daylight-saving gaps and overlaps and years
outside 1970..2037, where both borrow the calendar of another year. Skipped where TZ is not honoured (Windows).
"""
import json
import os
import pathlib
import random
import shutil
import sqlite3
import subprocess
import sys
import time

HERE = pathlib.Path(__file__).resolve().parent
ZONES = ['UTC', 'Europe/Rome', 'America/New_York', 'Asia/Kolkata', 'Australia/Lord_Howe', 'America/Santiago']
FIXED = [
    '2024-03-31 01:59:59', '2024-03-31 02:00:00', '2024-03-31 02:30:00', '2024-03-31 03:00:00',
    '2024-10-27 01:59:59', '2024-10-27 02:30:00', '2024-10-27 03:00:00', '2024-03-10 02:30:00', '2024-11-03 01:30:00',
    '2024-07-15 12:00:00.123', '1969-12-31 23:00:00', '1970-01-01 00:00:00', '1950-07-01 12:00:00',
    '1800-01-01 00:00:00', '2038-01-19 03:14:08', '2100-07-01 12:00:00', '2024-07-15 12:00:00+02:00',
    '2024-07-15 12:00:00Z', '-0004-02-29 12:00:00'
]


def statements():
    rng = random.Random(20240315)
    values = FIXED + ['%04d-%02d-%02d %02d:%02d:%02d' % (rng.randint(1900, 2100), rng.randint(1, 12),
                                                         rng.randint(1, 28), rng.randint(0, 23),
                                                         rng.randint(0, 59), rng.randint(0, 59)) for _ in range(300)]
    out = []
    for v in values:
        out.append(f"SELECT datetime('{v}','localtime'), datetime('{v}','utc'), "
                   f"datetime('{v}','utc','localtime'), datetime('{v}','localtime','utc'), "
                   f"datetime('{v}','utc','utc'), strftime('%Y-%m-%d %H:%M:%f','{v}','localtime')")
    out += ["SELECT datetime(1711846799,'unixepoch','localtime'), datetime(1711846800,'unixepoch','localtime'), "
            "datetime(2460385.5,'localtime'), datetime(1e10,'localtime'), unixepoch('2024-07-15 12:00:00','utc')",
            # Before the start of the calendar 'utc' answers as date.c does, with its 32-bit error term.
            "SELECT julianday(0,'utc'), julianday(' 0 ','-00:00:01','utc'), julianday(' 0 ','-20:26:30.25','utc'), "
            "julianday(0,'-30 day','utc'), julianday('.5','start of month','utc'), datetime(' 0 ','-20:26:30','localtime')"]
    return out


def sqlite_rows(sql):
    lite = sqlite3.connect(':memory:')
    return [list(lite.execute(s).fetchone()) for s in sql]


def main():
    if os.environ.get('GRUGLET_TZ_CHILD'):
        time.tzset()
        print(json.dumps(sqlite_rows(json.load(sys.stdin))))
        return
    if not hasattr(time, 'tzset'):
        print('time zones: SKIP the C library of this system does not take TZ')
        return
    sql = statements()
    total = failures = 0
    for zone in ZONES:
        if zone != 'UTC' and not pathlib.Path('/usr/share/zoneinfo', zone).exists():
            print(f'time zones {zone}: SKIP no zone data')
            continue
        child = subprocess.run([sys.executable, str(pathlib.Path(__file__).resolve())], input=json.dumps(sql),
                               env=dict(os.environ, TZ=zone, GRUGLET_TZ_CHILD='1'), capture_output=True, text=True,
                               check=True)
        run = subprocess.run([shutil.which('php') or 'php', '-n', '-d', 'date.timezone=' + zone,
                              str(HERE / 'runner.php')], input=json.dumps(sql), capture_output=True, text=True,
                             timeout=300)
        if run.returncode or not run.stdout.startswith('['):
            sys.exit('runner failed: ' + run.stdout[:2000] + run.stderr[:2000])
        for statement, want, got in zip(sql, json.loads(child.stdout), json.loads(run.stdout), strict=True):
            total += len(want)
            have = got.get('rows', [[got.get('error')]])[0]
            if have != want:
                failures += 1
                if failures <= 10:
                    print(f'FAIL [{zone}] {statement}\n  sqlite : {want}\n  gruglet: {have}')
    print(f'time zone differential: {total} values, {failures} differing statements (SQLite {sqlite3.sqlite_version})')
    sys.exit(1 if failures else 0)


if __name__ == '__main__':
    main()
