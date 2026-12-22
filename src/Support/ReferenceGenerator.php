<?php

namespace Anil\EPay\Support;

use Anil\EPay\DTO\Money;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class ReferenceGenerator
{
    /**
     * Unique, URL-safe, provider-friendly reference.
     * Default length 20 fits the strictest providers (connectIPS TXNID, Fonepay PRN).
     */
    public static function make(int $length = 20, string $prefix = ''): string
    {
        $body = strtoupper(Str::random(max(1, $length - strlen($prefix))));

        return substr($prefix.$body, 0, $length);
    }

    public static function validate(string $reference, string $driver): void
    {
        $valid = match ($driver) {
            'connectips' => strlen($reference) <= 20,
            'fonepay' => strlen($reference) <= 25,
            'mypay' => strlen($reference) >= 6,
            'esewa' => ! str_contains($reference, '_'),
            default => strlen($reference) <= 64,
        };

        if (! $valid) {
            throw new InvalidArgumentException("Reference [{$reference}] does not meet the {$driver} reference requirements.");
        }
    }

    public static function validateAmount(Money $amount, array $config): void
    {
        $currencies = $config['currencies'] ?? ['NPR'];
        if (! in_array($amount->currency, $currencies, true)) {
            throw new InvalidArgumentException("Currency [{$amount->currency}] is not supported by this provider.");
        }
        $min = $config['min_amount_paisa'] ?? null;
        $max = $config['max_amount_paisa'] ?? null;
        if ($min !== null && $amount->paisa < (int) $min) {
            throw new InvalidArgumentException("Amount is below this provider's minimum.");
        }
        if ($max !== null && $amount->paisa > (int) $max) {
            throw new InvalidArgumentException("Amount is above this provider's maximum.");
        }
    }
}
