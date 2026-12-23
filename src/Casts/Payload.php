<?php

namespace Anil\EPay\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * A JSON column that is optionally encrypted. The ciphertext is stored as a JSON string, because MySQL and
 * PostgreSQL reject anything else in a json column. Reading accepts both forms, so the setting can be changed
 * at any time.
 *
 * @implements CastsAttributes<array<array-key, mixed>|null, array<array-key, mixed>|null>
 */
final class Payload implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        $data = is_string($value) ? json_decode($value, true) : null;
        if (is_string($data)) {
            $data = json_decode(Crypt::decryptString($data), true);
        }

        return is_array($data) ? $data : null;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }
        $json = json_encode($value, JSON_THROW_ON_ERROR);

        return config('epay.retention.encrypt_customer_payloads', false)
            ? json_encode(Crypt::encryptString($json), JSON_THROW_ON_ERROR)
            : $json;
    }
}
