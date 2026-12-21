#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""PHP Database::mutateKey and Python Database.mutate_key: concurrent writers of both runtimes lose no increment."""
import os, pathlib, subprocess, sys, tempfile

ROOT = pathlib.Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.storage.writer import open_database

PHP = os.environ.get('PHP', 'php')
PHP_WORKER = r'''<?php
require $argv[1] . '/src/GrugletDB.php';
$db = GrugletDB\openDatabase('lsm-o1', new GrugletDB\LocalStore($argv[2]), 0);
for ($i = 0; $i < (int) $argv[3]; $i++)
    $db->mutateKey('counter', fn (?string $v) => (string) ((int) $v + 1));
'''
PY_WORKER = r'''
import sys
sys.path.insert(0, sys.argv[1] + '/python')
from grugletdb.storage.writer import LocalStore, open_database
db = open_database(sys.argv[2], compact_threshold=0)
for _ in range(int(sys.argv[3])):
    db.mutate_key(b'counter', lambda v: str(int(v or b'0') + 1).encode())
'''

# input checks first
with tempfile.TemporaryDirectory(ignore_cleanup_errors=True) as d:
    db = open_database(d + '/a', compact_threshold=0)
    db.mutate_key(b'k', lambda v: b'1')
    db.mutate_key(b'k', lambda v: None)
    assert db.begin().get(b'k') is None
    for bad in (lambda v: 5, lambda v: 'text'):
        try:
            db.mutate_key(b'k', bad)
            raise SystemExit('FAIL bad mutator accepted')
        except ValueError:
            pass
    try:
        db.mutate_key(b'k', lambda v: b'1', -1)
        raise SystemExit('FAIL negative retries accepted')
    except ValueError:
        pass

    path = d + '/shared'
    per = 25
    procs = [subprocess.Popen([PHP, '-n', '-r', PHP_WORKER.split('<?php', 1)[1], str(ROOT), path, str(per)]) for _ in range(2)]
    procs += [subprocess.Popen([sys.executable, '-c', PY_WORKER, str(ROOT), path, str(per)]) for _ in range(2)]
    codes = [p.wait() for p in procs]
    assert codes == [0, 0, 0, 0], codes
    total = int(open_database(path, compact_threshold=0).begin().get(b'counter'))
    assert total == 4 * per, total
print('mutatekey_cross: ok')
