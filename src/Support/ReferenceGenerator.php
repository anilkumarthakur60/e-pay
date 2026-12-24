<?php

namespace Anil\EPay\Support;

use Illuminate\Support\Str;
use InvalidArgumentException;

final class ReferenceGenerator
{
    /** Fewer random characters than this would make collisions likely. */
    private const MIN_RANDOM = 8;

    /**
     * Unique, URL-safe, provider-friendly reference.
     * Default length 20 fits the strictest providers (connectIPS TXNID, Fonepay PRN).
     */
    public static function make(int $length = 20, string $prefix = ''): string
    {
        $body = strtoupper(Str::random(max(1, $length - strlen($prefix))));

        return substr($prefix.$body, 0, $length);
    }

    /** A new reference that the given driver accepts. */
    public static function for(string $driver, string $prefix = ''): string
    {
        if (strlen($prefix) > 20 - self::MIN_RANDOM) {
            throw new InvalidArgumentException(sprintf('Reference prefix [%s] is too long: use at most %d characters.', $prefix, 20 - self::MIN_RANDOM));
        }
        $reference = self::make(20, $prefix);
        self::validate($reference, $driver);

        return $reference;
    }

    public static function validate(string $reference, string $driver): void
    {
        [$min, $max] = match ($driver) {
            'connectips' => [1, 20],
            'fonepay', 'nepalpayqr' => [1, 25],
            'mypay' => [6, 64],
            'hbl' => [1, 40],
            default => [1, 64],
        };
        $length = strlen($reference);
        if ($length < $min || $length > $max) {
            throw new InvalidArgumentException("The {$driver} reference [{$reference}] must be {$min} to {$max} characters, got {$length}.");
        }
        if ($driver === 'esewa' && ! preg_match('/^[A-Za-z0-9-]+$/', $reference)) {
            throw new InvalidArgumentException("The esewa reference [{$reference}] may only contain letters, digits and dashes.");
        }
    }
}
