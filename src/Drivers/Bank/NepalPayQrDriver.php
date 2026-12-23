<?php

namespace Anil\EPay\Drivers\Bank;

use Anil\EPay\Contracts\SupportsQr;
use Anil\EPay\Contracts\SupportsWebhook;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRedirect;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\DTO\QrPayload;
use Anil\EPay\Enums\Capability;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\GatewayException;
use Anil\EPay\Signers\RsaSigner;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * NEPALPAY QR (NCHL) — dynamic merchant QR through the National Payments Interface.
 *
 * Official spec (NCHL developer portal, verified 2026-10):
 *   https://doc.connectips.com/docs/NepalPAY-QR/Merchant-QR-generation/introduction                                   (generateQR)
 *   https://doc.connectips.com/docs/NepalPAY-QR/NEPALPAY%20API%20Specification/API%20Specification%20Details         (§7.5 generateQR, §7.7 confirm-payment)
 *   https://doc.connectips.com/docs/NepalPAY-QR/Transaction-Report/transaction_report                                 (merchanttxnreport)
 *   https://doc.connectips.com/docs/NepalPAY-QR/NEPALPAY%20API%20Specification/Annexure                               (response codes)
 *
 * Endpoints — the official doc only gives paths under "https://<host:port>"; NCHL sends the hosts with the
 * merchant kit. Set `endpoint_override` => ['qr' => ..., 'report' => ...] from that kit.
 *   UAT  qr      https://uat.connectips.com/qr/generateQR               // ⚠ host not in public doc
 *   UAT  report  https://uat.connectips.com/nQR/v1/merchanttxnreport    // ⚠ host not in public doc
 *   Live qr      https://connectips.com/qr/generateQR                   // ⚠ host not in public doc
 *   Live report  https://connectips.com/nQR/v1/merchanttxnreport        // ⚠ host not in public doc
 *
 * Auth: HTTP Basic (api_username:api_password, issued by NCHL) + SHA256withRSA `token` signed with the merchant PFX.
 *
 * Flow
 *   generateQr()  POST qr {pointOfInitialization: 12, acquirerId, merchantId, merchantName, merchantCategoryCode,
 *                 merchantCity, merchantCountry, merchantPostalCode, transactionCurrency: 524, transactionAmount (NPR, 2 dp),
 *                 billNumber (reference), referenceLabel, storeLabel, terminalLabel?, purposeOfTransaction?, qrImage, token}
 *                 token = base64(SHA256withRSA("acquirerId, merchantId, merchantCategoryCode, transactionCurrency,
 *                 transactionAmount, billNumber, userId"))   ← the doc joins with ", " (comma + space)
 *                 → {responseCode: "000", responseStatus: "SUCCESS", data: {validationTraceId, qrString, qrImage?}}
 *   initiate()    generateQr() then GET redirect to config `qr_page_url?reference=...` (NCHL has no hosted QR page)
 *   webhook       NPI POSTs /nepalpay/confirm-payment to the merchant with Basic auth (webhook_username/password) and
 *                 signature = SHA256withRSA("merchantBillNo,merchantId,merchantName,paymentRef,channel,payerMobile,sessionNo")
 *                 verified with `nchl_public_cert`; status SUCCESS|PENDING|FAILED; amounts in NPR.
 *                 The merchant must answer {txnDate, status, message, merchantBillNo, paymentRef, signature} signed with
 *                 its own PFX over "txnDate,status,message,merchantBillNo,paymentRef" — see webhookResponse().
 *   verify()      POST report {validationTraceId, merchantId, acquirerId} → responseBody[]{debitStatus, creditStatus, amount, ...}
 *                 Final when debitStatus = 000 and creditStatus ∈ {000, DEFER, 999}.                       // ⚠ auth for this endpoint not stated; Basic assumed
 *
 * Error codes (official): 400 PARAMETER VALIDATION ERROR, E003 INVALID TOKEN, E010 RECORD NOT FOUND, E999 ERROR.
 *
 * Spec: requirement.md §6.8 / §3.2 (#17)
 */
class NepalPayQrDriver extends AbstractNchlDriver implements SupportsQr, SupportsWebhook
{
    /** billNumber / referenceLabel / storeLabel / terminalLabel / merchantName / purposeOfTransaction. */
    public const LABEL_MAX = 25;

    public const POINT_OF_INITIATION_DYNAMIC = 12;

    public const CURRENCY_NPR = 524;

    /** Separator in the generateQR token string, exactly as the official formula shows it. */
    public const TOKEN_SEPARATOR = ', ';

    /** creditStatus values the doc treats as final success. */
    public const CREDIT_FINAL = ['000', 'DEFER', '999'];

    private ?RsaSigner $nchlVerifier = null;

    public function name(): Provider
    {
        return Provider::NepalPayQr;
    }

    public function requiredConfig(): array
    {
        return [
            'acquirer_id', 'merchant_id', 'merchant_name', 'merchant_category_code', 'merchant_city',
            'merchant_postal_code', 'store_label', 'user_id', 'api_username', 'api_password', 'pfx_path', 'pfx_password',
        ];
    }

    protected function capabilities(): array
    {
        return [Capability::Webhook, Capability::Qr];
    }

    protected function endpointMap(): array
    {
        return [
            'sandbox' => [
                'qr' => 'https://uat.connectips.com/qr/generateQR',             // ⚠ host not in public doc
                'report' => 'https://uat.connectips.com/nQR/v1/merchanttxnreport', // ⚠ host not in public doc
            ],
            'live' => [
                'qr' => 'https://connectips.com/qr/generateQR',                 // ⚠ host not in public doc
                'report' => 'https://connectips.com/nQR/v1/merchanttxnreport',     // ⚠ host not in public doc
            ],
        ];
    }

    /** Basic auth uses the NPI API user, not a connectIPS app id. */
    protected function authed(): PendingRequest
    {
        return $this->http()->withBasicAuth((string) $this->cfg('api_username'), (string) $this->cfg('api_password'));
    }

    // ---------------------------------------------------------------- qr

    public function generateQr(PaymentRequest $request): QrPayload
    {
        $body = $this->qrBody($request);

        $response = $this->authed()->asJson()->post($this->endpoint('qr'), $body);
        $data = $this->json($response, 'generateQR');

        $qrString = $data['data']['qrString'] ?? null;
        if ($response->failed() || (string) ($data['responseCode'] ?? '') !== '000' || ! is_string($qrString) || $qrString === '') {
            $this->fail(
                'generateQR failed: '.($data['responseMessage'] ?? $data['responseDescription'] ?? $data['message'] ?? 'HTTP '.$response->status()),
                isset($data['responseCode']) ? (string) $data['responseCode'] : null,
                $data,
                $response->status(),
            );
        }

        $image = $data['data']['qrImage'] ?? null;
        if (is_string($image) && $image !== '' && ! str_starts_with($image, 'data:')) {
            $image = 'data:image/png;base64,'.$image;
        }
        $trace = isset($data['data']['validationTraceId']) ? (string) $data['data']['validationTraceId'] : null;

        $this->log('info', 'generateQr', ['reference' => $request->reference, 'validationTraceId' => $trace]);

        return new QrPayload(
            reference: $request->reference,
            qrString: $qrString,
            imageDataUri: is_string($image) && $image !== '' ? $image : null,
            providerReference: $trace,
            expiresAt: null,
            raw: $data,
        );
    }

    /** Request body for generateQR, signed. */
    protected function qrBody(PaymentRequest $request): array
    {
        $bill = self::assertMaxLength($request->reference, self::LABEL_MAX, 'NepalPay QR billNumber (reference)');
        $amount = $request->totalAmount()->toDecimalString();
        $mcc = (string) $this->cfg('merchant_category_code');

        $body = [
            'pointOfInitialization' => self::POINT_OF_INITIATION_DYNAMIC,
            'acquirerId' => (string) $this->cfg('acquirer_id'),
            'merchantId' => (string) $this->cfg('merchant_id'),
            'merchantName' => self::limit((string) $this->cfg('merchant_name'), self::LABEL_MAX),
            'merchantCategoryCode' => ctype_digit($mcc) ? (int) $mcc : $mcc,
            'merchantCity' => (string) $this->cfg('merchant_city'),
            'merchantCountry' => (string) ($this->cfg('merchant_country') ?: 'NP'),
            'merchantPostalCode' => (string) $this->cfg('merchant_postal_code'),
            'transactionCurrency' => self::CURRENCY_NPR,
            'transactionAmount' => (float) $amount,
            'billNumber' => $bill,
            'referenceLabel' => $bill,
            'storeLabel' => self::limit((string) $this->cfg('store_label'), self::LABEL_MAX),
            'qrImage' => filter_var($this->cfg('qr_image') ?? true, FILTER_VALIDATE_BOOLEAN),
        ];
        if (($terminal = (string) $this->cfg('terminal_label', '')) !== '') {
            $body['terminalLabel'] = self::limit($terminal, self::LABEL_MAX);
        }
        if (($purpose = self::limit((string) ($request->meta['purpose'] ?? $request->description), self::LABEL_MAX)) !== '') {
            $body['purposeOfTransaction'] = $purpose;
        }
        $body['token'] = $this->signer()->signBase64(self::qrTokenString(
            $body['acquirerId'], $body['merchantId'], $mcc, $amount, $bill, (string) $this->cfg('user_id'),
        ));

        return $body;
    }

    /** "acquirerId, merchantId, merchantCategoryCode, transactionCurrency, transactionAmount, billNumber, userId". */
    public static function qrTokenString(string $acquirerId, string $merchantId, string $mcc, string $amount, string $billNumber, string $userId): string
    {
        return implode(self::TOKEN_SEPARATOR, [$acquirerId, $merchantId, $mcc, (string) self::CURRENCY_NPR, $amount, $billNumber, $userId]);
    }

    // ---------------------------------------------------------------- initiate

    /**
     * Issues the QR and sends the browser to `qr_page_url?reference=...`, a page in your app that renders it
     * (the redirect's meta carries `qr_string` / `qr_image`; the stored transaction has the validationTraceId).
     */
    public function initiate(PaymentRequest $request): PaymentRedirect
    {
        $qr = $this->generateQr($request);

        $page = (string) $this->cfg('qr_page_url', '');
        if ($page === '') {
            throw new ConfigurationException('NepalPay QR: NCHL has no hosted QR page; set drivers.nepalpayqr.qr_page_url to a page in your app that renders the QR (or call generateQr() directly).');
        }
        $sep = str_contains($page, '?') ? '&' : '?';

        return PaymentRedirect::get(
            $page.$sep.http_build_query(['reference' => $request->reference]),
            $request->reference,
            $qr->providerReference,
            null,
            ['qr_string' => $qr->qrString, 'qr_image' => $qr->imageDataUri, 'validation_trace_id' => $qr->providerReference],
        );
    }

    // ---------------------------------------------------------------- callback (no browser return for QR)

    public function referenceFromCallback(array $payload): ?string
    {
        $ref = $payload['merchantBillNo'] ?? $payload['billNumber'] ?? $payload['reference'] ?? null;

        return $ref !== null && $ref !== '' ? (string) $ref : null;
    }

    public function handleCallback(array $payload): PaymentResult
    {
        $reference = $this->referenceFromCallback($payload);
        if ($reference === null) {
            return $this->result(PaymentStatus::Failed, '', null, null, $payload, false, 'Callback did not include merchantBillNo.');
        }

        return $this->result(PaymentStatus::Pending, $reference, $payload['validationTraceId'] ?? null, null, $payload, false, 'Awaiting webhook or status check.');
    }

    // ---------------------------------------------------------------- verify

    /**
     * merchanttxnreport needs the validationTraceId issued at generateQr() (stored as the transaction's
     * provider_reference). Pass it as $context['provider_reference'] / ['validation_trace_id'].
     */
    public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult
    {
        $trace = (string) ($context['validation_trace_id'] ?? $context['provider_reference'] ?? $context['webhook']['validationTraceId'] ?? '');
        if ($trace === '') {
            throw new GatewayException(sprintf(
                'NepalPay QR: merchanttxnreport for [%s] needs the validationTraceId returned by generateQr(); pass it as $context[\'provider_reference\'].',
                $reference,
            ));
        }

        $response = $this->authed()->asJson()->post($this->endpoint('report'), [
            'validationTraceId' => $trace,
            'merchantId' => (string) $this->cfg('merchant_id'),
            'acquirerId' => (string) $this->cfg('acquirer_id'),
        ]);
        $data = $this->json($response, 'merchanttxnreport');

        if ($response->failed() || ! array_key_exists('responseBody', $data)) {
            $this->fail(
                'merchanttxnreport failed: '.($data['responseMessage'] ?? $data['responseDescription'] ?? 'HTTP '.$response->status()),
                isset($data['responseCode']) ? (string) $data['responseCode'] : null,
                $data,
                $response->status(),
            );
        }

        $record = self::pickRecord(is_array($data['responseBody']) ? $data['responseBody'] : []);
        if ($record === null) {
            // The QR exists but nobody has paid it yet.
            return $this->result(PaymentStatus::Pending, $reference, $trace, null, $data, true, 'No payment recorded for this QR yet.');
        }

        $status = self::statusFromRecord($record);
        $actual = is_numeric($record['amount'] ?? null) ? Money::rupees($record['amount']) : null;
        if ($status === PaymentStatus::Completed) {
            $this->assertAmount($expectedAmount, $actual, $reference);
        }

        return $this->result(
            status: $status,
            reference: $reference,
            providerReference: $trace,
            amount: $status === PaymentStatus::Completed ? $actual : null,
            raw: $data,
            verified: true,
            message: sprintf('debitStatus=%s creditStatus=%s', $record['debitStatus'] ?? '-', $record['creditStatus'] ?? '-'),
            fee: is_numeric($record['transactionFee'] ?? null) ? Money::rupees($record['transactionFee']) : null,
            paidAt: $status === PaymentStatus::Completed ? Carbon::now() : null,
            meta: array_filter([
                'nqr_txn_id' => $record['nQrTxnId'] ?? null,
                'session_srl_no' => $record['sessionSrlNo'] ?? $record['sessionSrlno'] ?? null,
                'payer_mobile' => $record['payerMobileNumber'] ?? null,
                'channel' => $record['instrument'] ?? null,
            ]),
        );
    }

    /** Prefer a successful payment record (a failed first attempt can be followed by a paid one). */
    protected static function pickRecord(array $records): ?array
    {
        $payments = array_values(array_filter($records, fn ($r) => is_array($r) && strtoupper((string) ($r['tranType'] ?? $r['transactionType'] ?? 'PMT')) === 'PMT'));
        if ($payments === []) {
            return null;
        }
        foreach ($payments as $r) {
            if (self::statusFromRecord($r) === PaymentStatus::Completed) {
                return $r;
            }
        }
        foreach ($payments as $r) {
            if (self::statusFromRecord($r) === PaymentStatus::Pending) {
                return $r;
            }
        }

        return end($payments) ?: null;
    }

    /** debitStatus 000 + creditStatus ∈ {000, DEFER, 999} = final success (official note). */
    public static function statusFromRecord(array $r): PaymentStatus
    {
        $debit = strtoupper(trim((string) ($r['debitStatus'] ?? '')));
        $credit = strtoupper(trim((string) ($r['creditStatus'] ?? '')));

        return match (true) {
            $debit === '000' && in_array($credit, self::CREDIT_FINAL, true) => PaymentStatus::Completed,
            $debit === '000' => PaymentStatus::Pending,                         // credit still in progress (ENTR, null)
            $debit === '' || $debit === 'ENTR' => PaymentStatus::Pending,
            default => PaymentStatus::Failed,                                   // debit rejected / timed out
        };
    }

    // ---------------------------------------------------------------- webhook (confirm-payment)

    /**
     * True only when the request carries the Basic credentials configured in `webhook_username` /
     * `webhook_password` (when set) AND `nchl_public_cert` validates the body signature.
     */
    public function verifyWebhookSignature(Request $request): bool
    {
        if (! $this->hasValidWebhookCredentials($request)) {
            $this->log('warning', 'Webhook Basic auth mismatch');

            return false;
        }

        $verifier = $this->nchlVerifier();
        if ($verifier === null) {
            $this->log('warning', 'Webhook received but nchl_public_cert is not configured; treating as unsigned.');

            return false;
        }

        $payload = $request->all();
        $signature = (string) ($payload['signature'] ?? '');
        if ($signature === '') {
            return false;
        }

        return $verifier->verifyBase64(self::webhookMessage($payload), $signature);
    }

    public function acceptsUnsignedWebhook(Request $request): bool
    {
        return $this->nchlVerifier() === null && $this->hasValidWebhookCredentials($request);
    }

    public function webhookNeedsReply(): bool
    {
        return true;
    }

    protected function hasValidWebhookCredentials(Request $request): bool
    {
        $user = (string) $this->cfg('webhook_username', '');

        return $user === ''
            || hash_equals($user.':'.(string) $this->cfg('webhook_password', ''), (string) $request->getUser().':'.(string) $request->getPassword());
    }

    /** "merchantBillNo,merchantId,merchantName,paymentRef,channel,payerMobile,sessionNo" (official §7.7). */
    public static function webhookMessage(array $payload): string
    {
        return implode(',', [
            (string) ($payload['merchantBillNo'] ?? ''),
            (string) ($payload['merchantId'] ?? ''),
            (string) ($payload['merchantName'] ?? ''),
            (string) ($payload['paymentRef'] ?? ''),
            (string) ($payload['channel'] ?? ''),
            (string) ($payload['payerMobile'] ?? $payload['payerMobileNumber'] ?? ''),
            (string) ($payload['sessionNo'] ?? ''),
        ]);
    }

    public function handleWebhook(Request $request): PaymentResult
    {
        $payload = $request->all();
        $verified = $this->verifyWebhookSignature($request);
        $reference = $this->referenceFromCallback($payload) ?? '';
        $status = $this->mapWebhookStatus((string) ($payload['status'] ?? ''));
        $amount = is_numeric($payload['txnAmount'] ?? null) ? Money::rupees($payload['txnAmount']) : null;

        $this->log('info', 'webhook', ['reference' => $reference, 'status' => $status->value, 'verified' => $verified]);

        return $this->result(
            status: $status,
            reference: $reference,
            providerReference: isset($payload['validationTraceId']) ? (string) $payload['validationTraceId'] : null,
            amount: $amount,
            raw: $payload,
            verified: $verified,
            message: $payload['statusDesc'] ?? null,
            fee: is_numeric($payload['chargeAmt'] ?? null) ? Money::rupees($payload['chargeAmt']) : null,
            paidAt: $status === PaymentStatus::Completed && ! empty($payload['txnDate']) ? Carbon::parse((string) $payload['txnDate']) : ($status === PaymentStatus::Completed ? Carbon::now() : null),
            meta: array_filter([
                'payment_ref' => $payload['paymentRef'] ?? null,
                'rps_txn_id' => $payload['rpstxnId'] ?? null,
                'channel' => $payload['channel'] ?? null,
                'payer_mobile' => $payload['payerMobile'] ?? null,
                'session_no' => $payload['sessionNo'] ?? null,
                'webhook_response' => $this->webhookResponse($payload),
            ]),
        );
    }

    /**
     * The body NPI expects back from /nepalpay/confirm-payment, signed with the merchant PFX over
     * "txnDate,status,message,merchantBillNo,paymentRef". Return it as JSON from your webhook route
     * (it is also available as $result->meta['webhook_response']).
     */
    public function webhookResponse(array $payload, string $status = 'SUCCESS', string $message = 'Payment recorded'): array
    {
        $body = [
            'txnDate' => Carbon::now()->format('Y-m-d H:i:s'),
            'status' => $status,
            'message' => $message,
            'merchantBillNo' => (string) ($payload['merchantBillNo'] ?? ''),
            'paymentRef' => (string) ($payload['paymentRef'] ?? ''),
        ];
        $body['signature'] = $this->signer()->signBase64(self::webhookResponseMessage($body));

        return $body;
    }

    /** "txnDate,status,message,merchantBillNo,paymentRef" (the doc misspells it "mchantBillNo"). */
    public static function webhookResponseMessage(array $body): string
    {
        return implode(',', [
            (string) ($body['txnDate'] ?? ''),
            (string) ($body['status'] ?? ''),
            (string) ($body['message'] ?? ''),
            (string) ($body['merchantBillNo'] ?? ''),
            (string) ($body['paymentRef'] ?? ''),
        ]);
    }

    // ---------------------------------------------------------------- helpers

    protected function mapWebhookStatus(string $native): PaymentStatus
    {
        return match (strtoupper(trim($native))) {
            'SUCCESS' => PaymentStatus::Completed,
            'FAILED' => PaymentStatus::Failed,
            'PENDING' => PaymentStatus::Pending,
            default => PaymentStatus::Ambiguous,
        };
    }

    protected function nchlVerifier(): ?RsaSigner
    {
        if ($this->nchlVerifier !== null) {
            return $this->nchlVerifier;
        }
        $path = $this->cfg('nchl_public_cert');
        if (! $path) {
            return null;
        }
        if (! is_readable($path)) {
            throw new ConfigurationException("NCHL public certificate [{$path}] is not readable.");
        }

        return $this->nchlVerifier = RsaSigner::publicOnly((string) file_get_contents($path));
    }
}
