<?php

namespace Anil\EPay\Drivers\Bank;

use Anil\EPay\Contracts\SupportsQr;
use Anil\EPay\Drivers\AbstractDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRedirect;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\DTO\QrPayload;
use Anil\EPay\Enums\Capability;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\Exceptions\GatewayException;
use Anil\EPay\Exceptions\InvalidSignatureException;
use Anil\EPay\Signers\HmacSigner;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;

/**
 * Fonepay (F1Soft) — bank-account / QR payments through the Fonepay network.
 *
 * Fonepay publishes no developer portal; the merchant kit is handed out by the acquiring bank.
 * Everything below was cross-checked (2026-10) against five independent public integrations that
 * transcribe that kit, including Fonepay's own Java sample (mmPublicRepo/Fonepay-Java),
 * pasls/omnipay-fonepay, @arbyte/fonepay (npm), mukezhz/pay-np and voidarchive/nepal-payment-go.
 * They agree on every URL, parameter and HMAC string used here. The Dynamic QR API follows
 * "Fonepay Dynamic QR API Documentation v1.1 (July 2024)", a copy of which is at
 * https://github.com/DexA1948/fonepay-dynamic-qr-demo/blob/master/API_Details.md.
 *
 * Endpoints (redirect checkout)
 *   Dev  request  https://dev-clientapi.fonepay.com/api/merchantRequest
 *   Dev  verify   https://dev-clientapi.fonepay.com/api/merchantRequest/verificationMerchant
 *   Live request  https://clientapi.fonepay.com/api/merchantRequest
 *   Live verify   https://clientapi.fonepay.com/api/merchantRequest/verificationMerchant
 * Endpoints (dynamic QR, optional — needs `qr_username` / `qr_password`)
 *   Dev  qr        https://uat-new-merchant-api.fonepay.com/api/merchant/merchantDetailsForThirdParty/thirdPartyDynamicQrDownload
 *   Dev  qr_status https://uat-new-merchant-api.fonepay.com/api/merchant/merchantDetailsForThirdParty/thirdPartyDynamicQrGetStatus
 *   Live qr        https://merchantapi.fonepay.com/api/merchant/merchantDetailsForThirdParty/thirdPartyDynamicQrDownload
 *   Live qr_status https://merchantapi.fonepay.com/api/merchant/merchantDetailsForThirdParty/thirdPartyDynamicQrGetStatus
 *
 * Flow
 *   initiate()        GET redirect; DV = hex HMAC-SHA512("PID,MD,PRN,AMT,CRN,DT,R1,R2,RU", secret)
 *   handleCallback()  GET RU?PRN&PID&PS&RC&UID&BC&INI&P_AMT&R_AMT&DV
 *                     DV recomputed over "PRN,PID,PS,RC,UID,BC,INI,P_AMT,R_AMT" (Fonepay sends UPPERCASE hex;
 *                     comparison is case-insensitive); mismatch throws InvalidSignatureException
 *   verify()          GET verificationMerchant?PRN&PID&BID&AMT&UID&DV, DV = HMAC-SHA512("PID,AMT,PRN,BID,UID")
 *                     The response is XML (<success>true</success><message>..</message><response_code>successful</response_code>
 *                     <statusCode>0</statusCode>...); JSON is accepted too in case Fonepay changes it.
 *   generateQr()      POST qr {amount, remarks1, remarks2, prn, merchantCode, dataValidation, username, password}
 *                     dataValidation = HMAC-SHA512("AMOUNT,PRN,MERCHANT-CODE,REMARKS1,REMARKS2")
 *                     → {success, status: CREATED, qrMessage (EMV string), thirdpartyQrWebSocketUrl}
 *   qrStatus()        POST qr_status {prn, merchantCode, dataValidation = HMAC("PRN,MERCHANT-CODE"), username, password}
 *                     → {paymentStatus: success|failed, fonepayTraceId, merchantCode, prn}
 *
 * Quirks
 *   - AMT is rupees ("100.00"); DT is MM/DD/YYYY. The DV must be computed over the exact strings sent.
 *   - verificationMerchant needs BID (callback field BC) and UID (Fonepay trace id); both exist only in
 *     the callback, so verify() reads them from $context['callback'] (or $context['bid'] / ['uid'] /
 *     ['provider_reference']). For a QR payment (no callback) verify() falls back to qrStatus().
 *   - Config keys: merchant_code (PID), secret_key; optional qr_username, qr_password for the QR API.
 *
 * Spec: requirement.md §6.7
 */
class FonepayDriver extends AbstractDriver implements SupportsQr
{
    public const PRN_MAX = 25;

    public const R1_MAX = 160;

    public const R2_MAX = 50;

    /** QR API: remarks1/remarks2 are 1-25 chars, prn 1-25. */
    public const QR_REMARKS_MAX = 25;

    /** Fields signed on initiate, in order. */
    public const INITIATE_SIGNED = ['PID', 'MD', 'PRN', 'AMT', 'CRN', 'DT', 'R1', 'R2', 'RU'];

    /** Fields signed on the callback, in order. */
    public const CALLBACK_SIGNED = ['PRN', 'PID', 'PS', 'RC', 'UID', 'BC', 'INI', 'P_AMT', 'R_AMT'];

    /** Fields signed on verification, in order. */
    public const VERIFY_SIGNED = ['PID', 'AMT', 'PRN', 'BID', 'UID'];

    private ?HmacSigner $hmac = null;

    public function name(): Provider
    {
        return Provider::Fonepay;
    }

    public function requiredConfig(): array
    {
        return ['merchant_code', 'secret_key'];
    }

    protected function capabilities(): array
    {
        return $this->qrConfigured() ? [Capability::Qr] : [];
    }

    protected function endpointMap(): array
    {
        $devQr = 'https://uat-new-merchant-api.fonepay.com/api/merchant/merchantDetailsForThirdParty/';
        $liveQr = 'https://merchantapi.fonepay.com/api/merchant/merchantDetailsForThirdParty/';

        return [
            'sandbox' => [
                'request' => 'https://dev-clientapi.fonepay.com/api/merchantRequest',
                'verify' => 'https://dev-clientapi.fonepay.com/api/merchantRequest/verificationMerchant',
                'qr' => $devQr.'thirdPartyDynamicQrDownload',
                'qr_status' => $devQr.'thirdPartyDynamicQrGetStatus',
            ],
            'live' => [
                'request' => 'https://clientapi.fonepay.com/api/merchantRequest',
                'verify' => 'https://clientapi.fonepay.com/api/merchantRequest/verificationMerchant',
                'qr' => $liveQr.'thirdPartyDynamicQrDownload',
                'qr_status' => $liveQr.'thirdPartyDynamicQrGetStatus',
            ],
        ];
    }

    // ---------------------------------------------------------------- initiate

    public function initiate(PaymentRequest $request): PaymentRedirect
    {
        if (strlen($request->reference) > self::PRN_MAX) {
            throw new \InvalidArgumentException(sprintf('Fonepay PRN (reference) must be at most %d characters.', self::PRN_MAX));
        }

        $fields = [
            'PID' => (string) $this->cfg('merchant_code'),
            'MD' => 'P',
            'AMT' => $request->totalAmount()->toDecimalString(),
            'CRN' => 'NPR',
            'DT' => Carbon::now()->format('m/d/Y'),
            'R1' => mb_substr(trim((string) ($request->meta['remarks'] ?? $request->description)), 0, self::R1_MAX) ?: 'Payment',
            'R2' => mb_substr(trim((string) ($request->meta['remarks2'] ?? 'N/A')), 0, self::R2_MAX) ?: 'N/A',
            'RU' => $this->returnUrl($request->successUrl),
            'PRN' => $request->reference,
        ];
        $fields['DV'] = $this->hmac()->hex(HmacSigner::values($fields, self::INITIATE_SIGNED));

        $this->log('info', 'initiate', ['reference' => $request->reference, 'amount' => $fields['AMT']]);

        return new PaymentRedirect('GET', $this->endpoint('request'), $fields, $request->reference);
    }

    // ---------------------------------------------------------------- callback

    public function referenceFromCallback(array $payload): ?string
    {
        $prn = $payload['PRN'] ?? $payload['prn'] ?? null;

        return $prn !== null && $prn !== '' ? (string) $prn : null;
    }

    public function handleCallback(array $payload): PaymentResult
    {
        $reference = $this->referenceFromCallback($payload) ?? '';

        if (! $this->isSigned($payload)) {
            $this->log('warning', 'Callback signature mismatch', ['reference' => $reference, 'payload' => $payload]);
            throw InvalidSignatureException::for($this->driverKey());
        }

        // PS is "true"/"false" in the kit; one public SDK documents "success"/"failure" — accept both.
        $psRaw = strtolower(trim((string) ($payload['PS'] ?? '')));
        $ps = in_array($psRaw, ['true', 'success', '1', 'yes'], true);
        $rc = strtolower(trim((string) ($payload['RC'] ?? '')));
        $uid = isset($payload['UID']) && $payload['UID'] !== '' ? (string) $payload['UID'] : null;
        $paid = isset($payload['P_AMT']) && is_numeric($payload['P_AMT']) ? Money::rupees($payload['P_AMT']) : null;

        $status = match (true) {
            $rc === 'cancelled', $rc === 'canceled' => PaymentStatus::Cancelled,
            $ps && $rc === 'successful' => PaymentStatus::Completed,
            $ps => PaymentStatus::Pending,     // signed success flag with an unexpected RC — let verify() decide
            default => PaymentStatus::Failed,
        };

        return $this->result(
            status: $status,
            reference: $reference,
            providerReference: $uid,
            amount: $paid,
            raw: $payload,
            verified: $status === PaymentStatus::Cancelled,
            message: $rc !== '' ? $rc : null,
            meta: array_filter([
                'bank_id' => $payload['BC'] ?? null,
                'initiator' => $payload['INI'] ?? null,
                // A later check has no callback, and Fonepay does not answer without these.
                'verify_with' => array_filter(['bid' => (string) ($payload['BC'] ?? ''), 'uid' => (string) $uid]),
            ]),
        );
    }

    // ---------------------------------------------------------------- verify

    public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult
    {
        // Bank details from an unsigned message would make Fonepay answer "failed" for a payment that is fine.
        $callback = is_array($context['callback'] ?? null) && $this->isSigned($context['callback']) ? $context['callback'] : [];

        $bid = (string) ($context['bid'] ?? $callback['BC'] ?? '');
        $uid = (string) ($context['uid'] ?? $context['provider_reference'] ?? $callback['UID'] ?? '');
        $amount = $this->resolveAmount($expectedAmount, $context, $callback);

        if ($bid === '' || $uid === '') {
            // No redirect data: a dynamic-QR payment can still be checked through the QR status API.
            if ($this->qrConfigured() && ($context['qr'] ?? true)) {
                return $this->unlessStillPayable($this->qrStatus($reference, $expectedAmount), $context['started_at'] ?? null);
            }
            throw new GatewayException(sprintf(
                'Fonepay: verificationMerchant for [%s] needs BID, UID and AMT. They come from the callback (BC, UID, P_AMT); pass them as $context[\'callback\'] or $context[\'bid\'] / [\'uid\'] / [\'amount\'].',
                $reference,
            ));
        }
        if ($amount === null) {
            throw new GatewayException(sprintf('Fonepay: verificationMerchant for [%s] needs the amount (AMT); pass $expectedAmount or $context[\'amount\'].', $reference));
        }

        $query = [
            'PRN' => $reference,
            'PID' => (string) $this->cfg('merchant_code'),
            'BID' => $bid,
            'AMT' => $amount->toDecimalString(),
            'UID' => $uid,
        ];
        $query['DV'] = $this->hmac()->hex(HmacSigner::values($query, self::VERIFY_SIGNED));

        $response = $this->http()->get($this->endpoint('verify'), $query);
        $data = $this->decodeVerification($response);

        if ($response->failed() && ! array_key_exists('success', $data)) {
            $this->fail("verificationMerchant returned HTTP {$response->status()}", null, $data, $response->status());
        }

        $success = self::boolish($data['success'] ?? null);
        $message = isset($data['message']) ? (string) $data['message'] : null;
        $code = strtolower((string) ($data['response_code'] ?? $data['responseCode'] ?? $data['paymentStatus'] ?? ''));
        $status = match (true) {
            $success === true && ($code === '' || in_array($code, ['successful', 'success'], true)) => PaymentStatus::Completed,
            $success === true => PaymentStatus::Ambiguous,   // success flag with an unexpected code — recheck
            $success === false => str_contains(strtolower((string) $message), 'cancel') ? PaymentStatus::Cancelled : PaymentStatus::Failed,
            default => PaymentStatus::Ambiguous,
        };

        $raw = $data['txnAmount'] ?? $data['amount'] ?? null;
        $actual = is_numeric($raw) ? Money::rupees($raw) : $amount;
        if ($status === PaymentStatus::Completed) {
            $this->assertAmount($expectedAmount, $actual, $reference);
        }

        return $this->result(
            status: $status,
            reference: $reference,
            providerReference: $uid,
            amount: $status === PaymentStatus::Completed ? $actual : null,
            raw: $data,
            verified: true,
            message: $message,
            paidAt: $status === PaymentStatus::Completed ? Carbon::now() : null,
            meta: ['bank_id' => $bid],
        );
    }

    /**
     * verificationMerchant answers with XML in every known integration; accept JSON as well.
     */
    protected function decodeVerification(Response $response): array
    {
        $json = $response->json();
        if (is_array($json)) {
            return $json;
        }
        $body = trim($response->body());
        if ($body !== '' && str_starts_with($body, '<')) {
            $prev = libxml_use_internal_errors(true);
            $xml = simplexml_load_string($body);
            libxml_use_internal_errors($prev);
            if ($xml !== false) {
                $data = json_decode((string) json_encode($xml), true);
                if (is_array($data)) {
                    return array_map(fn ($v) => is_array($v) && $v === [] ? '' : $v, $data);
                }
            }
        }
        $this->log('error', 'Unparseable verificationMerchant response', $this->describeBody($response));
        throw new GatewayException(
            sprintf('%s: unparseable response (HTTP %d) during verificationMerchant.', $this->driverLabel(), $response->status()),
            null,
            $this->describeBody($response),
            $response->status(),
        );
    }

    // ---------------------------------------------------------------- dynamic QR

    /**
     * Issue a dynamic Fonepay QR (EMV string) for $request. Requires `qr_username` / `qr_password`.
     * The raw response carries `thirdpartyQrWebSocketUrl`; the payment itself is confirmed with
     * qrStatus() (or verify() without callback data) once the customer has scanned and paid.
     */
    public function generateQr(PaymentRequest $request): QrPayload
    {
        $this->assertQrConfigured();
        if (strlen($request->reference) > self::PRN_MAX) {
            throw new \InvalidArgumentException(sprintf('Fonepay PRN (reference) must be at most %d characters.', self::PRN_MAX));
        }

        $body = [
            'amount' => $request->totalAmount()->toCompactString(),
            'remarks1' => mb_substr(trim((string) ($request->meta['remarks'] ?? $request->description)), 0, self::QR_REMARKS_MAX) ?: 'Payment',
            'remarks2' => mb_substr(trim((string) ($request->meta['remarks2'] ?? 'N/A')), 0, self::QR_REMARKS_MAX) ?: 'N/A',
            'prn' => $request->reference,
            'merchantCode' => (string) $this->cfg('merchant_code'),
        ];
        $body['dataValidation'] = $this->hmac()->hex(HmacSigner::values($body, ['amount', 'prn', 'merchantCode', 'remarks1', 'remarks2']));
        $body['username'] = (string) $this->cfg('qr_username');
        $body['password'] = (string) $this->cfg('qr_password');

        $response = $this->http()->asJson()->post($this->endpoint('qr'), $body);
        $data = $this->json($response, 'thirdPartyDynamicQrDownload');

        $qr = $data['qrMessage'] ?? null;
        if ($response->failed() || self::boolish($data['success'] ?? null) !== true || ! is_string($qr) || $qr === '') {
            $this->fail(
                'QR request failed: '.($data['message'] ?? 'HTTP '.$response->status()),
                isset($data['errorCode']) ? (string) $data['errorCode'] : null,
                $data,
                $response->status(),
            );
        }

        $this->log('info', 'generateQr', ['reference' => $request->reference, 'status' => $data['status'] ?? null]);

        return new QrPayload(
            reference: $request->reference,
            qrString: $qr,
            imageDataUri: null,          // Fonepay returns the EMV string only; render it with any QR library
            providerReference: null,     // the trace id only exists after payment (qrStatus → fonepayTraceId)
            expiresAt: null,
            raw: $data,
            webSocketUrl: is_string($data['thirdpartyQrWebSocketUrl'] ?? null) ? $data['thirdpartyQrWebSocketUrl'] : null,
        );
    }

    /**
     * Status of a dynamic-QR payment (thirdPartyDynamicQrGetStatus). The API returns no amount, so a
     * `success` has a null amount and meta['amount_unverified'] = true. The kit's "pending" example is identical to "failed", so treat
     * `failed` as final only after the QR has expired on your side.
     */
    public function qrStatus(string $reference, ?Money $expectedAmount = null): PaymentResult
    {
        $this->assertQrConfigured();

        $body = [
            'prn' => $reference,
            'merchantCode' => (string) $this->cfg('merchant_code'),
        ];
        $body['dataValidation'] = $this->hmac()->hex(HmacSigner::values($body, ['prn', 'merchantCode']));
        $body['username'] = (string) $this->cfg('qr_username');
        $body['password'] = (string) $this->cfg('qr_password');

        $response = $this->http()->asJson()->post($this->endpoint('qr_status'), $body);
        $data = $this->json($response, 'thirdPartyDynamicQrGetStatus');

        if ($response->failed() && ! isset($data['paymentStatus'])) {
            $this->fail("thirdPartyDynamicQrGetStatus returned HTTP {$response->status()}", isset($data['errorCode']) ? (string) $data['errorCode'] : null, $data, $response->status());
        }

        $native = strtolower((string) ($data['paymentStatus'] ?? ''));
        $status = match ($native) {
            'success' => PaymentStatus::Completed,
            'failed' => PaymentStatus::Failed,
            'pending' => PaymentStatus::Pending,
            default => PaymentStatus::Ambiguous,
        };
        $trace = isset($data['fonepayTraceId']) && $data['fonepayTraceId'] !== '' ? (string) $data['fonepayTraceId'] : null;

        return $this->result(
            status: $status,
            reference: $reference,
            providerReference: $trace,
            amount: null,
            raw: $data,
            verified: true,
            message: $native !== '' ? $native : ($data['message'] ?? null),
            paidAt: $status === PaymentStatus::Completed ? Carbon::now() : null,
            meta: $status === PaymentStatus::Completed ? ['amount_unverified' => true] : [],
        );
    }

    // ---------------------------------------------------------------- helpers

    protected function isSigned(array $callback): bool
    {
        $dv = $callback['DV'] ?? $callback['dv'] ?? null;

        return is_string($dv) && $dv !== '' && $this->hmac()->verifyHex(HmacSigner::values($callback, self::CALLBACK_SIGNED), $dv);
    }

    /** Fonepay answers "failed" for a QR nobody has paid yet, so for the first day that only means "not paid". */
    protected function unlessStillPayable(PaymentResult $result, mixed $startedAt): PaymentResult
    {
        return $result->status === PaymentStatus::Failed && $startedAt instanceof CarbonInterface && $startedAt->copy()->addDay()->isFuture()
            ? $result->with(['status' => PaymentStatus::Pending])
            : $result;
    }

    protected function hmac(): HmacSigner
    {
        return $this->hmac ??= HmacSigner::sha512((string) $this->cfg('secret_key'));
    }

    protected function qrConfigured(): bool
    {
        return (string) $this->cfg('qr_username', '') !== '' && (string) $this->cfg('qr_password', '') !== '';
    }

    protected function assertQrConfigured(): void
    {
        if (! $this->qrConfigured()) {
            throw new GatewayException('Fonepay: the Dynamic QR API needs drivers.fonepay.qr_username and qr_password (issued by Fonepay with the merchant code).');
        }
    }

    protected static function boolish(mixed $v): ?bool
    {
        if (is_bool($v)) {
            return $v;
        }
        $s = strtolower(trim((string) $v));

        return match ($s) {
            'true', '1', 'yes' => true,
            'false', '0', 'no' => false,
            default => null,
        };
    }

    /** The RU must land on the package callback (signature + verification), never on the app's "thank you" page. */
    protected function returnUrl(?string $override = null): string
    {
        return $override ?? $this->cfg('return_url') ?? $this->packageCallbackUrl('callback');
    }

    protected function resolveAmount(?Money $expected, array $context, array $callback): ?Money
    {
        if ($expected !== null) {
            return $expected;
        }
        if (isset($context['amount'])) {
            return $context['amount'] instanceof Money ? $context['amount'] : Money::paisa((int) $context['amount']);
        }
        if (isset($callback['P_AMT']) && is_numeric($callback['P_AMT'])) {
            return Money::rupees($callback['P_AMT']);
        }

        return null;
    }
}
