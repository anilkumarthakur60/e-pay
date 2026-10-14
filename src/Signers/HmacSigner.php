<?php

namespace Anil\EPay\Signers;

final class HmacSigner
{
    public function __construct(
        private readonly string $secret,
        private readonly string $algo = 'sha256',
    ) {}

    public static function sha256(string $secret): self
    {
        return new self($secret, 'sha256');
    }

    public static function sha512(string $secret): self
    {
        return new self($secret, 'sha512');
    }

    public function base64(string $message): string
    {
        return base64_encode(hash_hmac($this->algo, $message, $this->secret, true));
    }

    public function hex(string $message): string
    {
        return hash_hmac($this->algo, $message, $this->secret);
    }

    public function verifyBase64(string $message, string $signature): bool
    {
        return hash_equals($this->base64($message), $signature);
    }

    public function verifyHex(string $message, string $signature): bool
    {
        return hash_equals(strtolower($this->hex($message)), strtolower($signature));
    }

    /**
     * Build "k1=v1,k2=v2" from $data in the order of $keys.
     */
    public static function canonical(array $data, array $keys, string $pairGlue = '=', string $glue = ','): string
    {
        $parts = [];
        foreach ($keys as $k) {
            $parts[] = $k.$pairGlue.($data[$k] ?? '');
        }

        return implode($glue, $parts);
    }

    /** Build "v1,v2,v3" from $data in the order of $keys. */
    public static function values(array $data, array $keys, string $glue = ','): string
    {
        return implode($glue, array_map(fn ($k) => (string) ($data[$k] ?? ''), $keys));
    }
}
