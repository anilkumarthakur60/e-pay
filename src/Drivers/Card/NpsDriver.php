<?php

namespace Anil\EPay\Drivers\Card;

use Anil\EPay\Contracts\SupportsInstruments;
use Anil\EPay\Drivers\AbstractDriver;
use Anil\EPay\DTO\Instrument;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRedirect;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\Capability;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\Signers\HmacSigner;
use Illuminate\Support\Carbon;

/**
 * Nepal Payment Solution (NPS) — "OnePG" aggregator for cards, wallets and bank accounts.
 *
 * NPS publishes no developer documentation; the Checkout API guide ("OnePG Payment Gateway
 * Integration Guide") is handed out after merchant onboarding (https://nepalpayment.com/).
 * What could be verified without credentials (Oct 2026, by probing the hosts):
 *   - Sandbox API host https://apisandbox.nepalpayment.com/ exists ("NPX - OnePG API") and the
 *     four endpoints below are served at the root path: GET → 405, POST without credentials →
 *     401 with `WWW-Authenticate: Basic realm="Username and Password Mandatory"`; a POST with
 *     bad credentials answers HTTP 200 {"code":"1","message":"Error","errors":[{"error_code":
 *     "400","error_message":"Unauthorized Access"}]} — this is the envelope the driver expects.
 *   - Sandbox gateway https://gatewaysandbox.nepalpayment.com/ ("Welcome To OnePG Gateway!");
 *     /Payment/Index answers a POST without a valid ProcessId with 302 → /Error.
 *   - Live gateway https://gateway.nepalpayment.com/ resolves and serves the same OnePG page.
 *   - ⚠ api.nepalpayment.com does NOT resolve; the live API host must be taken from the merchant
 *     kit and set through config drivers.nps.endpoint_override.
 *   - ⚠ The signature recipe (HMAC-SHA512 over the values sorted by key, hex) follows the spec
 *     (requirement.md §6.11) and could not be checked against an official document.
 *
 * Endpoints
 *   API base  sandbox https://apisandbox.nepalpayment.com/   live ⚠ (see above)
 *             GetProcessId, CheckTransactionStatus, GetServiceCharge, GetPaymentInstrumentDetails
 *   Gateway   sandbox https://gatewaysandbox.nepalpayment.com/Payment/Index
 *             live    https://gateway.nepalpayment.com/Payment/Index
 *
 * Every API call uses Basic auth (api_username:api_password) and carries a Signature:
 * hex(HMAC-SHA512(concatenation of the VALUES of all other fields sorted by key, secret_key)). ⚠
 *
 * Spec: requirement.md §6.11
 */
class NpsDriver extends AbstractDriver implements SupportsInstruments
{
    private ?HmacSigner $signer = null;

    public function name(): Provider
    {
        return Provider::Nps;
    }

    public function requiredConfig(): array
    {
        return ['merchant_id', 'merchant_name', 'api_username', 'api_password', 'secret_key'];
    }

    protected function capabilities(): array
    {
        return [Capability::Instruments];
    }

    protected function endpointMap(): array
    {
        return [
            'sandbox' => [
                'gateway' => 'https://gatewaysandbox.nepalpayment.com/Payment/Index',
                'get_process_id' => 'https://apisandbox.nepalpayment.com/GetProcessId',
                'check_status' => 'https://apisandbox.nepalpayment.com/CheckTransactionStatus',
                'service_charge' => 'https://apisandbox.nepalpayment.com/GetServiceCharge',
                'instruments' => 'https://apisandbox.nepalpayment.com/GetPaymentInstrumentDetails',
            ],
            'live' => [
                'gateway' => 'https://gateway.nepalpayment.com/Payment/Index',
                // ⚠ api.nepalpayment.com does not resolve (Oct 2026); set endpoint_override from the merchant kit.
                'get_process_id' => 'https://api.nepalpayment.com/GetProcessId', // ⚠
                'check_status' => 'https://api.nepalpayment.com/CheckTransactionStatus', // ⚠
                'service_charge' => 'https://api.nepalpayment.com/GetServiceCharge', // ⚠
                'instruments' => 'https://api.nepalpayment.com/GetPaymentInstrumentDetails', // ⚠
            ],
        ];
    }

    // ---------------------------------------------------------------- signing

    protected function signer(): HmacSigner
    {
        return $this->signer ??= HmacSigner::sha512((string) $this->cfg('secret_key'));
    }

    /**
     * NPS signature: sort the fields by key name, concatenate their values (no separator),
     * HMAC-SHA512 with the merchant secret, hex-encode. "Signature" itself is never included.
     * ⚠ Not publicly documented — confirm against the OnePG integration guide from NPS.
     */
    protected function sign(array $fields): string
    {
        unset($fields['Signature']);
        ksort($fields, SORT_STRING);

        return $this->signer()->hex(implode('', array_map(fn ($v) => (string) $v, $fields)));
    }

    /** Drop nulls, add Signature. */
    protected function signed(array $fields): array
    {
        $fields = array_filter($fields, fn ($v) => $v !== null && $v !== '');
        $fields['Signature'] = $this->sign($fields);

        return $fields;
    }

    protected function merchantFields(): array
    {
        return [
            'MerchantId' => (string) $this->cfg('merchant_id'),
            'MerchantName' => (string) $this->cfg('merchant_name'),
        ];
    }

    /** POST a signed, Basic-auth JSON request and return the "data" element. */
    protected function call(string $endpoint, array $fields, string $context): array
    {
        $response = $this->http()
            ->withBasicAuth((string) $this->cfg('api_username'), (string) $this->cfg('api_password'))
            ->asJson()
            ->post($this->endpoint($endpoint), $this->signed($fields));

        $data = $this->json($response, $context);
        $code = (string) ($data['code'] ?? ($response->successful() ? '0' : $response->status()));

        if ($response->failed() || $code !== '0') {
            $errors = $data['errors'] ?? [];
            $detail = is_array($errors) && $errors !== [] ? ' '.json_encode($errors) : '';
            $this->fail("{$context} failed: ".($data['message'] ?? 'unknown error').$detail, $code, $data, $response->status());
        }

        return is_array($data['data'] ?? null) ? $data['data'] : [];
    }

    // ---------------------------------------------------------------- initiate

    public function initiate(PaymentRequest $request): PaymentRedirect
    {
        $amount = $request->totalAmount()->toDecimalString();

        $process = $this->call('get_process_id', $this->merchantFields() + [
            'Amount' => $amount,
            'MerchantTxnId' => $request->reference,
        ], 'GetProcessId');

        $processId = (string) ($process['ProcessId'] ?? '');
        if ($processId === '') {
            $this->fail('GetProcessId returned no ProcessId', null, $process);
        }

        $fields = $this->signed($this->merchantFields() + [
            'Amount' => $amount,
            'MerchantTxnId' => $request->reference,
            'ProcessId' => $processId,
            'TransactionRemarks' => $request->description,
            'InstrumentCode' => $request->meta['instrument_code'] ?? null,
            'ResponseUrl' => $this->successUrl($request->successUrl),
        ]);

        $this->log('info', 'initiate', ['reference' => $request->reference, 'process_id' => $processId, 'amount' => $amount]);

        return PaymentRedirect::post(
            $this->endpoint('gateway'),
            $fields,
            $request->reference,
            $processId,
            null,
            ['process_id' => $processId, 'instrument_code' => $fields['InstrumentCode'] ?? null],
        );
    }

    // ---------------------------------------------------------------- callback

    public function referenceFromCallback(array $payload): ?string
    {
        $ref = $payload['MerchantTxnId'] ?? $payload['merchantTxnId'] ?? null;

        return $ref !== null && $ref !== '' ? (string) $ref : null;
    }

    /** The return GET carries no signature, so the result is provisional: always verify(). */
    public function handleCallback(array $payload): PaymentResult
    {
        $gatewayTxn = $payload['GatewayTxnId'] ?? $payload['gatewayTxnId'] ?? null;

        return $this->result(
            PaymentStatus::Pending,
            $this->referenceFromCallback($payload) ?? '',
            $gatewayTxn !== null && $gatewayTxn !== '' ? (string) $gatewayTxn : null,
            null,
            $payload,
            false,
            'Awaiting server-side verification.',
        );
    }

    // ---------------------------------------------------------------- verify

    public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult
    {
        $data = $this->call('check_status', $this->merchantFields() + ['MerchantTxnId' => $reference], 'CheckTransactionStatus');

        $status = $this->mapStatus((string) ($data['Status'] ?? ''));
        $amount = isset($data['Amount']) && is_numeric($data['Amount']) ? Money::rupees($data['Amount']) : null;
        $fee = isset($data['ServiceCharge']) && is_numeric($data['ServiceCharge']) ? Money::rupees($data['ServiceCharge']) : null;

        if ($status === PaymentStatus::Completed) {
            $this->assertAmount($expectedAmount, $amount, $reference);
        }

        $providerRef = $data['GatewayReferenceNo'] ?? $data['GatewayTxnId'] ?? null;

        return $this->result(
            $status,
            $reference,
            $providerRef !== null && $providerRef !== '' ? (string) $providerRef : null,
            $amount,
            $data,
            true,
            $data['Message'] ?? $data['StatusDescription'] ?? null,
            $fee,
            $status === PaymentStatus::Completed ? $this->parseTime($data['TransactionDate'] ?? $data['PaymentDate'] ?? null) : null,
            [
                'native_status' => $data['Status'] ?? null,
                'instrument' => $data['Instrument'] ?? null,
                'institution' => $data['Institution'] ?? null,
                'process_id' => $data['ProcessId'] ?? null,
            ],
        );
    }

    protected function mapStatus(string $status): PaymentStatus
    {
        return match (strtolower($status)) {
            'success', 'successful', 'completed' => PaymentStatus::Completed,
            'pending', 'initiated', 'processing' => PaymentStatus::Pending,
            'fail', 'failed', 'failure' => PaymentStatus::Failed,
            'cancel', 'cancelled', 'canceled' => PaymentStatus::Cancelled,
            'expired' => PaymentStatus::Expired,
            'notfound', 'not found', 'not_found' => PaymentStatus::NotFound,
            default => PaymentStatus::Ambiguous,
        };
    }

    // ---------------------------------------------------------------- extras

    /** @return Instrument[] wallets, banks and cards the merchant may offer in a selector. */
    public function instruments(): array
    {
        $data = $this->call('instruments', $this->merchantFields(), 'GetPaymentInstrumentDetails');

        // Either a flat list or grouped under a key ("Instruments" / "PaymentInstruments").
        $list = array_is_list($data) ? $data : ($data['Instruments'] ?? $data['PaymentInstruments'] ?? $data['instruments'] ?? []);

        $out = [];
        foreach ($list as $row) {
            if (! is_array($row)) {
                continue;
            }
            $code = (string) ($row['InstrumentCode'] ?? $row['instrumentCode'] ?? '');
            if ($code === '') {
                continue;
            }
            $out[] = new Instrument(
                code: $code,
                name: (string) ($row['InstrumentName'] ?? $row['InstitutionName'] ?? $row['instrumentName'] ?? $code),
                type: isset($row['BankType']) ? (string) $row['BankType'] : (isset($row['InstrumentType']) ? (string) $row['InstrumentType'] : null),
                logoUrl: $row['LogoUrl'] ?? $row['LogoURL'] ?? $row['logoUrl'] ?? null,
                raw: $row,
            );
        }

        return $out;
    }

    /** GetServiceCharge: the fee NPS will add for $amount, optionally for a specific instrument. */
    public function serviceCharge(Money $amount, ?string $instrumentCode = null): Money
    {
        $data = $this->call('service_charge', $this->merchantFields() + [
            'Amount' => $amount->toDecimalString(),
            'InstrumentCode' => $instrumentCode,
        ], 'GetServiceCharge');

        foreach (['ServiceCharge', 'serviceCharge', 'Charge', 'ChargeAmount'] as $key) {
            if (isset($data[$key]) && is_numeric($data[$key])) {
                return Money::rupees($data[$key], $amount->currency);
            }
        }
        if (isset($data['TotalAmount']) && is_numeric($data['TotalAmount'])) {
            return Money::rupees($data['TotalAmount'], $amount->currency)->subtract($amount);
        }

        $this->fail('GetServiceCharge returned no charge amount', null, $data);
    }

    protected function parseTime(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
