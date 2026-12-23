<?php

namespace Anil\EPay\Tests\Support;

use Anil\EPay\Contracts\SupportsWebhook;
use Anil\EPay\Drivers\AbstractDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRedirect;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\PaymentStatus;
use Illuminate\Http\Request;

/** A provider that signs the raw webhook body in a header, which no built-in driver does. */
class SignedHookDriver extends AbstractDriver implements SupportsWebhook
{
    public function name(): string
    {
        return 'hookbank';
    }

    public function requiredConfig(): array
    {
        return ['hook_secret'];
    }

    protected function endpointMap(): array
    {
        return ['sandbox' => [], 'live' => []];
    }

    public static function sign(string $body, string $secret): string
    {
        return hash_hmac('sha256', $body, $secret);
    }

    public function verifyWebhookSignature(Request $request): bool
    {
        return hash_equals(self::sign($request->getContent(), $this->cfg('hook_secret')), (string) $request->header('X-Hook-Signature'));
    }

    public function handleWebhook(Request $request): PaymentResult
    {
        $paid = $request->input('status') === 'SUCCESS';

        return $this->result(
            $paid ? PaymentStatus::Completed : PaymentStatus::Failed,
            (string) $request->input('referenceId'),
            amount: Money::paisa((int) $request->input('txnAmount')),
            verified: $this->verifyWebhookSignature($request),
        );
    }

    public function referenceFromCallback(array $payload): ?string
    {
        return $payload['referenceId'] ?? null;
    }

    public function initiate(PaymentRequest $request): PaymentRedirect
    {
        return PaymentRedirect::get('https://hookbank.test', $request->reference);
    }

    public function handleCallback(array $payload): PaymentResult
    {
        return $this->result(PaymentStatus::Pending, (string) $this->referenceFromCallback($payload));
    }

    public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult
    {
        return $this->result(PaymentStatus::Pending, $reference, verified: true);
    }
}
