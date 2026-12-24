<?php

namespace Anil\EPay\Drivers\Card;

use Anil\EPay\Drivers\AbstractDriver;
use Anil\EPay\DTO\LineItem;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRedirect;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;

/**
 * Nabil Bank ePayment (Visa, Mastercard, UnionPay).
 *
 * ⚠ Unverified. Nabil publishes no contract; this follows a third-party WordPress plugin (nepal-payments-hub-nabil 1.0.0).
 * The hosts did not answer when checked in December 2026.
 *
 *   Initiate     POST {totalAmount, merchantId, invoiceNo, returnUrl, remarks, password, productDetails} → data.redirectionUrl
 *   Return       returnUrl?status=&message=&transactionId=&invoiceNo=   (unsigned)
 *   CheckStatus  POST {merchantId, invoiceNo, transactionId, password} → status "00" is paid, data.invoiceNo, data.transactionId
 *
 * Two consequences: the bank reports no amount, and it can only be asked with the transactionId from the return, so a
 * payment whose customer closed the browser has to be looked up in the bank's own portal.
 */
class NabilBankDriver extends AbstractDriver
{
    public function name(): Provider
    {
        return Provider::NabilBank;
    }

    public function requiredConfig(): array
    {
        return ['merchant_id', 'password'];
    }

    protected function endpointMap(): array
    {
        return [
            'sandbox' => [
                'initiate' => 'https://stagesys.nabilbank.com/api/EPayment/Initiate', // ⚠ confirm with the bank
                'status' => 'https://stagesys.nabilbank.com/api/EPayment/CheckStatus', // ⚠ confirm with the bank
            ],
            'live' => [
                'initiate' => 'https://sys.nabilbank.com/api/EPayment/Initiate', // ⚠ confirm with the bank
                'status' => 'https://sys.nabilbank.com/api/EPayment/CheckStatus', // ⚠ confirm with the bank
            ],
        ];
    }

    public function initiate(PaymentRequest $request): PaymentRedirect
    {
        $total = $request->totalAmount()->toDecimalString();
        $items = array_map(fn (LineItem $item) => [
            'productName' => $item->name,
            'quantity' => $item->quantity,
            'rate' => $item->unitPrice->toDecimalString(),
            'total' => $item->total()->toDecimalString(),
        ], $request->items);

        $response = $this->http()->post($this->endpoint('initiate'), [
            'totalAmount' => $total,
            'merchantId' => (string) $this->cfg('merchant_id'),
            'invoiceNo' => $request->reference,
            'returnUrl' => $this->successUrl($request->successUrl),
            'remarks' => $request->description,
            'password' => (string) $this->cfg('password'),
            'productDetails' => $items ?: [['productName' => $request->description, 'quantity' => 1, 'rate' => $total, 'total' => $total]],
        ]);
        $data = $this->json($response, 'Initiate');
        $url = $data['data']['redirectionUrl'] ?? null;
        if ($response->failed() || ! is_string($url) || ! str_starts_with($url, 'https://')) {
            $this->fail('Initiate failed: '.self::text($data['message'] ?? null, 'no payment page'), self::text($data['status'] ?? null) ?: null, $data, $response->status());
        }
        $this->log('info', 'initiate', ['reference' => $request->reference, 'amount' => $total]);

        return PaymentRedirect::get($url, $request->reference);
    }

    public function referenceFromCallback(array $payload): ?string
    {
        return self::text($payload['invoiceNo'] ?? null) ?: null;
    }

    /**
     * The return is unsigned, so nothing in it is believed. Its transactionId is kept because later checks need it;
     * verify() accepts it only when the bank says that it belongs to this invoice.
     */
    public function handleCallback(array $payload): PaymentResult
    {
        $transaction = self::text($payload['transactionId'] ?? null);

        return $this->result(
            PaymentStatus::Pending,
            (string) $this->referenceFromCallback($payload),
            raw: $payload,
            meta: $transaction === '' ? [] : ['verify_with' => ['nabil_transaction' => $transaction]],
        );
    }

    public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult
    {
        $transaction = self::text($context['callback']['transactionId'] ?? $context['nabil_transaction'] ?? null);
        if ($transaction === '') {
            $this->fail('The bank can only be asked with the transaction number from the customer\'s return.', 'missing_transaction');
        }

        $response = $this->http()->post($this->endpoint('status'), [
            'merchantId' => (string) $this->cfg('merchant_id'),
            'invoiceNo' => $reference,
            'transactionId' => $transaction,
            'password' => (string) $this->cfg('password'),
        ]);
        $data = $this->json($response, 'CheckStatus');
        $status = self::text($data['status'] ?? null);
        if ($response->failed() || $status === '') {
            $this->fail('CheckStatus failed: '.self::text($data['message'] ?? null, 'no status'), $status ?: null, $data, $response->status());
        }
        if ($status !== '00') {
            // Only "00" is known. Calling anything else a failure could hide a paid order.
            return $this->result(PaymentStatus::Pending, $reference, null, null, $data, true, "Bank status: {$status} ".self::text($data['message'] ?? null));
        }
        if (self::text($data['data']['invoiceNo'] ?? null) !== $reference) {
            $this->fail('CheckStatus answered for another invoice.', 'invoice_mismatch', $data, $response->status());
        }

        $amount = $data['data']['amount'] ?? null;
        $amount = is_numeric($amount) ? Money::rupees((string) $amount, $expectedAmount->currency ?? 'NPR') : null;
        if ($amount) {
            $this->assertAmount($expectedAmount, $amount, $reference);
        }

        return $this->result(
            PaymentStatus::Completed,
            $reference,
            self::text($data['data']['transactionId'] ?? null, $transaction),
            $amount,
            $data,
            true,
            paidAt: now(),
            meta: $amount ? [] : ['amount_unverified' => true],
        );
    }

    private static function text(mixed $value, string $default = ''): string
    {
        return is_string($value) || is_int($value) ? (string) $value : $default;
    }
}
