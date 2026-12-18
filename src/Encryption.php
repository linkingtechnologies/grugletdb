<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Optional OpenSSL provider. No cryptographic primitives implemented in PHP.
interface EncryptionProvider {
    public function domain(): string;

    public function objectId(string $bytes): string;

    public function seal(string $purpose, string $bytes): string;

    public function open(string $purpose, string $envelope): string;
}

final class Aes256Gcm implements EncryptionProvider {
    private const MAGIC = 'GDE1';
    private string $encKey;
    private string $idKey;
    private string $domain;

    public function __construct(#[\SensitiveParameter] string $masterKey) {
        if (strlen($masterKey) !== 32) throw new \InvalidArgumentException('Encryption key must be 32 random bytes');
        if (
            !function_exists('openssl_encrypt')
                || !function_exists('openssl_decrypt')
                || !in_array('aes-256-gcm', openssl_get_cipher_methods(), true)
        )
            throw new StorageError('AES-256-GCM requires PHP OpenSSL');
        $this->encKey = hash_hkdf('sha256', $masterKey, 32, 'GrugletDB M52 encryption v1');
        $this->idKey = hash_hkdf('sha256', $masterKey, 32, 'GrugletDB M52 object identity v1');
        $this->domain = hash_hmac('sha256', 'GrugletDB M52 domain v1', $this->idKey);
    }

    public static function fromKeyFile(string $path): self {
        $key = @file_get_contents($path);
        if ($key === false) throw new StorageError('Cannot read encryption key file');
        return new self($key);
    }

    private function __clone() {}

    public function __serialize(): array {
        throw new \LogicException('Encryption keys cannot be serialized');
    }

    public function __unserialize(array $data): void {
        throw new \LogicException('Encryption keys cannot be unserialized');
    }

    public function __debugInfo(): array {
        return ['provider' => 'AES-256-GCM', 'domain' => $this->domain];
    }

    public function domain(): string {
        return $this->domain;
    }

    public function objectId(string $bytes): string {
        return hash_hmac('sha256', "object\0" . $bytes, $this->idKey);
    }

    private function aad(string $purpose): string {
        return self::MAGIC . "\0" . $this->domain . "\0" . $purpose;
    }

    public function seal(string $purpose, #[\SensitiveParameter] string $bytes): string {
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(
            $bytes, 'aes-256-gcm', $this->encKey, OPENSSL_RAW_DATA, $nonce, $tag, $this->aad($purpose), 16
        );
        if ($cipher === false || strlen($tag) !== 16) throw new StorageError('Encryption failed');
        return self::MAGIC . $nonce . $tag . $cipher;
    }

    public function open(string $purpose, string $envelope): string {
        if (strlen($envelope) < 32 || substr($envelope, 0, 4) !== self::MAGIC)
            throw new StorageError('Invalid encrypted envelope');
        $plain = openssl_decrypt(
            substr($envelope, 32),
            'aes-256-gcm',
            $this->encKey,
            OPENSSL_RAW_DATA,
            substr($envelope, 4, 12),
            substr($envelope, 16, 16),
            $this->aad($purpose)
        );
        if ($plain === false) throw new StorageError('Encrypted envelope authentication failed');
        return $plain;
    }
}

// Legacy PHP type names; native declarations above are authoritative.
