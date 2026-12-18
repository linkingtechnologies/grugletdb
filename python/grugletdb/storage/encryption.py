# SPDX-License-Identifier: LGPL-3.0-only
"""AES-256-GCM provider of GrugletDB (port of src/Encryption.php and src/GcmBudget.php).

The envelope, key derivation and object identity are the PHP ones, so a store written by either runtime opens with
the same 32-byte master key in the other. AES-GCM itself comes from the optional `cryptography` package (as PHP uses
OpenSSL); nothing is implemented here. Install with `pip install grugletdb[encryption]`.
"""
import hashlib
import hmac
import json
import os
import stat

from .canonical_json import encode_bytes

MAGIC = b'GDE1'


class EncryptionError(Exception):
    """Raised for the same conditions as PHP's StorageError in the provider; writer.StorageError wraps it."""


def _hkdf_sha256(master, length, info):
    # PHP hash_hkdf('sha256', $key, $length, $info) with the default empty salt (RFC 5869: HashLen zero bytes).
    prk = hmac.new(b'\0' * 32, master, hashlib.sha256).digest()
    out, block, counter = b'', b'', 1
    while len(out) < length:
        block = hmac.new(prk, block + info + bytes([counter]), hashlib.sha256).digest()
        out += block
        counter += 1
    return out[:length]


class Aes256Gcm:
    def __init__(self, master_key, random_bytes=os.urandom):
        if not isinstance(master_key, (bytes, bytearray)) or len(master_key) != 32:
            raise ValueError('Encryption key must be 32 random bytes')
        try:
            from cryptography.hazmat.primitives.ciphers.aead import AESGCM
        except ImportError:
            raise EncryptionError('AES-256-GCM requires the cryptography package')
        master_key = bytes(master_key)
        self._enc_key = _hkdf_sha256(master_key, 32, b'GrugletDB M52 encryption v1')
        self._id_key = _hkdf_sha256(master_key, 32, b'GrugletDB M52 object identity v1')
        self._domain = hmac.new(self._id_key, b'GrugletDB M52 domain v1', hashlib.sha256).hexdigest()
        self._aead = AESGCM(self._enc_key)
        self._random = random_bytes

    @classmethod
    def from_key_file(cls, path):
        try:
            with open(path, 'rb') as f:
                return cls(f.read())
        except OSError:
            raise EncryptionError('Cannot read encryption key file')

    def __repr__(self):
        return "Aes256Gcm(domain=%r)" % self._domain

    def __reduce__(self):
        raise TypeError('Encryption keys cannot be serialized')

    def domain(self):
        return self._domain

    def object_id(self, data):
        return hmac.new(self._id_key, b'object\0' + bytes(data), hashlib.sha256).hexdigest()

    def _aad(self, purpose):
        return MAGIC + b'\0' + self._domain.encode('ascii') + b'\0' + purpose.encode('ascii')

    def seal(self, purpose, data):
        nonce = self._random(12)
        sealed = self._aead.encrypt(nonce, bytes(data), self._aad(purpose))
        return MAGIC + nonce + sealed[-16:] + sealed[:-16]

    def open(self, purpose, envelope):
        if len(envelope) < 32 or envelope[:4] != MAGIC:
            raise EncryptionError('Invalid encrypted envelope')
        from cryptography.exceptions import InvalidTag
        try:
            return self._aead.decrypt(envelope[4:16], envelope[32:] + envelope[16:32], self._aad(purpose))
        except InvalidTag:
            raise EncryptionError('Encrypted envelope authentication failed')


class GcmBudget:
    """Optional local accounting of AES-GCM invocations and bytes for a fresh key (src/GcmBudget.php). POSIX only."""
    MAX_CALLS = 16777216
    MAX_BYTES = 1099511627776

    def __init__(self, provider, path):
        if os.name == 'nt':
            raise EncryptionError('The GCM budget ledger requires POSIX file permissions and is not supported on Windows')
        directory = os.path.realpath(os.path.dirname(path) or '.')
        if '://' in path or os.path.islink(path):
            raise EncryptionError('Invalid budget path')
        self.provider = provider
        self.path = os.path.join(directory, os.path.basename(path))
        self.reserved_calls = self.reserved_bytes = self.reservation_pid = 0
        self.batch_calls, self.batch_bytes = 1, 0

    @classmethod
    def open_ledger(cls, provider, path, batch_calls=1, batch_bytes=0):
        if batch_calls < 1 or batch_calls > 4096 or batch_bytes < 0 or batch_bytes > 1073741824:
            raise EncryptionError('Invalid GCM reservation size')
        self = cls(provider, path)
        self.status()
        self.batch_calls, self.batch_bytes = batch_calls, batch_bytes
        return self

    @classmethod
    def initialize(cls, provider, path, calls=MAX_CALLS, nbytes=MAX_BYTES):
        if calls < 1 or calls > cls.MAX_CALLS or nbytes < 1 or nbytes > cls.MAX_BYTES:
            raise EncryptionError('Invalid budget limits')
        self = cls(provider, path)
        self._locked(lambda: self._publish({'format': 1, 'domain': self.domain(), 'calls': 0, 'bytes': 0,
                                            'limit_calls': calls, 'limit_bytes': nbytes}, True))
        return self

    def domain(self):
        return self.provider.domain()

    def object_id(self, data):
        return self.provider.object_id(data)

    def open(self, purpose, envelope):
        return self.provider.open(purpose, envelope)

    def seal(self, purpose, data):
        n = len(data)
        if n > 67108864:
            raise EncryptionError('Budgeted encryption payload limit')
        pid = os.getpid()
        if self.reservation_pid != pid:
            self.reserved_calls = self.reserved_bytes = 0
            self.reservation_pid = pid
        if self.reserved_calls == 0 or n > self.reserved_bytes:
            def reserve():
                s = self._read()
                calls = min(self.batch_calls, s['limit_calls'] - s['calls'])
                size = min(max(n, self.batch_bytes), s['limit_bytes'] - s['bytes'])
                if calls < 1 or size < n:
                    raise EncryptionError('AES-GCM budget exhausted')
                s['calls'] += calls
                s['bytes'] += size
                self._publish(s, False)
                return calls, size
            self.reserved_calls, self.reserved_bytes = self._locked(reserve)
        # Consume before encryption; neither failures nor process exit refund capacity.
        self.reserved_calls -= 1
        self.reserved_bytes -= n
        return self.provider.seal(purpose, data)

    def status(self):
        return self._locked(self._read)

    def _mac(self, state):
        return self.object_id(b'gcm-budget\0' + encode_bytes(state))

    def _locked(self, fn):
        import fcntl
        lock = self.path + '.lock'
        if os.path.islink(lock):
            raise EncryptionError('Invalid budget lock')
        old = os.umask(0o077)
        try:
            fd = os.open(lock, os.O_RDWR | os.O_CREAT, 0o600)
        finally:
            os.umask(old)
        try:
            st = os.fstat(fd)
            if not stat.S_ISREG(st.st_mode) or st.st_mode & 0o077:
                raise EncryptionError('Invalid budget lock')
            fcntl.flock(fd, fcntl.LOCK_EX)
            return fn()
        finally:
            os.close(fd)

    def _read(self):
        try:
            st = os.lstat(self.path)
        except OSError:
            raise EncryptionError('Missing or invalid budget ledger')
        if not stat.S_ISREG(st.st_mode) or st.st_mode & 0o077 or st.st_size > 4096:
            raise EncryptionError('Missing or invalid budget ledger')
        with open(self.path, 'rb') as f:
            doc = json.loads(f.read())
        s = doc.get('state') if isinstance(doc, dict) else None
        mac = doc.get('mac') if isinstance(doc, dict) else None
        if (not isinstance(s, dict) or not isinstance(mac, str) or not hmac.compare_digest(self._mac(s), mac)
                or s.get('format') != 1 or s.get('domain') != self.domain()):
            raise EncryptionError('Budget authentication failed')
        for k in ('calls', 'bytes', 'limit_calls', 'limit_bytes'):
            v = s.get(k)
            if not isinstance(v, int) or isinstance(v, bool) or v < 0:
                raise EncryptionError('Invalid budget counter')
        if (s['limit_calls'] < 1 or s['limit_calls'] > self.MAX_CALLS or s['limit_bytes'] < 1
                or s['limit_bytes'] > self.MAX_BYTES or s['calls'] > s['limit_calls']
                or s['bytes'] > s['limit_bytes']):
            raise EncryptionError('Invalid budget limits')
        return s

    def _publish(self, s, create):
        if os.path.islink(self.path) or (create and os.path.exists(self.path)):
            raise EncryptionError('Budget already exists or invalid path')
        data = encode_bytes({'state': s, 'mac': self._mac(s)})
        directory = os.path.dirname(self.path)
        tmp = os.path.join(directory, '.gcm-budget-' + os.urandom(16).hex())
        old = os.umask(0o077)
        try:
            fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        finally:
            os.umask(old)
        try:
            with os.fdopen(fd, 'wb') as f:
                f.write(data)
                f.flush()
                os.fsync(f.fileno())
            if create:
                os.link(tmp, self.path)
                os.unlink(tmp)
            else:
                os.rename(tmp, self.path)
            dfd = os.open(directory, os.O_RDONLY)
            try:
                os.fsync(dfd)
            finally:
                os.close(dfd)
        finally:
            if os.path.exists(tmp):
                os.unlink(tmp)
