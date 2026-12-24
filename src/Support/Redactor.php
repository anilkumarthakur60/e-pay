<?php

namespace Anil\EPay\Support;

final class Redactor
{
    /** Keys are compared in lower case without separators, so "bill_to_email" and "customerEmail" both match "email". */
    private const CONTAINS = [
        // credentials
        'secret', 'password', 'passwd', 'signature', 'authorization', 'cookie', 'checksum',
        'accesstoken', 'authtoken', 'apikey', 'accesskey', 'privatekey', 'signingkey', 'decryptionkey',
        // customer details
        'email', 'phone', 'mobile', 'msisdn', 'contactno', 'contactnumber', 'walletid', 'esewaid', 'khaltiid',
    ];

    /** Too short or too common to match inside longer keys. */
    private const EXACT = ['token', 'dv', 'key', 'wallet', 'profileid'];

    public static function redact(array $data): array
    {
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $data[$k] = self::redact($v);
            } elseif (is_string($k) && self::isSensitive($k)) {
                $data[$k] = '[redacted]';
            }
        }

        return $data;
    }

    private static function isSensitive(string $key): bool
    {
        $key = (string) preg_replace('/[^a-z0-9]/', '', strtolower($key));
        if (in_array($key, self::EXACT, true)) {
            return true;
        }
        foreach (self::CONTAINS as $part) {
            if (str_contains($key, $part)) {
                return true;
            }
        }

        return false;
    }
}
