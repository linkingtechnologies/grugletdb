#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""AES-256-GCM: Python and PHP must open each other's encrypted stores and envelopes.

Checks, with one 32-byte master key:
  * the derived domain and object identities equal PHP's, and envelopes seal/open across runtimes for several purposes;
  * a store written by PHP is read and extended by Python (commit, compaction, GC), then PHP reads it back and
    Integrity::check passes; the same in the other direction;
  * a wrong key, a plaintext opener and a tampered object are refused; encryption never starts in a non-empty store;
  * (POSIX) a GCM budget ledger initialised by PHP is read and spent by Python, and the reverse.
No ciphertext is compared byte for byte (nonces are random); every check goes through decryption.

Usage: encryption_cross.py [--php PATH] [--php-arg ARG]...
"""
import argparse
import json
import os
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.storage import writer  # noqa: E402
from grugletdb.storage.encryption import Aes256Gcm, EncryptionError, GcmBudget  # noqa: E402


def php(cmd, *args):
    r = subprocess.run([*cmd, str(HERE / 'encryption_php.php'), *map(str, args)], capture_output=True, text=True)
    if r.returncode:
        raise RuntimeError('encryption_php %s failed: %s%s' % (args[:1], r.stdout[-500:], r.stderr[-1500:]))
    lines = r.stdout.strip().splitlines()
    return lines[-1] if lines else ''


def php_fails(cmd, *args):
    r = subprocess.run([*cmd, str(HERE / 'encryption_php.php'), *map(str, args)], capture_output=True, text=True)
    return r.returncode != 0


def fail(msg):
    raise SystemExit('FAIL ' + msg)


def items(db):
    return {k.hex(): __import__('hashlib').md5(v).hexdigest() for k, v in db.items()}


def put_some(db, base, count=10):
    for i in range(base, base + count):
        t = db.begin()
        for j in range(15):
            t.put(b'k%03d' % ((i * 7 + j) % 60), b'py%d-%d' % (i, j) + b'y' * 150)
        t.delete(b'k%03d' % (i % 60))
        t.commit()
        if i % 5 == 4:
            db.compact(2)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--php', default='php')
    ap.add_argument('--php-arg', action='append', default=[])
    args = ap.parse_args()
    cmd = [args.php, *args.php_arg]
    tmp = tempfile.mkdtemp(prefix='gdbenc')
    try:
        keyfile = os.path.join(tmp, 'key')
        Path(keyfile).write_bytes(os.urandom(32))
        os.chmod(keyfile, 0o600)
        provider = Aes256Gcm.from_key_file(keyfile)

        vec = json.loads(php(cmd, 'vectors', keyfile))
        if vec['domain'] != provider.domain():
            fail('domain differs: %s / %s' % (vec['domain'], provider.domain()))
        for hexdata, oid in vec['ids'].items():
            if provider.object_id(bytes.fromhex(hexdata)) != oid:
                fail('object identity differs for ' + hexdata[:16])
        for purpose in ('head', 'checkpoints', 'object:' + 'a' * 64, 'request:' + 'b' * 32):
            for data in (b'', b'x', os.urandom(5000)):
                if provider.open(purpose, bytes.fromhex(php(cmd, 'seal', keyfile, purpose, data.hex()))) != data:
                    fail('Python cannot open a PHP envelope for ' + purpose)
                if bytes.fromhex(php(cmd, 'open', keyfile, purpose, provider.seal(purpose, data).hex())) != data:
                    fail('PHP cannot open a Python envelope for ' + purpose)
        try:
            provider.open('head', provider.seal('object:x', b'data'))
            fail('an envelope opened under another purpose')
        except EncryptionError:
            pass
        print('ok provider: domain, object identity and envelopes agree with PHP')

        # PHP writes, Python extends, PHP verifies
        a = os.path.join(tmp, 'php-first')
        php(cmd, 'make', a, keyfile)
        db = writer.open_database(a, encryption=provider, collect_every=4, retain=3, clock=None)
        before = items(db)
        if before != json.loads(php(cmd, 'verify', a, keyfile)):
            fail('Python reads other data than PHP in a PHP-written encrypted store')
        put_some(db, 200)
        db.collect(3)
        mine = items(db)
        if mine != json.loads(php(cmd, 'verify', a, keyfile)):
            fail('PHP reads other data than Python after Python extended the store')
        print('ok PHP-written store: Python read, wrote, compacted and collected it; PHP integrity ok')

        # Python writes, PHP extends and verifies
        b = os.path.join(tmp, 'py-first')
        db = writer.open_database(b, encryption=provider)
        put_some(db, 0, 12)
        if items(db) != json.loads(php(cmd, 'verify', b, keyfile)):
            fail('PHP reads other data than Python in a Python-written encrypted store')
        php(cmd, 'add', b, keyfile)
        db2 = writer.open_database(b, encryption=provider)
        if items(db2) != json.loads(php(cmd, 'verify', b, keyfile)):
            fail('Python reads other data than PHP after PHP extended the store')
        print('ok Python-written store: PHP read, extended and verified it')

        # refusals
        other = Aes256Gcm(os.urandom(32))
        for label, kw in (('wrong key', {'encryption': other}), ('no key', {})):
            try:
                writer.open_database(b, **kw)
                fail(label + ' accepted')
            except writer.StorageError as e:
                if 'mismatch' not in str(e):
                    fail('%s gave: %s' % (label, e))
        plain = os.path.join(tmp, 'plain')
        pdb = writer.open_database(plain)
        t = pdb.begin()
        t.put(b'a', b'b')
        t.commit()
        try:
            writer.open_database(plain, encryption=provider)
            fail('encryption started in a plaintext store')
        except writer.StorageError:
            pass
        loose = os.path.join(tmp, 'loose')
        os.makedirs(os.path.join(loose, 'objects'))
        Path(loose, 'objects', 'f' * 64).write_bytes(b'x')
        try:
            writer.open_database(loose, encryption=provider)
            fail('encryption started in a non-empty directory')
        except writer.StorageError as e:
            if 'new empty' not in str(e):
                fail('non-empty directory gave: ' + str(e))
        if not php_fails(cmd, 'verify', b, keyfile.replace('key', 'nokey')):
            fail('PHP accepted a missing key file')
        victim = sorted(Path(b, 'objects').iterdir())[0]
        raw = bytearray(victim.read_bytes())
        raw[-1] ^= 1
        victim.write_bytes(bytes(raw))
        try:
            writer.open_database(b, encryption=provider).store.get(victim.name)
            fail('tampered object accepted')
        except writer.StorageError:
            pass
        print('ok refusals: wrong key, no key, plaintext store, non-empty directory, tampered object')

        if os.name != 'nt':
            ledger = os.path.join(tmp, 'ledger')
            php(cmd, 'budget-init', keyfile, ledger)
            budget = GcmBudget.open_ledger(provider, ledger, 4)
            if budget.status() != json.loads(php(cmd, 'budget-status', keyfile, ledger)):
                fail('budget status differs')
            data = os.urandom(300)
            sealed = budget.seal('object:test', data)
            if provider.open('object:test', sealed) != data:
                fail('budgeted envelope unreadable')
            status = json.loads(php(cmd, 'budget-status', keyfile, ledger))
            if status['calls'] != 4 or status['bytes'] != 4 * 0 + max(300, 0):
                fail('PHP sees the wrong Python reservation: %s' % status)
            php(cmd, 'budget-seal', keyfile, ledger, '00')
            if budget.status()['calls'] != 8:
                fail('Python does not see the PHP reservation')
            print('ok GCM budget ledger shared with PHP')
        print('PASS encryption cross: Python and PHP open each other\'s AES-256-GCM stores')
    finally:
        shutil.rmtree(tmp, ignore_errors=True)


if __name__ == '__main__':
    main()
