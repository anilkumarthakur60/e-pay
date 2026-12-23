<?php

namespace Anil\EPay\Events;

use Anil\EPay\Exceptions\GatewayException;
use Illuminate\Foundation\Events\Dispatchable;
use Throwable;

/** A provider could not be reached or answered with an error. Holds plain values, so listeners can be queued. */
class ProviderError
{
    use Dispatchable;

    public function __construct(
        public readonly string $driver,
        /** checkout, qr, verify, refund or void */
        public readonly string $operation,
        public readonly string $message,
        public readonly ?int $httpStatus = null,
        /** The provider is unreachable, failing, limiting you or rejecting your credentials, rather than refusing one request. */
        public readonly bool $isOutage = false,
        public readonly ?string $reference = null,
        public readonly ?string $merchant = null,
    ) {}

    public static function from(Throwable $e, string $driver, string $operation, ?string $reference, ?string $merchant): self
    {
        $http = $e instanceof GatewayException ? $e->httpStatus : null;
        $outage = ! $e instanceof GatewayException
            || ($http !== null && ($http >= 500 || in_array($http, [401, 403, 408, 429], true)))
            || isset($e->raw['body_bytes']); // an answer that could not be read, see AbstractDriver::json();

        // Connection errors quote the full address, whose query string can hold tokens.
        return new self($driver, $operation, (string) preg_replace('/\?\S*/', '', $e->getMessage()), $http, $outage, $reference, $merchant);
    }
}
