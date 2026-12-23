<?php

namespace Anil\EPay\Events;

use Anil\EPay\Exceptions\AmountMismatchException;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\GatewayException;
use Anil\EPay\Exceptions\InvalidSignatureException;
use Illuminate\Foundation\Events\Dispatchable;
use Throwable;

/** A callback or webhook was refused and changed nothing. Many of these can mean someone is forging them. */
class CallbackRejected
{
    use Dispatchable;

    public function __construct(
        public readonly string $driver,
        /** callback or webhook */
        public readonly string $source,
        /** signature, amount, or other (wrong driver, mode or merchant) */
        public readonly string $reason,
        public readonly string $message,
        public readonly ?string $reference = null,
        public readonly ?string $merchant = null,
        public readonly ?string $ip = null,
    ) {}

    /** Fire for a refusal. Provider and configuration errors are not the sender's fault, so they are left out. */
    public static function report(Throwable $e, string $driver, string $source, ?string $reference, ?string $merchant, ?string $ip = null): void
    {
        if ($e instanceof GatewayException || $e instanceof ConfigurationException) {
            return;
        }
        $reason = match (true) {
            $e instanceof InvalidSignatureException => 'signature',
            $e instanceof AmountMismatchException => 'amount',
            default => 'other',
        };
        event(new self($driver, $source, $reason, $e->getMessage(), $reference, $merchant, $ip));
    }
}
