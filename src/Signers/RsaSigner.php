<?php

namespace Anil\EPay\Signers;

use Anil\EPay\Exceptions\ConfigurationException;
use OpenSSLAsymmetricKey;

/**
 * SHA256withRSA signing using a PKCS#12 (.pfx) bundle or a PEM private key.
 * Used by connectIPS and NepalPay QR.
 */
final class RsaSigner
{
    private ?OpenSSLAsymmetricKey $privateKey = null;

    private ?OpenSSLAsymmetricKey $publicKey = null;

    private function __construct() {}

    public static function fromPfx(string $path, string $password): self
    {
        if (! is_readable($path)) {
            throw new ConfigurationException("PFX file [{$path}] is not readable.");
        }
        $certs = [];
        if (! openssl_pkcs12_read((string) file_get_contents($path), $certs, $password)) {
            throw new ConfigurationException("Unable to read PFX [{$path}]: ".(openssl_error_string() ?: 'wrong password or corrupt file'));
        }
        $self = new self;
        $self->privateKey = openssl_pkey_get_private($certs['pkey']) ?: throw new ConfigurationException('PFX does not contain a private key.');
        if (! empty($certs['cert'])) {
            $self->publicKey = openssl_pkey_get_public($certs['cert']) ?: null;
        }

        return $self;
    }

    public static function fromPem(string $privateKeyPem, ?string $passphrase = null, ?string $publicKeyPem = null): self
    {
        $self = new self;
        $self->privateKey = openssl_pkey_get_private($privateKeyPem, $passphrase) ?: throw new ConfigurationException('Invalid PEM private key.');
        if ($publicKeyPem) {
            $self->publicKey = openssl_pkey_get_public($publicKeyPem) ?: throw new ConfigurationException('Invalid PEM public key.');
        }

        return $self;
    }

    public static function publicOnly(string $publicKeyOrCertPem): self
    {
        $self = new self;
        $self->publicKey = openssl_pkey_get_public($publicKeyOrCertPem) ?: throw new ConfigurationException('Invalid PEM public key / certificate.');

        return $self;
    }

    public function signBase64(string $message): string
    {
        if (! $this->privateKey) {
            throw new ConfigurationException('No private key loaded for signing.');
        }
        $sig = '';
        if (! openssl_sign($message, $sig, $this->privateKey, OPENSSL_ALGO_SHA256)) {
            throw new ConfigurationException('openssl_sign failed: '.(openssl_error_string() ?: 'unknown'));
        }

        return base64_encode($sig);
    }

    public function verifyBase64(string $message, string $signature): bool
    {
        if (! $this->publicKey) {
            throw new ConfigurationException('No public key loaded for verification.');
        }
        $bin = base64_decode($signature, true);
        if ($bin === false) {
            return false;
        }

        return openssl_verify($message, $bin, $this->publicKey, OPENSSL_ALGO_SHA256) === 1;
    }

    public function hasPublicKey(): bool
    {
        return $this->publicKey !== null;
    }
}
