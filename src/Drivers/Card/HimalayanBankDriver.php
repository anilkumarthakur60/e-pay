<?php

namespace Anil\EPay\Drivers\Card;

use Anil\EPay\Contracts\SupportsRefund;
use Anil\EPay\Contracts\SupportsVoid;
use Anil\EPay\Contracts\SupportsWebhook;
use Anil\EPay\Drivers\AbstractDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRedirect;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\DTO\RefundRequest;
use Anil\EPay\DTO\RefundResult;
use Anil\EPay\Enums\Capability;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\Exceptions\GatewayException;
use Anil\EPay\Exceptions\InvalidSignatureException;
use Anil\EPay\Signers\JoseCodec;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Himalayan Bank cards, on 2C2P's PACO hosted payment page.
 *
 * Contract: devzone.2c2p.com (docs/integration-1, reference/payviapaymentpage, getpaymenttransactionlist, cancel, refund,
 * docs/payment-result-notification-1), read December 2026. The /api/1.0 paths and the CompanyApiKey header come from two
 * published plugins for this bank; 2C2P's pages describe /api/2.0. Not tried with a bank account yet.
 *
 * Every message is signed and encrypted, see JoseCodec. A notification only starts a check: the result always comes from
 * the transaction list. Answers use PascalCase or camelCase depending on the version, so names are read in lower case.
 *
 * Status letters 2C2P gives as examples: A authorised, S settled, V voided, F failed, P pending. The bank settles an
 * authorised payment itself, so A counts as paid.
 */
class HimalayanBankDriver extends AbstractDriver implements SupportsRefund, SupportsVoid, SupportsWebhook
{
    private const NOT_FOUND = 'PC-B052305';

    /** Seconds that the bank's clock may differ from ours. */
    private const LEEWAY = 120;

    private ?JoseCodec $codec = null;

    public function name(): Provider
    {
        return Provider::HimalayanBank;
    }

    public function requiredConfig(): array
    {
        return ['office_id', 'api_key', 'encryption_key_id', 'merchant_signing_key', 'merchant_decryption_key', 'paco_encryption_key', 'paco_signing_key'];
    }

    protected function capabilities(): array
    {
        $capabilities = [Capability::Webhook, Capability::Void];

        return $this->cfg('refund_username') ? [...$capabilities, Capability::Refund, Capability::PartialRefund] : $capabilities;
    }

    protected function endpointMap(): array
    {
        $paths = fn (string $host) => [
            'pay' => "{$host}/api/1.0/Payment/prePaymentUI",
            'status' => "{$host}/api/1.0/Inquiry/transactionList",
            'void' => "{$host}/api/1.0/Void",
            'refund' => "{$host}/api/1.0/Refund/refund",
        ];

        return ['sandbox' => $paths('https://core.demo-paco.2c2p.com'), 'live' => $paths('https://core.paco.2c2p.com')];
    }

    // ---------------------------------------------------------------- initiate

    public function initiate(PaymentRequest $request): PaymentRedirect
    {
        $failure = $this->failureUrl($request->failureUrl);
        [$response, $http] = $this->send('pay', [
            'officeId' => (string) $this->cfg('office_id'),
            'orderNo' => $request->reference,
            'productDescription' => mb_substr($request->description, 0, 50),
            'paymentType' => 'CC',
            'paymentCategory' => 'ECOM',
            'mcpFlag' => 'N',
            'request3dsFlag' => $this->cfg('request_3ds', true) ? 'Y' : 'N',
            'transactionAmount' => $this->amount($request->totalAmount()),
            'notificationURLs' => [
                'confirmationURL' => $this->successUrl($request->successUrl),
                'failedURL' => $failure,
                'cancellationURL' => $failure,
                'backendURL' => $this->cfg('webhook_url') ?: $this->packageCallbackUrl('webhook'),
            ],
        ]);

        $url = $response['data']['paymentpage']['paymentpageurl'] ?? null;
        if ($http >= 400 || ! is_string($url) || ! str_starts_with($url, 'https://')) {
            $this->refuse('The payment page was not opened', $response, $http);
        }
        $this->log('info', 'initiate', ['reference' => $request->reference]);

        return PaymentRedirect::get($url, $request->reference);
    }

    // ---------------------------------------------------------------- return and notification

    public function referenceFromCallback(array $payload): ?string
    {
        $reference = $payload['orderNo'] ?? null;

        return is_string($reference) && $reference !== '' ? $reference : null;
    }

    /** The customer's return is not signed, so it only says which payment to ask about. */
    public function handleCallback(array $payload): PaymentResult
    {
        return $this->result(PaymentStatus::Pending, (string) $this->referenceFromCallback($payload), raw: $payload);
    }

    public function verifyWebhookSignature(Request $request): bool
    {
        try {
            $this->open($request->getContent());

            return true;
        } catch (InvalidSignatureException) {
            return false;
        }
    }

    public function handleWebhook(Request $request): PaymentResult
    {
        $data = $this->open($request->getContent())['data'] ?? [];
        $payment = $data['paymentresult'] ?? $data['paymentincompleteresult'] ?? [];
        $reference = $payment['orderno'] ?? null;
        if (! is_string($reference) || $reference === '') {
            throw new GatewayException($this->driverLabel().': the notification names no order.');
        }

        return $this->result(PaymentStatus::Pending, $reference);
    }

    // ---------------------------------------------------------------- verify

    public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult
    {
        $payment = $this->find($reference);
        if ($payment === null) {
            return $this->result(PaymentStatus::NotFound, $reference, verified: true, message: 'The bank has no payment for this order yet.');
        }

        $native = $this->nativeStatus($payment);
        $status = $this->mapStatus($native);
        $amount = $this->readAmount($payment['transactionamount'] ?? null);
        if ($status === PaymentStatus::Completed) {
            $this->assertAmount($expectedAmount, $amount, $reference);
        }

        return $this->result(
            $status,
            $reference,
            isset($payment['controllerinternalid']) ? (string) $payment['controllerinternalid'] : null,
            $amount,
            $payment,
            true,
            $status === PaymentStatus::Completed ? null : trim("Bank status: {$native} ".(is_string($payment['failedreason'] ?? null) ? $payment['failedreason'] : '')),
            null,
            $status === PaymentStatus::Completed ? now() : null,
            $native === 'V' ? ['voided' => true] : [],
        );
    }

    /** The order's payment. An order can hold several card attempts, and one that was paid decides. */
    private function find(string $reference): ?array
    {
        [$response, $http] = $this->send('status', ['advSearchParams' => [
            'controllerInternalID' => null,
            'officeId' => [(string) $this->cfg('office_id')],
            'orderNo' => [$reference],
            'invoiceNo2C2P' => null,
            'fromDate' => '0001-01-01T00:00:00',
            'toDate' => '0001-01-01T00:00:00',
            'amountFrom' => null,
            'amountTo' => null,
        ]], true);

        if (($response['apiresponse']['responsecode'] ?? null) === self::NOT_FOUND) {
            return null;
        }
        if ($http >= 400 || ! is_array($response['data'] ?? null)) {
            $this->refuse('The payment could not be looked up', $response, $http);
        }

        $rank = fn (array $payment) => match ($this->mapStatus($this->nativeStatus($payment))) {
            PaymentStatus::Completed => 0,
            PaymentStatus::Pending, PaymentStatus::Ambiguous => 1,
            default => 2,
        };

        return collect($response['data'])
            ->filter(fn ($payment) => is_array($payment)
                && ($payment['orderno'] ?? null) === $reference
                && ($payment['officeid'] ?? null) === (string) $this->cfg('office_id'))
            ->sortBy($rank)
            ->first();
    }

    private function nativeStatus(array $payment): string
    {
        $status = $payment['paymentstatusinfo']['paymentstatus'] ?? '';

        return is_string($status) ? strtoupper($status) : '';
    }

    private function mapStatus(string $native): PaymentStatus
    {
        return match ($native) {
            'A', 'S' => PaymentStatus::Completed,
            'P' => PaymentStatus::Pending,
            'F' => PaymentStatus::Failed,
            'V' => PaymentStatus::Cancelled,
            default => PaymentStatus::Ambiguous,
        };
    }

    // ---------------------------------------------------------------- void and refund

    /** Only works before the bank settles the payment. */
    public function void(RefundRequest $request): RefundResult
    {
        [$response, $http] = $this->send('void', [
            'officeId' => (string) $this->cfg('office_id'),
            'orderNo' => $request->reference,
            'productDescription' => mb_substr($request->reason ?: "Void {$request->reference}", 0, 50),
        ]);
        $payment = is_array($response['data'] ?? null) ? $response['data'] : [];
        if ($http !== 200 || ($payment['orderno'] ?? null) !== $request->reference || $this->nativeStatus($payment) !== 'V') {
            $this->refuse('The bank did not confirm the void', $response, $http);
        }

        return new RefundResult(true, $this->name(), $request->reference, amount: $this->readAmount($payment['transactionamount'] ?? null), message: 'Payment voided.', raw: $response);
    }

    /** A 202 means that someone still has to approve the refund at the bank, so its outcome stays unknown. */
    public function refund(RefundRequest $request): RefundResult
    {
        if (! $this->cfg('refund_username')) {
            throw new GatewayException($this->driverLabel().': refunds need refund_username.');
        }
        $payment = $this->find($request->reference);
        $amount = $request->amount ?? $this->readAmount($payment['transactionamount'] ?? null);
        if ($payment === null || $amount === null) {
            throw new GatewayException($this->driverLabel().': the bank has no payment to refund for this order.');
        }

        [$response, $http] = $this->send('refund', array_filter([
            'officeId' => (string) $this->cfg('office_id'),
            'orderNo' => $request->reference,
            'productDescription' => mb_substr($request->reason ?: "Refund {$request->reference}", 0, 50),
            'issuerApprovalCode' => $payment['approvalcode'] ?? null,
            'refundAmount' => $this->amount($amount),
            'localMakerChecker' => ['maker' => ['username' => (string) $this->cfg('refund_username')]],
        ]));
        $data = is_array($response['data'] ?? null) ? $response['data'] : [];
        $number = $data['refundno'] ?? null;
        if ($http !== 200 || ! is_string($number) || $number === '' || ! empty($data['failedreason'])) {
            $this->refuse($http === 202 ? 'The refund is waiting for approval at the bank' : 'The bank did not confirm the refund', $response, $http);
        }

        return new RefundResult(true, $this->name(), $request->reference, $number, $amount, 'Refund accepted.', $response);
    }

    // ---------------------------------------------------------------- messages

    /**
     * @return array{0: array<string, mixed>, 1: int} the answer with lower-case names, and the HTTP status
     */
    private function send(string $endpoint, array $request, bool $retry = false): array
    {
        $apiKey = (string) $this->cfg('api_key');
        $now = now();
        $body = $this->codec()->encode([
            'request' => ['apiRequest' => [
                'requestMessageID' => (string) Str::uuid(),
                'requestDateTime' => $now->copy()->utc()->format('Y-m-d\TH:i:s.v\Z'),
                'language' => 'en-US',
            ]] + $request,
            'iss' => $apiKey,
            'aud' => 'PacoAudience',
            'CompanyApiKey' => $apiKey,
            'iat' => $now->getTimestamp(),
            'nbf' => $now->getTimestamp(),
            'exp' => $now->getTimestamp() + 3600,
        ]);

        $response = $this->http($retry)
            ->withBody($body, 'application/jose; charset=utf-8')
            ->replaceHeaders(['Accept' => 'application/jose', 'CompanyApiKey' => $apiKey])
            ->post($this->endpoint($endpoint));

        return [$this->read($response, $endpoint), $response->status()];
    }

    private function read(Response $response, string $endpoint): array
    {
        if (substr_count($response->body(), '.') !== 4) {
            $this->fail("no signed answer (HTTP {$response->status()}) during {$endpoint}", null, $this->describeBody($response), $response->status());
        }

        return $this->open($response->body());
    }

    /** Open a message, and check that 2C2P wrote it recently and for this merchant. */
    private function open(string $token): array
    {
        $claims = $this->codec()->decode($token);
        $now = now()->getTimestamp();
        $audience = (array) ($claims['aud'] ?? []);
        if (($claims['iss'] ?? null) !== 'PacoIssuer'
            || ! in_array((string) $this->cfg('api_key'), $audience, true)
            || ! is_numeric($claims['exp'] ?? null) || $claims['exp'] < $now - self::LEEWAY
            || (isset($claims['nbf']) && (! is_numeric($claims['nbf']) || $claims['nbf'] > $now + self::LEEWAY))
            || ! is_array($claims['response'] ?? null)) {
            throw InvalidSignatureException::for($this->driverKey());
        }

        return self::lowerKeys($claims['response']);
    }

    private function codec(): JoseCodec
    {
        return $this->codec ??= new JoseCodec(
            (string) $this->cfg('merchant_signing_key'),
            (string) $this->cfg('merchant_decryption_key'),
            (string) $this->cfg('paco_encryption_key'),
            (string) $this->cfg('paco_signing_key'),
            (string) $this->cfg('encryption_key_id'),
        );
    }

    private function refuse(string $what, array $response, int $http): never
    {
        $answer = $response['apiresponse'] ?? [];
        $reason = $answer['responsedescription'] ?? $answer['marketingdescription'] ?? null;
        $code = $answer['responsecode'] ?? null;

        $this->fail($what.(is_string($reason) ? ": {$reason}" : ''), is_string($code) ? $code : null, $response, $http);
    }

    private static function lowerKeys(array $data): array
    {
        $lower = [];
        foreach ($data as $key => $value) {
            $lower[is_string($key) ? strtolower($key) : $key] = is_array($value) ? self::lowerKeys($value) : $value;
        }

        return $lower;
    }

    // ---------------------------------------------------------------- amounts

    /** @return array{amountText: string, currencyCode: string, decimalPlaces: int, amount: float} */
    private function amount(Money $money): array
    {
        return [
            'amountText' => str_pad((string) $money->paisa, 12, '0', STR_PAD_LEFT),
            'currencyCode' => $money->currency,
            'decimalPlaces' => 2,
            'amount' => $money->toRupees(),
        ];
    }

    /** From amountText, which is exact; the number next to it is a rounded float. */
    private function readAmount(mixed $amount): ?Money
    {
        $text = $amount['amounttext'] ?? null;
        $currency = $amount['currencycode'] ?? null;
        if (! is_string($text) || ! ctype_digit($text) || ! is_string($currency) || (int) ($amount['decimalplaces'] ?? 2) !== 2) {
            return null;
        }

        return Money::paisa((int) $text, $currency);
    }
}
