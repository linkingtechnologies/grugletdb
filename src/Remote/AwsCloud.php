<?php

declare(strict_types=1);

namespace GrugletDB;

require_once __DIR__ . '/../Environment.php';

// SPDX-License-Identifier: LGPL-3.0-only
// EXPERIMENTAL: remote backend, not production-qualified (see docs/remote/README.md).
// Original AWS Query/JSON transport; uses the existing MIT-derived SigV4 signer.
require_once __DIR__ . '/S3Signer.php';
require_once __DIR__ . '/../KeyEnvelope.php';

/** Commercial AWS regional endpoints only. No redirects, no implicit retries, bounded bodies. */
final class AwsApi {
    private string $endpoint;
    private string $host;

    public function __construct(
        private S3Signer|RefreshingS3Signer $signer,
        public readonly string $region,
        public readonly string $service,
        ?string $testEndpoint = null,
        private float $timeout = 10.0
    ) {
        if (
            !preg_match('/\A[a-z]{2}(?:-[a-z]+)+-[0-9]+\z/D', $region)
                || str_starts_with($region, 'cn-')
                || str_starts_with($region, 'us-gov-')
                || str_contains($region, '-iso')
                || !in_array($service, ['sts', 'kms'], true)
                || !is_finite($timeout)
                || $timeout <= 0
                || $timeout > 120
        )
            throw new \InvalidArgumentException('Unsupported AWS API region/service/timeout');
        $this->host = $service . '.' . $region . '.amazonaws.com';
        $this->endpoint = 'https://' . $this->host;
        // Explicit constructor-only test seam. Never take this from an environment variable.
        if ($testEndpoint !== null) {
            if (!preg_match('/\Ahttp:\/\/127\.0\.0\.1:[0-9]{1,5}\z/D', $testEndpoint))
                throw new \InvalidArgumentException('Test endpoint must be loopback HTTP');
            $this->endpoint = $testEndpoint;
            $this->host = substr($testEndpoint, 7);
        }
    }

    public function post(string $contentType, #[\SensitiveParameter] string $body, ?string $target = null): string {
        if (
            strlen($body) > 65536
                || !in_array(
                    $contentType,
                    ['application/x-www-form-urlencoded; charset=utf-8', 'application/x-amz-json-1.1'],
                    true
                )
                || ($target !== null && !preg_match('/\ATrentService\.[A-Za-z]+\z/D', $target))
        )
            throw new StorageError('Invalid AWS API request');
        $headers = ['host' => $this->host, 'content-type' => $contentType, 'content-length' => (string) strlen($body)];
        if ($target !== null) $headers['x-amz-target'] = $target;
        $signer = $this->signer instanceof RefreshingS3Signer ? $this->signer->current() : $this->signer;
        $headers = $signer->signRequest('POST', '/', '', $headers, hash('sha256', $body), service: $this->service);
        $lines = [];
        foreach ($headers as $k => $v) {
            if (preg_match('/[\r\n]/', $k . $v)) throw new StorageError('Invalid AWS API header');
            $lines[] = "$k: $v";
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $lines),
                'content' => $body,
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
                'timeout' => $this->timeout,
                'protocol_version' => 1.1
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false]
        ]);
        $f = @fopen($this->endpoint . '/', 'rb', false, $ctx);
        if ($f === false) throw new StorageError('AWS ' . $this->service . ' request failed');
        try {
            $m = stream_get_meta_data($f);
            $status = 0;
            $h = [];
            foreach ($m['wrapper_data'] ?? [] as $line) {
                if (preg_match('/\AHTTP\/\S+ (\d{3})/', $line, $a)) {
                    $status = (int) $a[1];
                    $h = [];
                    continue;
                }
                $pos = strpos($line, ':');
                if ($pos !== false) $h[strtolower(substr($line, 0, $pos))] = trim(substr($line, $pos + 1));
            }
            $bytes = stream_get_contents($f, 65537);
            $after = stream_get_meta_data($f);
            if (
                $bytes === false
                    || strlen($bytes) > 65536
                    || ($after['timed_out'] ?? false)
                    || $status < 200
                    || (
                        isset($h['content-length'])
                            && (
                                !preg_match('/\A[0-9]+\z/D', $h['content-length'])
                                    || (int) $h['content-length'] !== strlen($bytes)
                            )
                    )
            )
                throw new StorageError('Incomplete AWS ' . $this->service . ' response');
            // Never include response body, request body, tokens or headers in exceptions.
            if ($status !== 200) throw new StorageError('AWS ' . $this->service . ' HTTP ' . $status);
            return $bytes;
        } finally {
            fclose($f);
        }
    }

    public function __debugInfo(): array {
        return ['region' => $this->region, 'service' => $this->service];
    }

    public function __serialize(): array {
        throw new \LogicException('AWS clients cannot be serialized');
    }

    public function __unserialize(array $data): void {
        throw new \LogicException('AWS clients cannot be unserialized');
    }
}

final class AwsSts {
    public function __construct(private AwsApi $api) {
        if ($api->service !== 'sts') throw new \InvalidArgumentException('STS client required');
    }

    /** AWS Query protocol. Parse only the documented AssumeRole Credentials XML subset.
     * No general XML processing, external entities, DTD, namespaces other than the fixed root.
     * Fail closed on unexpected credential structure; PHP XML extensions not required.
     */
    private static function credentials(#[\SensitiveParameter] string $xml): array {
        if (
            str_contains($xml, '<!')
                || str_contains($xml, '&')
                || !preg_match(
                    '~\A\s*(?:<\?xml version="1\.0"(?: encoding="UTF-8")?\?>\s*)?<AssumeRoleResponse xmlns="https://sts\.amazonaws\.com/doc/2011-06-15/">\s*<AssumeRoleResult>(.*?)</AssumeRoleResult>\s*<ResponseMetadata>\s*<RequestId>[A-Za-z0-9-]+</RequestId>\s*</ResponseMetadata>\s*</AssumeRoleResponse>\s*\z~sD',
                    $xml,
                    $m
                )
        )
            throw new StorageError('Unexpected STS AssumeRole XML');
        if (
            substr_count($m[1], '<Credentials>') !== 1
                || substr_count($m[1], '</Credentials>') !== 1
                || !preg_match('~<Credentials>(.*?)</Credentials>~s', $m[1], $c)
        )
            throw new StorageError('Missing or ambiguous STS credentials');
        $rest = trim($c[1]);
        $v = [];
        while ($rest !== '') {
            if (
                !preg_match('~\A<(AccessKeyId|SecretAccessKey|SessionToken|Expiration)>([^<]+)</\1>\s*~D', $rest, $f)
                    || isset($v[$f[1]])
            )
                throw new StorageError('Invalid STS credential fields');
            $v[$f[1]] = $f[2];
            $rest = substr($rest, strlen($f[0]));
        }
        if (
            count($v) !== 4
                || !preg_match('/\A[A-Z0-9]{16,128}\z/D', $v['AccessKeyId'] ?? '')
                || !preg_match('~\A[A-Za-z0-9/+=]{20,128}\z~D', $v['SecretAccessKey'] ?? '')
                || !preg_match('/\A[!-~]+\z/D', $v['SessionToken'] ?? '')
                || strlen($v['SessionToken']) > 32768
                || !preg_match(
                    '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|\+00:00)\z/D',
                    $v['Expiration'] ?? ''
                )
        )
            throw new StorageError('Invalid STS credentials');
        try {
            $d = new \DateTimeImmutable($v['Expiration']);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] || $errors['error_count']))
                throw new \RuntimeException();
            $expires = $d->getTimestamp();
        } catch (\Throwable) {
            throw new StorageError('Invalid STS expiry');
        }
        if ($expires <= time()) throw new StorageError('Expired STS credentials');
        return [
            'access' => $v['AccessKeyId'],
            'secret' => $v['SecretAccessKey'],
            'token' => $v['SessionToken'],
            'expires' => $expires
        ];
    }

    public function assumeRole(
        string $roleArn,
        string $sessionName,
        int $duration = 3600,
        #[\SensitiveParameter] ? string $externalId = null
    ): array {
        if (
            !preg_match('~\Aarn:aws:iam::[0-9]{12}:role/[A-Za-z0-9+=,.@_/-]{1,512}\z~D', $roleArn)
                || !preg_match('/\A[A-Za-z0-9+=,.@_-]{2,64}\z/D', $sessionName)
                || $duration < 900
                || $duration > 43200
                || ($externalId !== null && !preg_match('~\A[A-Za-z0-9+=,.@:/_-]{2,1224}\z~D', $externalId))
        )
            throw new \InvalidArgumentException('Invalid AssumeRole parameters');
        $p = [
            'Action' => 'AssumeRole',
            'Version' => '2011-06-15',
            'RoleArn' => $roleArn,
            'RoleSessionName' => $sessionName,
            'DurationSeconds' => $duration
        ];
        if ($externalId !== null) $p['ExternalId'] = $externalId;
        $v = self::credentials(
            $this->api->post(
                'application/x-www-form-urlencoded; charset=utf-8',
                http_build_query($p, '', '&', PHP_QUERY_RFC3986)
            )
        );
        return [
            'signer' => new S3Signer($v['access'], $v['secret'], $v['token'], $this->api->region),
            'expires' => $v['expires']
        ];
    }
}

/** KMS symmetric customer-managed key, pinned key ARN, exact encryption context. */
final class AwsKmsMasterKeyProvider implements ExternalMasterKeyProvider {
    public function __construct(private AwsApi $api, private string $keyArn) {
        if (
            $api->service !== 'kms'
                || !preg_match(
                    '~\Aarn:aws:kms:' . preg_quote($api->region, '~')
                        . ':[0-9]{12}:key/(?:[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}|mrk-[0-9a-f]{32})\z~D',
                    $keyArn
                )
        )
            throw new \InvalidArgumentException('Use a symmetric KMS key ARN in the configured region (not an alias)');
    }

    private static function context(array $context): object {
        if (!$context || count($context) > 16) throw new \InvalidArgumentException('Nonempty KMS context required');
        foreach ($context as $k => $v)
            if (
                !is_string($k)
                    || !is_string($v)
                    || !preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/D', $k)
                    || $v === ''
                    || strlen($v) > 1024
                    || preg_match('/[\x00-\x1f\x7f]/', $v)
            )
                throw new \InvalidArgumentException('Invalid KMS encryption context');
        return (object) $context;
    }

    private function call(string $operation, #[\SensitiveParameter] array $params): array {
        try {
            $r = json_decode(
                $this->api->post(
                    'application/x-amz-json-1.1',
                    json_encode($params, JSON_THROW_ON_ERROR),
                    'TrentService.' . $operation
                ),
                true,
                32,
                JSON_THROW_ON_ERROR
            );
        } catch (\JsonException) {
            throw new StorageError('Invalid KMS JSON response');
        }
        if (!is_array($r) || ($r['KeyId'] ?? null) !== $this->keyArn)
            throw new StorageError('KMS key identity mismatch');
        return $r;
    }

    private static function decode(#[\SensitiveParameter] mixed $value, int $min, int $max): string {
        if (!is_string($value) || strlen($value) > 4 * (int) ceil($max / 3))
            throw new StorageError('Invalid KMS response field');
        $b = base64_decode($value, true);
        if ($b === false || strlen($b) < $min || strlen($b) > $max || base64_encode($b) !== $value)
            throw new StorageError('Invalid KMS base64 or length');
        return $b;
    }

    /** No plaintext master is returned by this API. Persist the returned binary blob privately. */
    public function generateWrappedMaster(array $context): string {
        $r = $this->call('GenerateDataKeyWithoutPlaintext', [
            'KeyId' => $this->keyArn,
            'KeySpec' => 'AES_256',
            'EncryptionContext' => self::context($context)
        ]);
        if (isset($r['Plaintext'])) throw new StorageError('Unexpected plaintext KMS response');
        return self::decode($r['CiphertextBlob'] ?? null, 1, 6144);
    }

    public function unwrapMaster(#[\SensitiveParameter] string $wrapped, array $context): string {
        if ($wrapped === '' || strlen($wrapped) > 6144) throw new StorageError('Invalid KMS envelope');
        $r = $this->call('Decrypt', [
            'KeyId' => $this->keyArn,
            'CiphertextBlob' => base64_encode($wrapped),
            'EncryptionAlgorithm' => 'SYMMETRIC_DEFAULT',
            'EncryptionContext' => self::context($context)
        ]);
        if (isset($r['EncryptionAlgorithm']) && $r['EncryptionAlgorithm'] !== 'SYMMETRIC_DEFAULT')
            throw new StorageError('KMS algorithm mismatch');
        return self::decode($r['Plaintext'] ?? null, 32, 32);
    }
}

/** Explicit environment integration. Not the AWS SDK credential chain. */
final class AwsCloudConfig {
    private static function env(string $name): ?string {
        $v = Environment::get($name);
        if ($v === false) return null;
        if ($v === '') throw new StorageError('Empty configuration: ' . $name);
        return $v;
    }

    public static function signer(string $region): S3Signer | RefreshingS3Signer {
        $role = self::env('GRUGLETDB_AWS_ROLE_ARN');
        $session = self::env('GRUGLETDB_AWS_ROLE_SESSION');
        $external = self::env('GRUGLETDB_AWS_EXTERNAL_ID');
        if ($role === null) {
            if ($session !== null || $external !== null) throw new StorageError('Role settings require role ARN');
            return S3Signer::fromEnvironmentVariables($region);
        }
        return new RefreshingS3Signer(static function () use ($region, $role, $session, $external) {
            $base = S3Signer::fromEnvironmentVariables($region);
            return (new AwsSts(new AwsApi($base, $region, 'sts')))->assumeRole(
                $role,
                $session ?? 'grugletdb',
                3600,
                $external
            );
        });
    }

    public static function kms(S3Signer|RefreshingS3Signer $signer, string $region): AwsKmsMasterKeyProvider {
        return new AwsKmsMasterKeyProvider(
            new AwsApi($signer, $region, 'kms'),
            self::env('GRUGLETDB_KMS_KEY_ARN') ?? throw new StorageError('Missing GRUGLETDB_KMS_KEY_ARN')
        );
    }

    public static function context(): array {
        return [
            'grugletdb-domain' => self::env('GRUGLETDB_KMS_DOMAIN')
                ?? throw new StorageError('Missing GRUGLETDB_KMS_DOMAIN')
        ];
    }

    public static function encryption(
        S3Signer|RefreshingS3Signer $signer,
        string $region,
        string $localStore
    ): ?EncryptionProvider {
        $wrapped = self::env('GRUGLETDB_KMS_WRAPPED_FILE');
        $key = self::env('GRUGLETDB_KMS_KEY_ARN');
        $domain = self::env('GRUGLETDB_KMS_DOMAIN');
        if ($wrapped === null && $key === null && $domain === null) return KeyEnvelope::fromEnvironment($localStore);
        if ($wrapped === null || $key === null || $domain === null)
            throw new StorageError('Incomplete KMS configuration');
        foreach (
            ['GRUGLETDB_KEY_FILE', 'GRUGLETDB_KEY_ENVELOPE', 'GRUGLETDB_KEK_FILE', 'GRUGLETDB_GCM_BUDGET'] as $name
        )
            if (self::env($name) !== null)
                throw new StorageError('KMS configuration cannot be combined with local key/budget configuration');
        return KeyEnvelope::fromExternal(
            self::kms($signer, $region),
            KeyEnvelope::readExternalFile($wrapped, $localStore),
            self::context()
        );
    }
}

// Legacy PHP type names; native declarations above are authoritative.
