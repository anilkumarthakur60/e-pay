<?php

namespace Anil\EPay\Drivers\Bank;

use Anil\EPay\Contracts\SupportsWebhook;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRedirect;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\Capability;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Signers\RsaSigner;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * NCHL NPI (National Payments Interface) — ⚠ UNVERIFIED PLACEHOLDER, read before enabling.
 *
 * What the official NPI spec actually is (npidoc.connectips.com, checked 2026-10):
 *   https://npidoc.connectips.com/docs/NPI/NPI_Specification/api_specifications
 *   https://npidoc.connectips.com/docs/NPI/NPI_Specification/security_features
 *   https://npidoc.connectips.com/docs/NPI/NPI_Specification/handling_of_response_codes
 * It is a MEMBER fund-transfer / payout API (banks, PSPs, corporates) reached over an NCHL VPN:
 *   - OAuth 2.0: POST /oauth/token (Basic client credentials; grant_type=password then refresh_token;
 *     access token ~300 s, refresh token ~12 h); resource calls use "Authorization: Bearer".
 *   - POST /api/postcipsbatch (real-time connectIPS) and /api/postnchlipsbatch (non-real-time) with
 *     {cipsBatchDetail, cipsTransactionDetailList, token}; lookups /api/getcipstxnbyinstructionid etc.
 *   - token = base64(SHA256withRSA("batchId,debtorAgent,debtorBranch,debtorAccount,batchAmount,batchCrncy,
 *     instructionId,creditorAgent,creditorBranch,creditorAccount,amount,<userId>")) signed with the member PFX.
 *   - Amounts are NPR with two decimals (BigDecimal), NOT paisa.
 *   - Codes: debitStatus 000 success / 999 timeout / 1000 rejected / ENTR in progress; creditStatus 000, 999,
 *     DEFER = success, 1000 rejected; technical E001 invalid IP, E003 invalid token, E007 validation, E999 error.
 * There is NO public "payment/init → paymentUrl" merchant-collection API in the NPI spec. Merchant collection
 * on NCHL rails is connectIPS (ConnectIpsDriver) or NEPALPAY QR (NepalPayQrDriver), both now aligned with
 * the official docs. The flow below is the spec author's assumption (requirement.md §6.8) and could not be
 * verified against any NCHL document; keep it disabled unless NCHL hands you a kit that matches it, and then
 * set every URL through config `endpoint_override`.
 *
 * Assumed endpoints                                            // ⚠ confirm with NCHL NPI docs
 *   UAT  init    https://uat.connectips.com/npi/api/v1/payment/init
 *   UAT  status  https://uat.connectips.com/npi/api/v1/payment/status
 *   Live init    https://npi.connectips.com/api/v1/payment/init
 *   Live status  https://npi.connectips.com/api/v1/payment/status
 *
 * Assumed auth: HTTP Basic (app_id:app_password) + SHA256withRSA token signed with the merchant PFX,
 * exactly like connectIPS.                                     // ⚠ official NPI uses OAuth 2.0 Bearer tokens
 *
 * Assumed flow
 *   initiate()        POST init → {paymentUrl, transactionId} → GET redirect
 *   handleCallback()  GET return_url?referenceId=...&status=...  → provisional, unverified
 *   verify()          POST status → SUCCESS|FAILED|PENDING|ERROR
 *   webhook           signed JSON; signature verified with `nchl_public_cert`
 *
 * Spec: requirement.md §6.8
 */
class NpiDriver extends AbstractNchlDriver implements SupportsWebhook
{
    public const REFERENCE_MAX = 20;

    public const REMARKS_MAX = 50;

    /** Header NCHL puts the base64 SHA256withRSA signature of the raw body in. */
    public const DEFAULT_SIGNATURE_HEADER = 'X-NCHL-Signature'; // ⚠ confirm with NCHL NPI docs

    private ?RsaSigner $nchlVerifier = null;

    public function name(): Provider
    {
        return Provider::Npi;
    }

    protected function capabilities(): array
    {
        return [Capability::Webhook];
    }

    protected function endpointMap(): array
    {
        return [
            'sandbox' => [
                'init' => 'https://uat.connectips.com/npi/api/v1/payment/init',     // ⚠ confirm with NCHL NPI docs
                'status' => 'https://uat.connectips.com/npi/api/v1/payment/status', // ⚠ confirm with NCHL NPI docs
            ],
            'live' => [
                'init' => 'https://npi.connectips.com/api/v1/payment/init',         // ⚠ confirm with NCHL NPI docs
                'status' => 'https://npi.connectips.com/api/v1/payment/status',     // ⚠ confirm with NCHL NPI docs
            ],
        ];
    }

    // ---------------------------------------------------------------- initiate

    public function initiate(PaymentRequest $request): PaymentRedirect
    {
        $body = $this->initBody($request);

        $response = $this->authed()->asJson()->post($this->endpoint('init'), $body);
        $data = $this->json($response, 'payment/init');

        $paymentUrl = $data['paymentUrl'] ?? $data['payment_url'] ?? null;
        if ($response->failed() || ! is_string($paymentUrl) || $paymentUrl === '') {
            $this->fail(
                'payment/init did not return a paymentUrl: '.($data['statusDesc'] ?? $data['message'] ?? 'HTTP '.$response->status()),
                isset($data['status']) ? (string) $data['status'] : null,
                $data,
                $response->status(),
            );
        }

        $providerRef = isset($data['transactionId']) ? (string) $data['transactionId'] : null;
        $expiresAt = isset($data['expiresAt']) ? Carbon::parse($data['expiresAt']) : null;

        $this->log('info', 'initiate', ['reference' => $request->reference, 'transactionId' => $providerRef]);

        return PaymentRedirect::get($paymentUrl, $request->reference, $providerRef, $expiresAt, ['raw' => $data]);
    }

    /**
     * Request body for payment/init. The token signs the connectIPS-style canonical string
     * "MERCHANTID=..,APPID=..,APPNAME=..,REFERENCEID=..,TXNDATE=..,TXNCRNCY=..,TXNAMT=..,REMARKS=..,PARTICULARS=..,TOKEN=TOKEN".
     * ⚠ confirm field names and token string with NCHL NPI docs
     */
    protected function initBody(PaymentRequest $request): array
    {
        $reference = self::assertMaxLength($request->reference, self::REFERENCE_MAX, 'NPI referenceId (reference)');
        $signed = [
            'MERCHANTID' => (string) $this->cfg('merchant_id'),
            'APPID' => (string) $this->cfg('app_id'),
            'APPNAME' => (string) $this->cfg('app_name'),
            'REFERENCEID' => $reference,
            'TXNDATE' => Carbon::now()->format('d-m-Y'),
            'TXNCRNCY' => 'NPR',
            'TXNAMT' => (string) $request->totalAmount()->paisa,
            'REMARKS' => self::limit((string) ($request->meta['remarks'] ?? $request->description), self::REMARKS_MAX),
            'PARTICULARS' => self::limit((string) ($request->meta['particulars'] ?? $request->description), self::REMARKS_MAX),
        ];

        return [
            'merchantId' => $signed['MERCHANTID'],
            'appId' => $signed['APPID'],
            'appName' => $signed['APPNAME'],
            'referenceId' => $signed['REFERENCEID'],
            'txnDate' => $signed['TXNDATE'],
            'txnCurrency' => $signed['TXNCRNCY'],
            'txnAmount' => (int) $signed['TXNAMT'],
            'remarks' => $signed['REMARKS'],
            'particulars' => $signed['PARTICULARS'],
            'returnUrl' => $this->returnUrl($request->successUrl),
            'token' => $this->sign($signed + ['TOKEN' => 'TOKEN']),
        ];
    }

    // ---------------------------------------------------------------- callback

    public function referenceFromCallback(array $payload): ?string
    {
        $ref = $payload['referenceId'] ?? $payload['REFERENCEID'] ?? $payload['TXNID'] ?? $payload['reference'] ?? null;

        return $ref !== null && $ref !== '' ? (string) $ref : null;
    }

    public function handleCallback(array $payload): PaymentResult
    {
        $reference = $this->referenceFromCallback($payload);
        if ($reference === null) {
            return $this->result(PaymentStatus::Failed, '', null, null, $payload, false, 'Callback did not include referenceId.');
        }

        $native = strtoupper((string) ($payload['status'] ?? ''));
        $status = $native === 'CANCELLED' ? PaymentStatus::Cancelled : PaymentStatus::Pending;

        return $this->result(
            status: $status,
            reference: $reference,
            providerReference: isset($payload['transactionId']) ? (string) $payload['transactionId'] : null,
            raw: $payload,
            verified: $status === PaymentStatus::Cancelled,
            message: $status === PaymentStatus::Cancelled ? 'User cancelled' : 'Awaiting server-side status check.',
        );
    }

    // ---------------------------------------------------------------- verify

    public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult
    {
        $merchantId = (string) $this->cfg('merchant_id');
        $appId = (string) $this->cfg('app_id');

        $response = $this->authed()->asJson()->post($this->endpoint('status'), [
            'merchantId' => $merchantId,
            'appId' => $appId,
            'referenceId' => $reference,
            // ⚠ confirm token string with NCHL NPI docs
            'token' => $this->sign(['MERCHANTID' => $merchantId, 'APPID' => $appId, 'REFERENCEID' => $reference]),
        ]);
        $data = $this->json($response, 'payment/status');

        if ($response->failed() && ! isset($data['status'])) {
            $this->fail("payment/status returned HTTP {$response->status()}", null, $data, $response->status());
        }

        $status = $this->mapStatus((string) ($data['status'] ?? ''));
        $actual = $this->amountFrom($data);

        if ($status === PaymentStatus::Completed) {
            $this->assertAmount($expectedAmount, $actual, $reference);
        }

        return $this->result(
            status: $status,
            reference: $reference,
            providerReference: isset($data['transactionId']) ? (string) $data['transactionId'] : ($context['provider_reference'] ?? null),
            amount: $status === PaymentStatus::Completed ? $actual : null,
            raw: $data,
            verified: true,
            message: $data['statusDesc'] ?? $data['message'] ?? null,
            paidAt: $status === PaymentStatus::Completed ? Carbon::now() : null,
        );
    }

    // ---------------------------------------------------------------- webhook

    /**
     * True only when `nchl_public_cert` is configured AND the signature validates.
     * Signature location (⚠ confirm with NCHL NPI docs):
     *   1. header `X-NCHL-Signature` (configurable `webhook_signature_header`): signs the raw request body
     *   2. body field `signature`: signs "MERCHANTID=..,APPID=..,REFERENCEID=..,TXNAMT=..,STATUS=.."
     */
    public function verifyWebhookSignature(Request $request): bool
    {
        $verifier = $this->nchlVerifier();
        if ($verifier === null) {
            $this->log('warning', 'Webhook received but nchl_public_cert is not configured; treating as unsigned.');

            return false;
        }

        $header = (string) $this->cfg('webhook_signature_header', self::DEFAULT_SIGNATURE_HEADER);
        $headerSig = (string) $request->header($header, '');
        if ($headerSig !== '') {
            return $verifier->verifyBase64((string) $request->getContent(), $headerSig);
        }

        $payload = $request->all();
        $bodySig = (string) ($payload['signature'] ?? $payload['token'] ?? '');
        if ($bodySig === '') {
            return false;
        }

        return $verifier->verifyBase64(self::webhookMessage($payload), $bodySig);
    }

    public function acceptsUnsignedWebhook(Request $request): bool
    {
        return $this->nchlVerifier() === null;
    }

    /** Canonical string a body-embedded webhook signature covers. ⚠ confirm with NCHL NPI docs */
    public static function webhookMessage(array $payload): string
    {
        return self::canonical([
            'MERCHANTID' => (string) ($payload['merchantId'] ?? ''),
            'APPID' => (string) ($payload['appId'] ?? ''),
            'REFERENCEID' => (string) ($payload['referenceId'] ?? ''),
            'TXNAMT' => (string) ($payload['txnAmount'] ?? ''),
            'STATUS' => (string) ($payload['status'] ?? ''),
        ]);
    }

    public function handleWebhook(Request $request): PaymentResult
    {
        $payload = $request->all();
        $verified = $this->verifyWebhookSignature($request);
        $reference = $this->referenceFromCallback($payload) ?? '';
        $status = $this->mapStatus((string) ($payload['status'] ?? ''));
        $amount = $this->amountFrom($payload);

        $this->log('info', 'webhook', ['reference' => $reference, 'status' => $status->value, 'verified' => $verified]);

        return $this->result(
            status: $status,
            reference: $reference,
            providerReference: isset($payload['transactionId']) ? (string) $payload['transactionId'] : null,
            amount: $amount,
            raw: $payload,
            verified: $verified,
            message: $payload['statusDesc'] ?? $payload['message'] ?? null,
            paidAt: $status === PaymentStatus::Completed ? Carbon::now() : null,
        );
    }

    // ---------------------------------------------------------------- helpers

    protected function mapStatus(string $native): PaymentStatus
    {
        return match (strtoupper(trim($native))) {
            'SUCCESS', 'COMPLETED' => PaymentStatus::Completed,
            'FAILED', 'FAILURE' => PaymentStatus::Failed,
            'CANCELLED', 'CANCELED' => PaymentStatus::Cancelled,
            'PENDING', 'INITIATED', 'PROCESSING' => PaymentStatus::Pending,
            'EXPIRED' => PaymentStatus::Expired,
            'NOT_FOUND', 'NOTFOUND' => PaymentStatus::NotFound,
            default => PaymentStatus::Ambiguous,   // ERROR or unknown — retry later
        };
    }

    /** Amount is paisa in `txnAmount` (connectIPS convention). ⚠ confirm with NCHL NPI docs */
    protected function amountFrom(array $data): ?Money
    {
        $raw = $data['txnAmount'] ?? $data['amount'] ?? null;

        return is_numeric($raw) ? Money::paisa((int) $raw) : null;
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
