"""AWS STS and KMS clients (src/Remote/AwsCloud.php). EXPERIMENTAL, not production-qualified.

Commercial AWS regional endpoints only; no redirects, no implicit retries, bounded bodies. Requests are signed with the
S3Signer of s3.py and are byte-identical to PHP's for the same inputs and the same clock. The KMS provider
(AwsKmsMasterKeyProvider) is an ExternalMasterKeyProvider: it has unwrap_master(wrapped, context) -> bytes.
"""
import base64
import hashlib
import http.client
import json
import os
import re
import socket
import ssl
import time
import urllib.parse

from .phpcompat import base64_decode_strict, is_php_int_key, json_decode, utc_timestamp
from .s3 import S3Signer
from .writer import StorageError

_CONTENT_TYPES = ('application/x-www-form-urlencoded; charset=utf-8', 'application/x-amz-json-1.1')


def _now():
    return int(time.time())


class RefreshingS3Signer:
    """Credential lifecycle adapter: `load` returns {'signer': S3Signer, 'expires': epoch seconds}."""

    def __init__(self, load, refresh_before=120, clock=None):
        if not isinstance(refresh_before, int) or isinstance(refresh_before, bool) or not 0 <= refresh_before <= 900:
            raise ValueError('Invalid credential refresh margin')
        self._load, self._refresh_before, self._clock = load, refresh_before, clock or _now
        self._signer, self._expires = None, 0

    def current(self):
        if self._signer is not None and self._expires - self._clock() > self._refresh_before:
            return self._signer
        try:
            result = self._load()
        except Exception:
            raise RuntimeError('S3 credential refresh failed') from None
        if (not isinstance(result, dict) or not isinstance(result.get('signer'), S3Signer)
                or not isinstance(result.get('expires'), int) or isinstance(result.get('expires'), bool)
                or result['expires'] - self._clock() <= self._refresh_before):
            raise RuntimeError('Invalid or expiring S3 credentials')
        self._signer, self._expires = result['signer'], result['expires']
        return self._signer

    def sign(self, *args, **kwargs):
        """Lets the signer stand in for an S3Signer in S3HttpTransport."""
        return self.current().sign(*args, **kwargs)

    def __repr__(self):
        return 'RefreshingS3Signer(expires=%d, refresh_before=%d)' % (self._expires, self._refresh_before)

    def __reduce__(self):
        raise TypeError('Credential provider cannot be serialized')


class AwsApi:
    """One AWS JSON/Query endpoint. `test_endpoint` is a constructor-only loopback seam, never read from the
    environment; `clock` (epoch seconds) is for tests."""

    def __init__(self, signer, region, service, test_endpoint=None, timeout=10.0, clock=None):
        if (not isinstance(region, str) or not re.fullmatch(r'[a-z]{2}(?:-[a-z]+)+-[0-9]+', region)
                or region.startswith('cn-') or region.startswith('us-gov-') or '-iso' in region
                or service not in ('sts', 'kms') or isinstance(timeout, bool) or not isinstance(timeout, (int, float))
                or not timeout == timeout or timeout in (float('inf'), float('-inf')) or timeout <= 0 or timeout > 120):
            raise ValueError('Unsupported AWS API region/service/timeout')
        self._signer, self.region, self.service, self._timeout, self._clock = signer, region, service, timeout, clock
        self._host = service + '.' + region + '.amazonaws.com'
        self._scheme = 'https'
        if test_endpoint is not None:
            if not re.fullmatch(r'http://127.0.0.1:[0-9]{1,5}', test_endpoint):
                raise ValueError('Test endpoint must be loopback HTTP')
            self._scheme, self._host = 'http', test_endpoint[7:]

    def post(self, content_type, body, target=None):
        if isinstance(body, str):
            body = body.encode('utf-8')
        body = bytes(body)
        if (len(body) > 65536 or content_type not in _CONTENT_TYPES
                or (target is not None and not re.fullmatch(r'TrentService\.[A-Za-z]+', target))):
            raise StorageError('Invalid AWS API request')
        headers = {'host': self._host, 'content-type': content_type, 'content-length': str(len(body))}
        if target is not None:
            headers['x-amz-target'] = target
        signer = self._signer.current() if isinstance(self._signer, RefreshingS3Signer) else self._signer
        headers = signer.sign('POST', '/', '', headers, hashlib.sha256(body).hexdigest(),
                              None if self._clock is None else self._clock(), self.service)
        for k, v in headers.items():
            if re.search(r'[\r\n]', k + v):
                raise StorageError('Invalid AWS API header')
        try:
            if self._scheme == 'https':
                conn = http.client.HTTPSConnection(self._host, timeout=self._timeout,
                                                   context=ssl.create_default_context())
            else:
                conn = http.client.HTTPConnection(self._host, timeout=self._timeout)
            conn.request('POST', '/', body=body, headers=headers)
            resp = conn.getresponse()
        except (OSError, http.client.HTTPException):
            raise StorageError('AWS ' + self.service + ' request failed') from None
        try:
            h = {}
            for name, value in resp.getheaders():
                h[name.lower()] = value.strip()
            try:
                data = resp.read(65537)
            except (OSError, http.client.HTTPException):
                raise StorageError('Incomplete AWS ' + self.service + ' response') from None
            status = resp.status
            if (len(data) > 65536 or status < 200
                    or ('content-length' in h
                        and (not re.fullmatch(r'[0-9]+', h['content-length']) or int(h['content-length']) != len(data)))):
                raise StorageError('Incomplete AWS ' + self.service + ' response')
            # Never include response body, request body, tokens or headers in exceptions.
            if status != 200:
                raise StorageError('AWS ' + self.service + ' HTTP ' + str(status))
            return data
        finally:
            conn.close()

    def __repr__(self):
        return 'AwsApi(region=%r, service=%r)' % (self.region, self.service)

    def __reduce__(self):
        raise TypeError('AWS clients cannot be serialized')


_CRED_FIELD = re.compile(rb'<(AccessKeyId|SecretAccessKey|SessionToken|Expiration)>([^<]+)</\1>\s*')
_ROOT = re.compile(
    rb'\s*(?:<\?xml version="1\.0"(?: encoding="UTF-8")?\?>\s*)?'
    rb'<AssumeRoleResponse xmlns="https://sts\.amazonaws\.com/doc/2011-06-15/">\s*<AssumeRoleResult>(.*?)'
    rb'</AssumeRoleResult>\s*<ResponseMetadata>\s*<RequestId>[A-Za-z0-9-]+</RequestId>\s*</ResponseMetadata>\s*'
    rb'</AssumeRoleResponse>\s*', re.S)
_EXPIRY = re.compile(rb'(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?(?:Z|\+00:00)')


class AwsSts:
    def __init__(self, api, clock=None):
        if api.service != 'sts':
            raise ValueError('STS client required')
        self._api, self._clock = api, clock or _now

    def _credentials(self, xml):
        """AWS Query protocol. Parse only the documented AssumeRole Credentials XML subset; fail closed."""
        m = None if b'<!' in xml or b'&' in xml else _ROOT.fullmatch(xml)
        if m is None:
            raise StorageError('Unexpected STS AssumeRole XML')
        inner = m.group(1)
        c = re.search(rb'<Credentials>(.*?)</Credentials>', inner, re.S)
        if inner.count(b'<Credentials>') != 1 or inner.count(b'</Credentials>') != 1 or c is None:
            raise StorageError('Missing or ambiguous STS credentials')
        rest = c.group(1).strip(b' \t\n\r\0\x0b')
        v = {}
        while rest != b'':
            f = _CRED_FIELD.match(rest)
            if f is None or f.group(1) in v:
                raise StorageError('Invalid STS credential fields')
            v[f.group(1)] = f.group(2)
            rest = rest[len(f.group(0)):]
        if (len(v) != 4
                or not re.fullmatch(rb'[A-Z0-9]{16,128}', v.get(b'AccessKeyId', b''))
                or not re.fullmatch(rb'[A-Za-z0-9/+=]{20,128}', v.get(b'SecretAccessKey', b''))
                or not re.fullmatch(rb'[!-~]+', v.get(b'SessionToken', b'')) or len(v[b'SessionToken']) > 32768
                or not _EXPIRY.fullmatch(v.get(b'Expiration', b''))):
            raise StorageError('Invalid STS credentials')
        parts = _EXPIRY.fullmatch(v[b'Expiration']).groups()
        expires = utc_timestamp(*map(int, parts))
        if expires is None:
            raise StorageError('Invalid STS expiry')
        if expires <= self._clock():
            raise StorageError('Expired STS credentials')
        return (v[b'AccessKeyId'].decode(), v[b'SecretAccessKey'].decode(), v[b'SessionToken'].decode(), expires)

    def assume_role(self, role_arn, session_name, duration=3600, external_id=None):
        if (not isinstance(role_arn, str) or not re.fullmatch(r'arn:aws:iam::[0-9]{12}:role/[A-Za-z0-9+=,.@_/-]{1,512}', role_arn)
                or not isinstance(session_name, str) or not re.fullmatch(r'[A-Za-z0-9+=,.@_-]{2,64}', session_name)
                or not isinstance(duration, int) or isinstance(duration, bool) or duration < 900 or duration > 43200
                or (external_id is not None and (not isinstance(external_id, str)
                                                 or not re.fullmatch(r'[A-Za-z0-9+=,.@:/_-]{2,1224}', external_id)))):
            raise ValueError('Invalid AssumeRole parameters')
        p = [('Action', 'AssumeRole'), ('Version', '2011-06-15'), ('RoleArn', role_arn),
             ('RoleSessionName', session_name), ('DurationSeconds', str(duration))]
        if external_id is not None:
            p.append(('ExternalId', external_id))
        body = '&'.join(urllib.parse.quote(k, safe='') + '=' + urllib.parse.quote(v, safe='') for k, v in p)
        access, secret, token, expires = self._credentials(
            self._api.post('application/x-www-form-urlencoded; charset=utf-8', body))
        return {'signer': S3Signer(access, secret, token, self._api.region), 'expires': expires}


class AwsKmsMasterKeyProvider:
    """KMS symmetric customer-managed key, pinned key ARN, exact encryption context."""

    def __init__(self, api, key_arn):
        if (api.service != 'kms' or not isinstance(key_arn, str)
                or not re.fullmatch('arn:aws:kms:' + re.escape(api.region)
                                    + r':[0-9]{12}:key/(?:[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}|mrk-[0-9a-f]{32})',
                                    key_arn)):
            raise ValueError('Use a symmetric KMS key ARN in the configured region (not an alias)')
        self._api, self._key_arn = api, key_arn

    @staticmethod
    def _context(context):
        if not isinstance(context, dict) or not context or len(context) > 16:
            raise ValueError('Nonempty KMS context required')
        out = {}
        for k, v in context.items():
            raw = v.encode('utf-8', 'surrogatepass') if isinstance(v, str) else v
            if (not isinstance(k, str) or is_php_int_key(k) or not isinstance(raw, (bytes, bytearray))
                    or not re.fullmatch(r'[A-Za-z0-9_.:-]{1,128}', k) or raw == b'' or len(raw) > 1024
                    or re.search(rb'[\x00-\x1f\x7f]', raw)):
                raise ValueError('Invalid KMS encryption context')
            out[k] = v
        return out

    def _call(self, operation, params):
        try:
            body = json.dumps(params, separators=(',', ':')).replace('/', '\\/')
            body.encode('utf-8')
        except (ValueError, TypeError):
            raise StorageError('Invalid KMS JSON response') from None
        raw = self._api.post('application/x-amz-json-1.1', body, 'TrentService.' + operation)
        try:
            r = json_decode(raw, 32)
        except ValueError:
            raise StorageError('Invalid KMS JSON response') from None
        if not isinstance(r, dict) or r.get('KeyId') != self._key_arn or not isinstance(r.get('KeyId'), str):
            raise StorageError('KMS key identity mismatch')
        return r

    @staticmethod
    def _decode(value, minimum, maximum):
        if not isinstance(value, str) or len(value.encode('utf-8')) > 4 * -(-maximum // 3):
            raise StorageError('Invalid KMS response field')
        b = base64_decode_strict(value)
        if b is None or len(b) < minimum or len(b) > maximum or base64.b64encode(b).decode('ascii') != value:
            raise StorageError('Invalid KMS base64 or length')
        return b

    def generate_wrapped_master(self, context):
        """No plaintext master is returned by this API. Persist the returned binary blob privately."""
        r = self._call('GenerateDataKeyWithoutPlaintext', {
            'KeyId': self._key_arn, 'KeySpec': 'AES_256', 'EncryptionContext': self._context(context)})
        if r.get('Plaintext') is not None:
            raise StorageError('Unexpected plaintext KMS response')
        return self._decode(r.get('CiphertextBlob'), 1, 6144)

    def unwrap_master(self, wrapped, context):
        wrapped = bytes(wrapped)
        if wrapped == b'' or len(wrapped) > 6144:
            raise StorageError('Invalid KMS envelope')
        r = self._call('Decrypt', {
            'KeyId': self._key_arn, 'CiphertextBlob': base64.b64encode(wrapped).decode('ascii'),
            'EncryptionAlgorithm': 'SYMMETRIC_DEFAULT', 'EncryptionContext': self._context(context)})
        if r.get('EncryptionAlgorithm') is not None and r['EncryptionAlgorithm'] != 'SYMMETRIC_DEFAULT':
            raise StorageError('KMS algorithm mismatch')
        return self._decode(r.get('Plaintext'), 32, 32)


class AwsCloudConfig:
    """Explicit environment integration. Not the AWS SDK credential chain."""

    @staticmethod
    def _env(name):
        v = os.environ.get(name)
        if v is None:
            return None
        if v == '':
            raise StorageError('Empty configuration: ' + name)
        return v

    @classmethod
    def signer(cls, region):
        role, session, external = (cls._env('GRUGLETDB_AWS_ROLE_ARN'), cls._env('GRUGLETDB_AWS_ROLE_SESSION'),
                                   cls._env('GRUGLETDB_AWS_EXTERNAL_ID'))
        if role is None:
            if session is not None or external is not None:
                raise StorageError('Role settings require role ARN')
            return S3Signer.from_environment(region)

        def load():
            base = S3Signer.from_environment(region)
            return AwsSts(AwsApi(base, region, 'sts')).assume_role(role, session or 'grugletdb', 3600, external)
        return RefreshingS3Signer(load)

    @classmethod
    def kms(cls, signer, region):
        arn = cls._env('GRUGLETDB_KMS_KEY_ARN')
        if arn is None:
            raise StorageError('Missing GRUGLETDB_KMS_KEY_ARN')
        return AwsKmsMasterKeyProvider(AwsApi(signer, region, 'kms'), arn)

    @classmethod
    def context(cls):
        domain = cls._env('GRUGLETDB_KMS_DOMAIN')
        if domain is None:
            raise StorageError('Missing GRUGLETDB_KMS_DOMAIN')
        return {'grugletdb-domain': domain}

    @classmethod
    def encryption(cls, signer, region, local_store):
        from .keyenvelope import KeyEnvelope
        wrapped, key, domain = (cls._env('GRUGLETDB_KMS_WRAPPED_FILE'), cls._env('GRUGLETDB_KMS_KEY_ARN'),
                                cls._env('GRUGLETDB_KMS_DOMAIN'))
        if wrapped is None and key is None and domain is None:
            return KeyEnvelope.from_environment(local_store)
        if wrapped is None or key is None or domain is None:
            raise StorageError('Incomplete KMS configuration')
        for name in ('GRUGLETDB_KEY_FILE', 'GRUGLETDB_KEY_ENVELOPE', 'GRUGLETDB_KEK_FILE', 'GRUGLETDB_GCM_BUDGET'):
            if cls._env(name) is not None:
                raise StorageError('KMS configuration cannot be combined with local key/budget configuration')
        return KeyEnvelope.from_external(cls.kms(signer, region), KeyEnvelope.read_external_file(wrapped, local_store),
                                         cls.context())
