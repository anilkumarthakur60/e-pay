<?php

namespace Anil\EPay\Signers;

/**
 * Cybersource Secure Acceptance signature:
 * base64(HMAC-SHA256("k1=v1,k2=v2,..." over signed_field_names, secret)).
 *
 * Mirrors security.php from the official PHP sample (php.zip linked from
 * https://developer.cybersource.com/docs/cybs/en-us/sa/developer/all/sa-hosted/secure-acceptance/sa-samples-scripting-languages.html):
 * buildDataToSign() joins "field=value" pairs with "," in signed_field_names order,
 * signData() = base64_encode(hash_hmac('sha256', $data, $secretKey, true)).
 * The reply (receipt POST and Merchant POST URL) is verified the same way.
 */
final class CybersourceSigner
{
    private readonly HmacSigner $hmac;

    public function __construct(string $secretKey)
    {
        $this->hmac = HmacSigner::sha256($secretKey);
    }

    public function sign(array $fields): string
    {
        $names = explode(',', (string) ($fields['signed_field_names'] ?? ''));

        return $this->hmac->base64(HmacSigner::canonical($fields, $names));
    }

    public function verify(array $fields): bool
    {
        if (empty($fields['signature']) || empty($fields['signed_field_names'])) {
            return false;
        }

        return hash_equals($this->sign($fields), (string) $fields['signature']);
    }
}
