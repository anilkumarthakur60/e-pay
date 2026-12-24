<?php

namespace Anil\EPay\Signers;

use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\InvalidSignatureException;
use OpenSSLAsymmetricKey;

/**
 * Signed and encrypted messages for 2C2P PACO: a JWS (PS256) inside a JWE (RSA-OAEP, A128CBC-HS256), both compact.
 * Only these algorithms are accepted, whatever a token's header asks for.
 *
 * RFC 7515 (JWS), RFC 7516 (JWE), RFC 7518 sections 3.5, 4.3 and 5.2.3, RFC 8017 section 9.1 (PSS).
 */
final class JoseCodec
{
    private const JWS = ['alg' => 'PS256', 'typ' => 'JWT'];

    private const JWE = ['alg' => 'RSA-OAEP', 'enc' => 'A128CBC-HS256'];

    private const HASH_BYTES = 32;

    private readonly OpenSSLAsymmetricKey $signingKey;

    private readonly OpenSSLAsymmetricKey $decryptionKey;

    private readonly OpenSSLAsymmetricKey $encryptionKey;

    private readonly OpenSSLAsymmetricKey $verificationKey;

    /**
     * Keys are PEM, or the bare base64 line the bank issues.
     *
     * @param  string  $signingKey  our private key, signs what we send
     * @param  string  $decryptionKey  our private key, opens what we receive
     * @param  string  $encryptionKey  the other side's public key, seals what we send
     * @param  string  $verificationKey  the other side's public key, checks what we receive
     */
    public function __construct(
        #[\SensitiveParameter] string $signingKey,
        #[\SensitiveParameter] string $decryptionKey,
        string $encryptionKey,
        string $verificationKey,
        private readonly string $encryptionKeyId,
    ) {
        $this->signingKey = self::privateKey($signingKey, 'merchant signing key');
        $this->decryptionKey = self::privateKey($decryptionKey, 'merchant decryption key');
        $this->encryptionKey = self::publicKey($encryptionKey, 'provider encryption key');
        $this->verificationKey = self::publicKey($verificationKey, 'provider signing key');
    }

    /** @param array<string, mixed> $claims */
    public function encode(array $claims): string
    {
        $signed = self::encodeJson(self::JWS).'.'.self::encodeJson($claims);
        $signed .= '.'.self::toBase64Url($this->sign($signed));

        $header = self::encodeJson(self::JWE + ['kid' => $this->encryptionKeyId, 'typ' => 'JWT']);
        $key = random_bytes(self::HASH_BYTES);
        $iv = random_bytes(16);
        $text = openssl_encrypt($signed, 'aes-128-cbc', substr($key, 16), OPENSSL_RAW_DATA, $iv);
        if ($text === false || ! openssl_public_encrypt($key, $sealedKey, $this->encryptionKey, OPENSSL_PKCS1_OAEP_PADDING)) {
            throw new ConfigurationException('The message could not be encrypted; check the provider encryption key.');
        }

        return implode('.', [$header, ...array_map(self::toBase64Url(...), [$sealedKey, $iv, $text, self::tag($key, $header, $iv, $text)])]);
    }

    /**
     * Open a token and check who signed it. The caller still has to check the claims.
     *
     * @return array<string, mixed>
     */
    public function decode(string $token): array
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 5) {
            throw self::refused();
        }
        [$sealedKey, $iv, $text, $tag] = array_map(self::fromBase64Url(...), array_slice($parts, 1));
        self::assertHeader($parts[0], self::JWE);

        if (! openssl_private_decrypt($sealedKey, $key, $this->decryptionKey, OPENSSL_PKCS1_OAEP_PADDING)
            || strlen($key) !== self::HASH_BYTES || strlen($iv) !== 16
            || ! hash_equals(self::tag($key, $parts[0], $iv, $text), $tag)) {
            throw self::refused();
        }

        $signed = explode('.', (string) openssl_decrypt($text, 'aes-128-cbc', substr($key, 16), OPENSSL_RAW_DATA, $iv));
        if (count($signed) !== 3) {
            throw self::refused();
        }
        self::assertHeader($signed[0], ['alg' => 'PS256']);
        if (! $this->isSignedBy("{$signed[0]}.{$signed[1]}", self::fromBase64Url($signed[2]))) {
            throw self::refused();
        }

        return self::decodeJson($signed[1]);
    }

    // ---------------------------------------------------------------- PS256: RSASSA-PSS, SHA-256, 32-byte salt

    private function sign(string $message): string
    {
        [$emBits, $size] = self::sizes($this->signingKey);
        $emLength = intdiv($emBits + 7, 8);
        $salt = random_bytes(self::HASH_BYTES);
        $hash = hash('sha256', str_repeat("\0", 8).hash('sha256', $message, true).$salt, true);
        $block = str_repeat("\0", $emLength - 2 * self::HASH_BYTES - 2)."\x01".$salt;
        $masked = $block ^ self::mask($hash, strlen($block));
        $masked[0] = chr(ord($masked[0]) & (0xFF >> (8 * $emLength - $emBits)));

        $padded = str_pad($masked.$hash."\xbc", $size, "\0", STR_PAD_LEFT);
        if (! openssl_private_encrypt($padded, $signature, $this->signingKey, OPENSSL_NO_PADDING)) {
            throw new ConfigurationException('The message could not be signed; check the merchant signing key.');
        }

        return $signature;
    }

    private function isSignedBy(string $message, string $signature): bool
    {
        [$emBits, $size] = self::sizes($this->verificationKey);
        if (strlen($signature) !== $size || ! openssl_public_decrypt($signature, $padded, $this->verificationKey, OPENSSL_NO_PADDING)) {
            return false;
        }
        $emLength = intdiv($emBits + 7, 8);
        $padded = str_pad($padded, $size, "\0", STR_PAD_LEFT);
        $encoded = substr($padded, $size - $emLength);
        $blockLength = $emLength - self::HASH_BYTES - 1;
        $masked = substr($encoded, 0, $blockLength);
        $hash = substr($encoded, $blockLength, self::HASH_BYTES);
        $keep = 0xFF >> (8 * $emLength - $emBits);
        if (trim(substr($padded, 0, $size - $emLength), "\0") !== '' || $encoded[-1] !== "\xbc" || (ord($masked[0]) & ~$keep) !== 0) {
            return false;
        }

        $block = $masked ^ self::mask($hash, $blockLength);
        $block[0] = chr(ord($block[0]) & $keep);
        $salt = substr($block, -self::HASH_BYTES);
        $prefix = str_repeat("\0", $blockLength - self::HASH_BYTES - 1)."\x01";

        return hash_equals($prefix, substr($block, 0, -self::HASH_BYTES))
            && hash_equals(hash('sha256', str_repeat("\0", 8).hash('sha256', $message, true).$salt, true), $hash);
    }

    /** MGF1 with SHA-256. */
    private static function mask(string $seed, int $length): string
    {
        $mask = '';
        for ($counter = 0; strlen($mask) < $length; $counter++) {
            $mask .= hash('sha256', $seed.pack('N', $counter), true);
        }

        return substr($mask, 0, $length);
    }

    /** @return array{0: int, 1: int} bits of the encoded message, and bytes of the key */
    private static function sizes(OpenSSLAsymmetricKey $key): array
    {
        $bits = (int) (openssl_pkey_get_details($key)['bits'] ?? 0);

        return [$bits - 1, intdiv($bits + 7, 8)];
    }

    // ---------------------------------------------------------------- encoding

    private static function tag(string $key, string $header, string $iv, string $text): string
    {
        return substr(hash_hmac('sha256', $header.$iv.$text.pack('J', strlen($header) * 8), substr($key, 0, 16), true), 0, 16);
    }

    /** @param array<string, string> $expected */
    private static function assertHeader(string $part, array $expected): void
    {
        $header = self::decodeJson($part);
        if (array_intersect_key($header, $expected) != $expected || isset($header['crit']) || isset($header['zip'])) {
            throw self::refused();
        }
    }

    private static function encodeJson(array $data): string
    {
        return self::toBase64Url(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** @return array<string, mixed> */
    private static function decodeJson(string $part): array
    {
        $data = json_decode(self::fromBase64Url($part), true);

        return is_array($data) ? $data : throw self::refused();
    }

    private static function toBase64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function fromBase64Url(string $text): string
    {
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);

        return $bytes === false || $bytes === '' ? throw self::refused() : $bytes;
    }

    private static function refused(): InvalidSignatureException
    {
        return new InvalidSignatureException('The message is not a valid token from the provider.');
    }

    // ---------------------------------------------------------------- keys

    private static function privateKey(#[\SensitiveParameter] string $key, string $name): OpenSSLAsymmetricKey
    {
        return self::load($key, $name, ['PRIVATE KEY', 'RSA PRIVATE KEY'], openssl_pkey_get_private(...));
    }

    private static function publicKey(string $key, string $name): OpenSSLAsymmetricKey
    {
        return self::load($key, $name, ['PUBLIC KEY'], openssl_pkey_get_public(...));
    }

    /**
     * @param  list<string>  $labels
     * @param  callable(string): (OpenSSLAsymmetricKey|false)  $open
     */
    private static function load(#[\SensitiveParameter] string $key, string $name, array $labels, callable $open): OpenSSLAsymmetricKey
    {
        $key = trim($key);
        $line = chunk_split((string) preg_replace('/\s+/', '', $key), 64, "\n");
        $candidates = str_starts_with($key, '-----BEGIN')
            ? [$key]
            : array_map(fn (string $label) => "-----BEGIN {$label}-----\n{$line}-----END {$label}-----\n", $labels);

        foreach ($candidates as $pem) {
            $opened = $open($pem);
            if ($opened && (openssl_pkey_get_details($opened)['type'] ?? null) === OPENSSL_KEYTYPE_RSA) {
                return $opened;
            }
        }

        throw new ConfigurationException("The {$name} is not a readable RSA key.");
    }
}
