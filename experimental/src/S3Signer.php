<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: MIT
// Copyright (c) 2022 Matthieu Napoli. See licenses/simple-s3-MIT.txt.
// Extracted from simple-s3 src/SimpleS3.php, revision 1dcb740603510a01cce057346c14087531b688be.
// Adapted namespace, constructor, visibility and deterministic timestamp for testing.
final class S3Signer {
    public function __construct(
        private string $accessKeyId,
        #[\SensitiveParameter] private string $secretKey,
        #[\SensitiveParameter] private ?string $sessionToken,
        private string $region
    ) {
        if (
            !preg_match('/\A[A-Za-z0-9]+\z/D', $accessKeyId)
                || $secretKey === ''
                || !preg_match('/\A[a-z0-9-]+\z/D', $region)
                || ($sessionToken !== null && preg_match('/[\r\n]/', $sessionToken))
        )
            throw new \InvalidArgumentException('Invalid S3 credentials or region');
    }

    // Adapted simple-s3::fromEnvironmentVariables (MIT, same preserved donor).
    // getenv() also works with php -n; token is optional, missing required values fail closed.
    public static function fromEnvironmentVariables(string $region): self {
        $access = getenv('AWS_ACCESS_KEY_ID');
        $secret = getenv('AWS_SECRET_ACCESS_KEY');
        $token = getenv('AWS_SESSION_TOKEN');
        if ($access === false || $secret === false)
            throw new \InvalidArgumentException('Missing AWS environment credentials');
        return new self($access, $secret, $token === false || $token === '' ? null : $token, $region);
    }

    public function __debugInfo(): array {
        return ['region' => $this->region];
    }

    public function __serialize(): array {
        throw new \LogicException('Credentials cannot be serialized');
    }

    public function __unserialize(array $data): void {
        throw new \LogicException('Credentials cannot be unserialized');
    }

    public function signRequest(
        string $httpVerb, string $uriPath, string $queryString, array $headers, string $bodyHash,
        ?int $timestamp = null, string $service = 's3'
    ): array {
        if (!in_array($service, ['s3', 'sts', 'kms'], true))
            throw new \InvalidArgumentException('Unsupported signing service');
        $dateAsText = gmdate('Ymd', $timestamp ?? time());
        $timeAsText = gmdate('Ymd\THis\Z', $timestamp ?? time());
        $scope = "$dateAsText/{$this->region}/{$service}/aws4_request";
        $bodySignature = $bodyHash;

        $headers['x-amz-date'] = $timeAsText;
        $headers['x-amz-content-sha256'] = $bodySignature;
        if ($this->sessionToken) {
            $headers['x-amz-security-token'] = $this->sessionToken;
        }

        // Ensure the headers always have the same order to have a valid AWS signature
        $headers = $this->sortHeadersByName($headers);

        // https://docs.aws.amazon.com/AmazonS3/latest/API/sig-v4-header-based-auth.html
        $headerNamesAsString = implode(';', array_map('strtolower', array_keys($headers)));
        $headerString = '';
        foreach ($headers as $key => $value) {
            $headerString .= strtolower($key) . ':' . trim($value) . "\n";
        }

        $canonicalRequest = "$httpVerb\n$uriPath\n$queryString\n$headerString\n$headerNamesAsString\n$bodySignature";

        $stringToSign = "AWS4-HMAC-SHA256\n$timeAsText\n$scope\n" . hash('sha256', $canonicalRequest);
        $signingKey = hash_hmac(
            'sha256',
            'aws4_request',
            hash_hmac(
                'sha256',
                $service,
                hash_hmac(
                    'sha256',
                    $this->region,
                    hash_hmac('sha256', $dateAsText, 'AWS4' . $this->secretKey, true),
                    true,
                ),
                true,
            ),
            true,
        );
        $signature = hash_hmac('sha256', $stringToSign, $signingKey);

        $headers['authorization'] = "AWS4-HMAC-SHA256 Credential={$this->accessKeyId}/$scope,SignedHeaders=$headerNamesAsString,Signature=$signature";

        return $headers;
    }

    private function sortHeadersByName(array $headers): array {
        ksort($headers, SORT_STRING | SORT_FLAG_CASE);
        return $headers;
    }
}

// Original GrugletDB credential lifecycle adapter. Callback performs external
// credential acquisition; this class does not implement STS or retry writes.
final class RefreshingS3Signer {
    private ?S3Signer $signer = null;
    private int $expires = 0;

    public function __construct(private \Closure $load, private int $refreshBefore = 120) {
        if ($refreshBefore < 0 || $refreshBefore > 900)
            throw new \InvalidArgumentException('Invalid credential refresh margin');
    }

    public function current(): S3Signer {
        if ($this->signer !== null && $this->expires - time() > $this->refreshBefore) return $this->signer;
        try {
            $result = ($this->load)();
        } catch (\Throwable) {
            throw new \RuntimeException('S3 credential refresh failed');
        }
        if (
            !is_array($result)
                || !(($result['signer'] ?? null) instanceof S3Signer)
                || !is_int($result['expires'] ?? null)
                || $result['expires'] - time() <= $this->refreshBefore
        )
            throw new \RuntimeException('Invalid or expiring S3 credentials');
        $this->signer = $result['signer'];
        $this->expires = $result['expires'];
        return $this->signer;
    }

    public function __debugInfo(): array {
        return ['expires' => $this->expires, 'refreshBefore' => $this->refreshBefore];
    }

    public function __serialize(): array {
        throw new \LogicException('Credential provider cannot be serialized');
    }

    public function __unserialize(array $data): void {
        throw new \LogicException('Credential provider cannot be unserialized');
    }
}

// Legacy PHP type names; native declarations above are authoritative.
