# SPDX-License-Identifier: LGPL-3.0-only
"""Key envelopes (port of src/KeyEnvelope.php and src/Environment.php): a master key wrapped by a key-encryption key.

Envelopes ('GDK1' + a GDE1 envelope of the master) are byte-compatible with PHP's. Key files are private regular
files on a trusted local filesystem, which needs POSIX permissions: on Windows the file operations are refused, as in
PHP. wrap/unwrap work everywhere.
"""
import os
import stat
from typing import Protocol

from .encryption import Aes256Gcm, EncryptionError, GcmBudget, _hkdf_sha256
from .writer import StorageError


class ExternalMasterKeyProvider(Protocol):
    """External KMS bridge; implementations must authenticate the wrapped key and context."""

    def unwrap_master(self, wrapped, context):
        ...


class Environment:
    """Single lookup point for GRUGLETDB_* and AWS configuration. Returns None where PHP returns false."""

    @staticmethod
    def get(name):
        return os.environ.get(name)


MAGIC = b'GDK1'
PURPOSE = 'GrugletDB key envelope v1'


def from_external(provider, wrapped, context):
    return Aes256Gcm(provider.unwrap_master(wrapped, context))


def _wrapper(kek):
    if len(kek) != 32:
        raise StorageError('KEK must contain 32 random bytes')
    return Aes256Gcm(_hkdf_sha256(bytes(kek), 32, b'GrugletDB KEK wrapping v1'))


def wrap(master, kek):
    if len(master) != 32:
        raise StorageError('Master key must contain 32 random bytes')
    return MAGIC + _wrapper(kek).seal(PURPOSE, master)


def unwrap(envelope, kek):
    if len(envelope) != 68 or envelope[:4] != MAGIC:
        raise StorageError('Invalid key envelope')
    try:
        master = _wrapper(kek).open(PURPOSE, envelope[4:])
    except EncryptionError as e:
        raise StorageError(str(e))
    if len(master) != 32:
        raise StorageError('Invalid unwrapped key')
    return master


def _read_private(path, length, max_length=None):
    # Key files are regular private files on a trusted local filesystem. No stream wrappers.
    if os.name == 'nt':
        raise StorageError('Key envelopes require POSIX file permissions and are not supported on Windows')
    path = os.fspath(path)
    if max_length is None:
        max_length = length
    if os.path.islink(path) or not os.path.isfile(path) or '://' in path:
        raise StorageError('Expected private regular key file')
    try:
        f = open(path, 'rb')
    except OSError:
        raise StorageError('Cannot open key file')
    with f:
        st = os.fstat(f.fileno())
        if (not stat.S_ISREG(st.st_mode) or st.st_mode & 0o077 or st.st_size < length
                or st.st_size > max_length):
            raise StorageError('Invalid key file permissions or length')
        data = f.read(max_length + 1)
        if len(data) != st.st_size:
            raise StorageError('Invalid key file length')
        return data


def from_files(envelope, kek):
    return Aes256Gcm(unwrap(_read_private(envelope, 68), _read_private(kek, 32)))


def _sync_dir(directory):
    try:
        fd = os.open(directory, os.O_RDONLY)
    except OSError:
        raise StorageError('Cannot open key directory for sync')
    try:
        try:
            os.fsync(fd)
        except OSError:
            raise StorageError('Cannot sync key directory')
    finally:
        os.close(fd)


def _publish(path, data, replace):
    # External envelope file only. Atomic no-clobber create and atomic replace for rewrap; offline maintenance.
    path = os.fspath(path)
    directory = os.path.realpath(os.path.dirname(path) or '.')
    if not os.path.isdir(directory) or os.path.islink(path) or '://' in path:
        raise StorageError('Invalid envelope destination')
    path = os.path.join(directory, os.path.basename(path))
    if replace and not os.path.isfile(path):
        raise StorageError('Missing envelope')
    if not replace and os.path.lexists(path):
        raise StorageError('Envelope already exists')
    tmp = directory + '/.grugletdb-key-' + os.urandom(16).hex()
    mask = os.umask(0o077)
    try:
        try:
            fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        except OSError:
            raise StorageError('Cannot create private key temporary file')
    finally:
        os.umask(mask)
    published = False
    try:
        try:
            try:
                os.chmod(tmp, 0o600)
                with os.fdopen(fd, 'wb') as f:
                    fd = None
                    f.write(data)
                    f.flush()
                    os.fsync(f.fileno())
            except OSError:
                raise StorageError('Cannot persist key envelope')
            finally:
                if fd is not None:
                    os.close(fd)
            if replace:
                try:
                    os.rename(tmp, path)
                except OSError:
                    raise StorageError('Cannot replace key envelope')
            else:
                try:
                    os.link(tmp, path)
                except OSError:
                    raise StorageError('Cannot create key envelope (already exists or link failed)')
            published = True
            if not replace:
                try:
                    os.unlink(tmp)
                except OSError:
                    raise StorageError('Cannot remove temporary key envelope')
            _sync_dir(directory)
        except Exception as e:
            if published:
                raise StorageError('Envelope published; durability uncertain. Retain both KEKs and verify before '
                                   'retry.') from e
            raise
    finally:
        if os.path.lexists(tmp):
            try:
                os.unlink(tmp)
            except OSError:
                pass


def create(envelope, kek, legacy_master=None):
    master = os.urandom(32) if legacy_master is None else _read_private(legacy_master, 32)
    _publish(envelope, wrap(master, _read_private(kek, 32)), False)


def rotate(envelope, old_kek, new_kek):
    master = unwrap(_read_private(envelope, 68), _read_private(old_kek, 32))
    nxt = wrap(master, _read_private(new_kek, 32))
    _publish(envelope, nxt, True)


def create_external_file(path, wrapped):
    """External KMS ciphertext only. No overwrite; use a trusted private directory."""
    if wrapped == b'' or len(wrapped) > 6144:
        raise StorageError('Invalid external key envelope')
    _publish(path, bytes(wrapped), False)


def read_external_file(path, store):
    return _read_private(_outside(path, store), 1, 6144)


def _exists_real(p):
    return os.path.realpath(p) if os.path.exists(p) else None


def _outside(path, store):
    path, store = os.fspath(path), os.fspath(store)
    resolved = _exists_real(path)
    db = _exists_real(store)
    if db is None:
        parent = _exists_real(os.path.dirname(store) or '.')
        if parent is None:
            raise StorageError('Store parent must exist for key configuration')
        db = os.path.join(parent, os.path.basename(store))
    if resolved is None or resolved == db or resolved.startswith(db.rstrip(os.sep) + os.sep):
        raise StorageError('Key material must exist outside the store')
    return path


def from_environment(store, prefix='GRUGLETDB_'):
    def read(name):
        v = Environment.get(prefix + name)
        if v is None:
            return None
        if v == '':
            raise StorageError('Empty encryption configuration: ' + prefix + name)
        return v

    raw, env, kek, budget = read('KEY_FILE'), read('KEY_ENVELOPE'), read('KEK_FILE'), read('GCM_BUDGET')
    if raw is not None:
        if env is not None or kek is not None:
            raise StorageError('Choose raw key or envelope configuration, not both')
        provider = Aes256Gcm(_read_private(_outside(raw, store), 32))
    elif env is None and kek is None:
        if budget is not None:
            raise StorageError('Budget requires encryption')
        return None
    else:
        if env is None or kek is None:
            raise StorageError('Both envelope and KEK files are required')
        provider = from_files(_outside(env, store), _outside(kek, store))
    if budget is None:
        return provider
    try:
        return GcmBudget.open_ledger(provider, _outside(budget, store))
    except EncryptionError as e:
        raise StorageError(str(e))


class KeyEnvelope:
    """Namespace mirroring PHP's static class."""
    MAGIC = MAGIC
    PURPOSE = PURPOSE
    from_external = staticmethod(from_external)
    wrap = staticmethod(wrap)
    unwrap = staticmethod(unwrap)
    from_files = staticmethod(from_files)
    create = staticmethod(create)
    rotate = staticmethod(rotate)
    create_external_file = staticmethod(create_external_file)
    read_external_file = staticmethod(read_external_file)
    from_environment = staticmethod(from_environment)
