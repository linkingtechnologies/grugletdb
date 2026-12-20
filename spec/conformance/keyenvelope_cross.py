#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Key envelopes and domain migration: Python and PHP must agree.

Checks:
  * KeyEnvelope wrap/unwrap: envelopes are interchangeable in both directions and refused for the same reasons;
  * DomainMigration: Python migrates a PHP-written store to a new key and PHP reads it; PHP migrates a Python-written
    store and Python reads it; both runtimes report the same statistics for the same source; refusals;
  * (POSIX) envelope files made, verified and rotated by either runtime, from_environment, and the key CLI;
    on Windows the file operations are refused, as in PHP.

Usage: keyenvelope_cross.py [--php PATH] [--php-arg ARG]...
"""
import argparse
import hashlib
import io
import json
import os
import shutil
import subprocess
import sys
import tempfile
from contextlib import redirect_stderr, redirect_stdout
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.storage import keyenvelope, migration, writer  # noqa: E402
from grugletdb.storage.encryption import Aes256Gcm  # noqa: E402
from grugletdb.storage.writer import StorageError  # noqa: E402

CMD = ['php']


def run(script, *args, check=True):
    r = subprocess.run([*CMD, str(HERE / script), *map(str, args)], capture_output=True, text=True)
    if check and r.returncode:
        raise RuntimeError('%s %s failed: %s%s' % (script, args[:1], r.stdout[-500:], r.stderr[-1500:]))
    lines = r.stdout.strip().splitlines()
    return r.returncode, (lines[-1] if lines else '')


def php(*args):
    return run('keyenvelope_php.php', *args)[1]


def enc(*args):
    return run('encryption_php.php', *args)[1]


def fail(msg):
    raise SystemExit('FAIL ' + msg)


def refused(fn, *args):
    try:
        fn(*args)
    except StorageError as e:
        return str(e)
    fail('%s accepted invalid input' % fn.__name__)


def items(db):
    return {k.hex(): hashlib.md5(v).hexdigest() for k, v in db.items()}


def key_file(path):
    Path(path).write_bytes(os.urandom(32))
    os.chmod(path, 0o600)
    return str(path)


def put_some(db, base, count=10):
    for i in range(base, base + count):
        t = db.begin()
        for j in range(15):
            t.put(b'k%03d' % ((i * 7 + j) % 60), b'py%d-%d' % (i, j) + b'y' * 150)
        t.delete(b'k%03d' % (i % 60))
        t.commit()
        if i % 5 == 4:
            db.compact(2)


def check_wrap():
    for _ in range(4):
        master, kek = os.urandom(32), os.urandom(32)
        if keyenvelope.unwrap(bytes.fromhex(php('wrap', master.hex(), kek.hex())), kek) != master:
            fail('Python cannot unwrap a PHP envelope')
        if bytes.fromhex(php('unwrap', keyenvelope.wrap(master, kek).hex(), kek.hex())) != master:
            fail('PHP cannot unwrap a Python envelope')
    env = keyenvelope.wrap(master, kek)
    if len(env) != 68 or env[:4] != b'GDK1':
        fail('envelope shape')
    cases = [(env, os.urandom(32), 'authentication'), (env[:67], kek, 'Invalid key envelope'),
             (b'GDK2' + env[4:], kek, 'Invalid key envelope'), (env[:-1] + bytes([env[-1] ^ 1]), kek, 'authentication')]
    for data, k, want in cases:
        mine = refused(keyenvelope.unwrap, data, k)
        theirs = run('keyenvelope_php.php', 'unwrap', data.hex(), k.hex(), check=False)
        if want not in mine or theirs[0] == 0 or want not in theirs[1]:
            fail('unwrap refusal differs: %r / %r' % (mine, theirs))
    if refused(keyenvelope.wrap, b'x' * 31, kek) != 'Master key must contain 32 random bytes':
        fail('wrap master length message')
    if refused(keyenvelope.wrap, master, b'x' * 31) != 'KEK must contain 32 random bytes':
        fail('wrap kek length message')
    print('ok wrap/unwrap: envelopes agree with PHP, same refusals')


def check_migration(tmp):
    keya, keyb = key_file(os.path.join(tmp, 'keya')), key_file(os.path.join(tmp, 'keyb'))
    pa, pb = Aes256Gcm.from_key_file(keya), Aes256Gcm.from_key_file(keyb)

    # PHP-written source: Python and PHP migrate copies of it and report the same statistics.
    src = os.path.join(tmp, 'php-src')
    enc('make', src, keya)
    shutil.copytree(src, src + '2')
    want = items(writer.open_database(src, encryption=pa))
    py = writer.open_database(src, encryption=pa, compact_threshold=0)
    dst = os.path.join(tmp, 'py-dst')
    result = migration.copy(py, writer.LocalStore(dst, encryption=pb))
    if items(writer.open_database(dst, encryption=pb)) != want:
        fail('Python migration changed the data')
    if json.loads(enc('verify', dst, keyb)) != want:
        fail('PHP reads other data in a Python-migrated store')
    other = json.loads(php('migrate', src + '2', keya, os.path.join(tmp, 'php-dst'), keyb))
    mine = json.loads(json.dumps(result))
    for volatile in ('elapsed_ms', 'destination_snapshot', 'source_snapshot'):
        mine.pop(volatile)
        other.pop(volatile, None)
    for d in (mine['source_integrity'], mine['destination_integrity'], other['source_integrity'],
              other['destination_integrity']):
        d.pop('seconds', None)
    mine['destination_integrity'].pop('snapshot')
    other['destination_integrity'].pop('snapshot')
    if mine != other:
        fail('migration reports differ:\n%s\n%s' % (mine, other))
    if set(result) != {'source_snapshot', 'destination_snapshot', 'blocks_copied', 'block_payload_bytes',
                       'visible_keys_verified', 'source_integrity', 'destination_integrity', 'elapsed_ms'}:
        fail('migration result keys')
    print('ok Python migration of a PHP store: data, PHP verification and statistics agree')

    # Python-written source migrated by PHP, with an explicit snapshot (the head)
    src = os.path.join(tmp, 'py-src')
    db = writer.open_database(src, encryption=pa)
    put_some(db, 0, 12)
    head = db.store.head()
    pdst = os.path.join(tmp, 'php-dst2')
    php('migrate', src, keya, pdst, keyb, head)
    if items(writer.open_database(pdst, encryption=pb)) != items(db):
        fail('Python reads other data in a PHP-migrated store')
    print('ok PHP migration of a Python store: Python reads it')

    # refusals
    def fresh(name, key=None):
        return writer.LocalStore(os.path.join(tmp, name), encryption=key)
    db = writer.open_database(src, encryption=pa, compact_threshold=0)
    for label, dest, text in (('plain destination', fresh('d1'), 'must be encrypted'),
                              ('same domain', fresh('d2', pa), 'different identity domain'),
                              ('non-empty destination', writer.open_database(pdst, encryption=pb).store,
                               'must not have a HEAD')):
        if text not in refused(migration.copy, db, dest):
            fail(label + ' message')
    if 'not in committed source history' not in refused(migration.copy, db, fresh('d3', pb), 'f' * 64):
        fail('foreign snapshot message')
    if 'Invalid' not in refused(migration.copy, db, fresh('d4', pb), 'zz'):
        fail('bad snapshot id message')
    empty = writer.open_database(os.path.join(tmp, 'empty'), encryption=pa)
    if refused(migration.copy, empty, fresh('d5', pb)) != 'Empty source':
        fail('empty source message')
    print('ok migration refusals')


def check_files(tmp):
    kek, kek2 = key_file(os.path.join(tmp, 'kek')), key_file(os.path.join(tmp, 'kek2'))
    if os.name == 'nt':
        for fn, args in ((keyenvelope.from_files, (kek, kek)), (keyenvelope.create, (os.path.join(tmp, 'e'), kek))):
            if 'not supported on Windows' not in refused(fn, *args):
                fail('Windows refusal missing')
        print('SKIP envelope files, from_environment and key CLI need POSIX file permissions')
        return
    from grugletdb.cli import key as keycli
    master = key_file(os.path.join(tmp, 'master'))
    env = os.path.join(tmp, 'env')
    keyenvelope.create(env, kek, master)
    if oct(os.stat(env).st_mode & 0o777) != '0o600' or len(Path(env).read_bytes()) != 68:
        fail('envelope file mode or size')
    domain = Aes256Gcm.from_key_file(master).domain()
    if php('from-files', env, kek) != domain or keyenvelope.from_files(env, kek).domain() != domain:
        fail('envelope does not give the master key')
    keyenvelope.rotate(env, kek, kek2)
    if php('from-files', env, kek2) != domain:
        fail('PHP cannot open a Python-rotated envelope')
    if 'already exists' not in refused(keyenvelope.create, env, kek):
        fail('create overwrote')
    os.chmod(kek, 0o644)
    if 'permissions' not in refused(keyenvelope.from_files, env, kek):
        fail('loose KEK accepted')
    os.chmod(kek, 0o600)
    out = io.StringIO()
    with redirect_stdout(out):
        if keycli.main(['verify', env, kek2]) != 0 or out.getvalue() != 'OK\n':
            fail('key verify')
    with redirect_stderr(io.StringIO()):
        if keycli.main(['verify', env, kek]) != 1 or keycli.main(['nope']) != 1:
            fail('key cli failures')
    outside = os.path.join(tmp, 'store')
    saved = {k: os.environ.pop(k) for k in list(os.environ) if k.startswith('GRUGLETDB_')}
    try:
        os.environ.update(GRUGLETDB_KEY_ENVELOPE=env, GRUGLETDB_KEK_FILE=kek2)
        mine = keyenvelope.from_environment(outside)
        if mine.domain() != domain or php('from-env', outside) != domain:
            fail('from_environment differs')
        os.environ['GRUGLETDB_KEY_FILE'] = master
        if 'not both' not in refused(keyenvelope.from_environment, outside):
            fail('raw and envelope accepted together')
    finally:
        for k in [k for k in os.environ if k.startswith('GRUGLETDB_')]:
            del os.environ[k]
        os.environ.update(saved)
    print('ok envelope files, rotation, from_environment and key CLI agree with PHP')


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--php', default='php')
    ap.add_argument('--php-arg', action='append', default=[])
    args = ap.parse_args()
    CMD[:] = [args.php, *args.php_arg]
    tmp = tempfile.mkdtemp(prefix='gdbkey')
    try:
        check_wrap()
        check_migration(tmp)
        check_files(tmp)
        print('PASS key envelope and domain migration cross: Python and PHP agree')
    finally:
        shutil.rmtree(tmp, ignore_errors=True)


if __name__ == '__main__':
    main()
