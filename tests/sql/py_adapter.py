# SPDX-License-Identifier: LGPL-3.0-only
"""Shared pieces of tests/sql/runner.py and tests/sql/case_runner.py: the Python SQL engine behind the same
JSON interfaces as the PHP runners, so every differential, corpus and adapter test can run on either."""
import os
import shutil
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'python'))
sys.setrecursionlimit(10000)
sys.stdin.reconfigure(encoding='utf-8')

from grugletdb.sql import sqldate, values  # noqa: E402
from grugletdb.sql.connection import Connection  # noqa: E402
from grugletdb.storage import writer  # noqa: E402
from grugletdb.storage.encryption import Aes256Gcm  # noqa: E402

# PHP runners honour -d date.timezone=...; the shim passes it on as this variable.
sqldate.timezone = os.environ.get('GRUGLETDB_DATE_TIMEZONE', sqldate.timezone)


class Store:
    """A local store in a temporary directory (Python has no memory store), or the directory a caller names."""

    def __init__(self, directory=None, durable=False, encryption=None):
        self.temp = None if directory else tempfile.mkdtemp(prefix='gdb-pyrunner-')
        self.path = directory or self.temp + '/db'
        self.durable, self.encryption = durable, encryption

    def open(self):
        # The PHP runners open openSql(store, 'lsm-o1', 8, 16, 4): compaction at 8 runs, GC every 16 commits, retain 4.
        db = writer.open_database(self.path, durable=self.durable, collect_every=16, retain=4, compact_threshold=8,
                                  encryption=self.encryption)
        return Connection(db)

    def cleanup(self):
        if self.temp:
            shutil.rmtree(self.temp, ignore_errors=True)


def test_key():
    return Aes256Gcm(b'k' * 32)


def key_from_environment():
    keyfile = os.environ.get('GRUGLETDB_TEST_KEY_FILE')
    return Aes256Gcm.from_key_file(keyfile) if keyfile else None


def param(v):
    if isinstance(v, dict) and 'blob' in v:
        return values.Blob(bytes.fromhex(v['blob']))
    if isinstance(v, str):
        return v.encode('utf-8')
    return v


def params_of(raw):
    if isinstance(raw, dict):
        return {k: param(v) for k, v in raw.items()}
    return [param(v) for v in raw]


def plain(v):
    """A result value as the PHP runner prints it in JSON."""
    if isinstance(v, values.Blob):
        return {'blob': v.bytes.hex()}
    if isinstance(v, bytes):
        return v.decode('utf-8', 'replace')
    if isinstance(v, float) and (v != v or v in (float('inf'), float('-inf'))):
        return {'special': 'nan' if v != v else ('inf' if v > 0 else '-inf')}
    return v


def failure(e):
    if isinstance(e, values.SqlError):
        return {'error': str(e.args[0]) if e.args else str(e)}
    return {'error': '%s: %s' % (type(e).__name__, e), 'internal': True}
