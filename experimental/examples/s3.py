#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Experimental. Python counterpart of s3.php: use only a dedicated test bucket/prefix, never a production database.

Environment: AWS_REGION, AWS_ACCESS_KEY_ID, AWS_SECRET_ACCESS_KEY, GRUGLETDB_S3_BUCKET, GRUGLETDB_S3_PREFIX;
optional AWS_SESSION_TOKEN, GRUGLETDB_S3_ENDPOINT, GRUGLETDB_KEY_FILE, GRUGLETDB_S3_CREATE=1, GRUGLETDB_S3_GROUP_COMMIT=1, GRUGLETDB_S3_LOOPBACK_HTTP=1 (explicit loopback test endpoint over HTTP).
"""
import os
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / 'python'))
from grugletdb.sql.connection import Connection  # noqa: E402
from grugletdb.storage.encryption import Aes256Gcm  # noqa: E402
from grugletdb.storage.s3 import S3HttpTransport, S3Signer, open_s3_database  # noqa: E402
from grugletdb.storage.writer import UnknownCommit  # noqa: E402


def required(name):
    value = os.environ.get(name)
    if not value:
        raise SystemExit('Missing ' + name)
    return value


region = required('AWS_REGION')
signer = S3Signer(required('AWS_ACCESS_KEY_ID'), required('AWS_SECRET_ACCESS_KEY'),
                  os.environ.get('AWS_SESSION_TOKEN') or None, region)
transport = S3HttpTransport(signer, os.environ.get('GRUGLETDB_S3_ENDPOINT') or 'https://s3.%s.amazonaws.com' % region,
                            required('GRUGLETDB_S3_BUCKET'), 10, os.environ.get('GRUGLETDB_S3_LOOPBACK_HTTP') == '1')
key_file = os.environ.get('GRUGLETDB_KEY_FILE')
db = open_s3_database(transport, required('GRUGLETDB_S3_PREFIX'),
                      Aes256Gcm.from_key_file(key_file) if key_file else None,
                      create=os.environ.get('GRUGLETDB_S3_CREATE') == '1',
                      group_commit=os.environ.get('GRUGLETDB_S3_GROUP_COMMIT') == '1')
sql = Connection(db)  # maintenance must be explicitly scheduled

try:
    sql.execute('CREATE TABLE IF NOT EXISTS sample(id INTEGER PRIMARY KEY, label TEXT)')
    print([list(r) for r in sql.query('SELECT * FROM sample').rows])
except UnknownCommit as e:
    sys.stderr.write('Unknown transaction outcome; reconcile ID %s before retrying.\n' % e.transaction_id)
    raise SystemExit(2)
