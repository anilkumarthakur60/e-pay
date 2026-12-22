<?php

namespace Anil\EPay\Contracts;

use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRedirect;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\Capability;
use Anil\EPay\Enums\Mode;
use Anil\EPay\Enums\Provider;

interface PaymentGateway
{
    public function name(): Provider|string;

    /** @return array{key:string,label:string,channel:string,verified:bool,logo:?string} */
    public function metadata(): array;

    public function mode(): Mode;

    /** Build the redirect (URL or auto-submit form) the browser must follow. */
    public function initiate(PaymentRequest $request): PaymentRedirect;

    /**
     * Parse the provider's return/callback payload into a provisional result.
     * Drivers verify any signature present and throw InvalidSignatureException on mismatch.
     * The result MUST NOT be trusted as proof of payment; call verify().
     */
    public function handleCallback(array $payload): PaymentResult;

    /**
     * Server-to-server confirmation. The only source of truth.
     * When $expectedAmount is provided the driver throws AmountMismatchException if it differs.
     */
    public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult;

    /** Query current status without asserting an amount. */
    public function status(string $reference, array $context = []): PaymentResult;

    /** Extract the merchant reference from a raw callback payload, or null if absent. */
    public function referenceFromCallback(array $payload): ?string;

    public function supports(Capability $capability): bool;

    /** Config keys that must be present for this driver to operate. */
    public function requiredConfig(): array;
}
