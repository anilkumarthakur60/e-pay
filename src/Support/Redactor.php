<?php

namespace Anil\EPay\Support;

final class Redactor
{
    private const KEYS = [
        'secret', 'secret_key', 'secretkey', 'password', 'app_password', 'pfx_password', 'api_password',
        'signature', 'token', 'dv', 'access_key', 'private_key', 'authorization', 'checksum',
        'profile_id', 'key',
    ];

    public static function redact(array $data): array
    {
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $data[$k] = self::redact($v);
            } elseif (is_string($k) && in_array(strtolower($k), self::KEYS, true)) {
                $data[$k] = '[redacted]';
            }
        }

        return $data;
    }
}
