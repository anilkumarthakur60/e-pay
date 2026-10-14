<?php

namespace Anil\EPay\Support;

use Illuminate\Support\Str;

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
}
