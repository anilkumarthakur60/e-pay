<?php

namespace Anil\EPay\Drivers\Bank;

use Anil\EPay\Drivers\AbstractDriver;
use Anil\EPay\Signers\RsaSigner;
use Illuminate\Http\Client\PendingRequest;
use InvalidArgumentException;

/**
 * Shared plumbing for the NCHL family (connectIPS, NPI, NepalPay QR):
 *  - lazily loaded SHA256withRSA signer backed by the merchant PFX
 *  - Basic auth (APPID:APP_PASSWORD) for the creditor web services
 *  - field length guards
 *
 * The signer is created once per driver instance and kept in memory only.
 * It is never logged, serialized or exposed through DTOs.
 */
abstract class AbstractNchlDriver extends AbstractDriver
{
    private ?RsaSigner $signer = null;

    public function requiredConfig(): array
    {
        return ['merchant_id', 'app_id', 'app_name', 'app_password', 'pfx_path', 'pfx_password'];
    }

    protected function signer(): RsaSigner
    {
        return $this->signer ??= RsaSigner::fromPfx((string) $this->cfg('pfx_path'), (string) $this->cfg('pfx_password'));
    }

    /** base64(SHA256withRSA("K1=v1,K2=v2,...")) over the given ordered map. */
    protected function sign(array $pairs): string
    {
        return $this->signer()->signBase64(self::canonical($pairs));
    }

    /** "K1=v1,K2=v2" in the order given. */
    protected static function canonical(array $pairs): string
    {
        $parts = [];
        foreach ($pairs as $k => $v) {
            $parts[] = $k.'='.$v;
        }

        return implode(',', $parts);
    }

    /** HTTP client with the NCHL Basic auth header applied. */
    protected function authed(): PendingRequest
    {
        return $this->http()->withBasicAuth((string) $this->cfg('app_id'), (string) $this->cfg('app_password'));
    }

    /** Merchant return URL: explicit override → driver return_url → the package callback route. */
    protected function returnUrl(?string $override = null): string
    {
        return $override ?? $this->cfg('return_url') ?? $this->packageCallbackUrl('callback');
    }

    protected static function limit(string $value, int $max): string
    {
        return mb_substr(trim($value), 0, $max);
    }

    protected static function assertMaxLength(string $value, int $max, string $field): string
    {
        if (strlen($value) > $max) {
            throw new InvalidArgumentException(sprintf('%s must be at most %d characters, got %d (%s).', $field, $max, strlen($value), $value));
        }

        return $value;
    }

    /** Never let the signer or credentials leak via var_dump(). */
    public function __debugInfo(): array
    {
        return ['provider' => $this->name()->value, 'mode' => $this->mode->value];
    }
}
