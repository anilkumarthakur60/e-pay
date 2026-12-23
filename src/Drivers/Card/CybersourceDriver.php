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
use Anil\EPay\Signers\CybersourceSigner;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Cybersource Secure Acceptance — Hosted Checkout.
 *
 * Shared by every bank card gateway in Nepal that fronts Cybersource (NIC Asia, Global IME,
 * Laxmi Sunrise, NIMB, ...). Each bank is a separate config instance with its own
 * access_key / profile_id / secret_key and an "acquirer" label. See docs/providers/cybersource-banks.md
 * for which banks are confirmed to use Cybersource.
 *
 * Endpoints (verified against the official docs, Oct 2026)
 *   Hosted checkout   sandbox https://testsecureacceptance.cybersource.com/pay
 *                     live    https://secureacceptance.cybersource.com/pay
 *     https://developer.cybersource.com/docs/cybs/en-us/sa/developer/all/sa-hosted/secure-acceptance/sa-payment-txns/sa-endpoints-txn-types.html
 *   Silent order post sandbox https://testsecureacceptance.cybersource.com/silent/pay   (Checkout API, not used by this driver)
 *                     live    https://secureacceptance.cybersource.com/silent/pay
 *     https://developer.cybersource.com/docs/cybs/en-us/sa/developer/all/sa-checkout/secure-acceptance/sa-payment-txns/sa-endpoints-txn-types.html
 *   REST API          sandbox https://apitest.cybersource.com
 *                     live    https://api.cybersource.com
 *     Transaction Search  POST /tss/v2/searches
 *       https://developer.cybersource.com/docs/cybs/en-us/txn-search/developer/all/rest/txn-search/txn-search-intro/txn-search-request.html
 *     Void a Payment      POST /pts/v2/payments/{id}/voids
 *       https://github.com/CyberSource/cybersource-rest-client-php/blob/master/docs/Model/PtsV2PaymentsVoidsPost201Response.md
 *     Refund a Payment    POST /pts/v2/payments/{id}/refunds
 *       https://github.com/CyberSource/cybersource-rest-client-php/blob/master/lib/Api/RefundApi.php
 *     HTTP Signature auth (deprecating March 2027)
 *       https://developer.cybersource.com/docs/cybs/en-us/platform/developer/all/rest/rest-getting-started/restgs-http-message-intro/restgs-http-message-conf-intro.html
 *     JWT (shared secret) auth — the documented replacement
 *       https://developer.cybersource.com/docs/cybs/en-us/platform/developer/all/rest/rest-getting-started/restgs-jwt-shared-secret-intro/restgs-jwt-con-shared-secret-intro.html
 *
 * Field reference, signature and reason codes
 *   https://developer.cybersource.com/docs/cybs/en-us/sa/developer/all/sa-hosted/secure-acceptance/sa-wm-api-fields.html
 *   https://developer.cybersource.com/docs/cybs/en-us/sa/developer/all/sa-hosted/secure-acceptance/sa-samples-scripting-languages.html (php.zip → security.php)
 *   https://developer.cybersource.com/docs/cybs/en-us/sa/developer/all/sa-hosted/secure-acceptance/sa-reason-codes.html
 *   https://developer.cybersource.com/docs/cybs/en-us/sa/developer/all/sa-hosted/secure-acceptance/sa-notification-types.html
 *
 * Spec: requirement.md §6.9
 */
class CybersourceDriver extends AbstractDriver implements SupportsRefund, SupportsVoid, SupportsWebhook
{
    public const TSS_SEARCH_PATH = '/tss/v2/searches';

    public const REFUND_PATH = '/pts/v2/payments/%s/refunds';

    public const VOID_PATH = '/pts/v2/payments/%s/voids';

    public const REVERSAL_PATH = '/pts/v2/payments/%s/reversals';

    /** card_type codes from the Secure Acceptance field reference. */
    public const CARD_TYPES = [
        '001' => 'Visa',
        '002' => 'Mastercard',
        '003' => 'American Express',
        '004' => 'Discover',
        '005' => 'Diners Club',
        '006' => 'Carte Blanche',
        '007' => 'JCB',
        '014' => 'EnRoute',
        '021' => 'JAL',
        '024' => 'Maestro UK Domestic',
        '031' => 'Delta',
        '033' => 'Visa Electron',
        '034' => 'Dankort',
        '036' => 'Carte Bancaire',
        '037' => 'Carta Si',
        '042' => 'Maestro International',
        '043' => 'GE Money UK card',
        '050' => 'Hipercard',
        '054' => 'Elo',
        '062' => 'China UnionPay',
    ];

    private ?CybersourceSigner $signer = null;

    public function name(): Provider
    {
        return Provider::Cybersource;
    }

    public function requiredConfig(): array
    {
        return ['access_key', 'profile_id', 'secret_key'];
    }

    protected function capabilities(): array
    {
        $caps = [Capability::Webhook];
        if ($this->hasRestCredentials()) {
            $caps[] = Capability::Refund;
            $caps[] = Capability::PartialRefund;
            $caps[] = Capability::Void;
        }

        return $caps;
    }

    protected function endpointMap(): array
    {
        return [
            'sandbox' => [
                'pay' => 'https://testsecureacceptance.cybersource.com/pay',
                'silent_pay' => 'https://testsecureacceptance.cybersource.com/silent/pay',
                'api' => 'https://apitest.cybersource.com',
            ],
            'live' => [
                'pay' => 'https://secureacceptance.cybersource.com/pay',
                'silent_pay' => 'https://secureacceptance.cybersource.com/silent/pay',
                'api' => 'https://api.cybersource.com',
            ],
        ];
    }

    /** Bank label from config, e.g. "NIC Asia Bank". */
    public function acquirer(): ?string
    {
        return $this->cfg('acquirer');
    }

    protected function signer(): CybersourceSigner
    {
        return $this->signer ??= new CybersourceSigner((string) $this->cfg('secret_key'));
    }

    // ---------------------------------------------------------------- initiate

    public function initiate(PaymentRequest $request): PaymentRedirect
    {
        $uuid = $this->transactionUuid($request);

        $fields = [
            'access_key' => (string) $this->cfg('access_key'),
            'profile_id' => (string) $this->cfg('profile_id'),
            'transaction_uuid' => $uuid,
            'signed_field_names' => '',
            'unsigned_field_names' => '',
            'signed_date_time' => $this->signedDateTime(),
            // The field reference documents `en-us`; the Business Center profile decides which locales exist.
            'locale' => (string) $this->cfg('locale', 'en-us'),
            'transaction_type' => 'sale',
            'reference_number' => $request->reference,
            'amount' => $request->totalAmount()->toDecimalString(),
            'currency' => $request->totalAmount()->currency,
        ];

        $fields += $this->billTo($request);

        $fields['override_custom_receipt_page'] = $this->successUrl($request->successUrl);
        $fields['override_custom_cancel_page'] = $this->failureUrl($request->failureUrl);

        // Merchant POST URL (server-to-server notification, signed like the receipt POST).
        $webhook = $this->webhookUrl();
        if ($webhook !== null) {
            $fields['override_backoffice_post_url'] = $webhook;
        }

        // Extra Secure Acceptance fields (e.g. payment_method, bill_to_address_postal_code).
        foreach ((array) ($request->meta['cybersource'] ?? []) as $k => $v) {
            if ($v !== null && $k !== 'signature') {
                $fields[(string) $k] = (string) $v;
            }
        }

        // Every field is signed ("All request fields should be signed to prevent data tampering"
        // except card_number / card_cvn / signature, which the hosted page collects itself).
        $fields['signed_field_names'] = implode(',', array_keys($fields));
        $fields['signature'] = $this->signer()->sign($fields);

        $this->log('info', 'initiate', ['reference' => $request->reference, 'transaction_uuid' => $uuid, 'amount' => $fields['amount']]);

        return PaymentRedirect::post(
            $this->endpoint('pay'),
            $fields,
            $request->reference,
            $uuid,
            null,
            ['transaction_uuid' => $uuid, 'acquirer' => $this->acquirer()],
        );
    }

    /**
     * Merchant POST URL. Defaults to the package webhook route; set config `webhook_url`
     * to override or `false` to omit the field and rely on the profile setting.
     */
    protected function webhookUrl(): ?string
    {
        $configured = $this->cfg('webhook_url');
        if ($configured === false) {
            return null;
        }
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return $this->packageCallbackUrl('webhook');
    }

    /**
     * transaction_uuid must be unique per attempt (ASCII, max 50 chars; a repeat with the same
     * access_key within 15 minutes is rejected with reason code 104). We derive it from the
     * merchant reference plus 8 random hex chars so it stays traceable; a caller may pin it
     * through meta['transaction_uuid'].
     */
    protected function transactionUuid(PaymentRequest $request): string
    {
        $uuid = $request->meta['transaction_uuid'] ?? ($request->reference.'-'.bin2hex(random_bytes(4)));

        return substr((string) $uuid, 0, 50);
    }

    /** Format "yyyy-MM-DDThh:mm:ssZ", UTC. */
    protected function signedDateTime(): string
    {
        return Carbon::now('UTC')->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * bill_to_* fields from the Customer DTO; only the parts we actually have. For a `sale`
     * Cybersource requires forename, surname, email, address_line1, city and country — anything
     * missing here must be collected on the hosted page (profile "Billing Information" settings).
     */
    protected function billTo(PaymentRequest $request): array
    {
        $c = $request->customer;
        if (! $c) {
            return [];
        }
        $fields = [];
        if ($c->name) {
            $parts = preg_split('/\s+/', trim($c->name), 2) ?: [];
            $fields['bill_to_forename'] = $parts[0] ?? '';
            $fields['bill_to_surname'] = $parts[1] ?? ($parts[0] ?? '');
        }
        if ($c->email) {
            $fields['bill_to_email'] = $c->email;
        }
        if ($c->phone) {
            $fields['bill_to_phone'] = $c->phone;
        }
        if ($c->address) {
            $fields['bill_to_address_line1'] = $c->address;
        }
        if ($c->city) {
            $fields['bill_to_address_city'] = $c->city;
        }
        if ($c->country) {
            $fields['bill_to_address_country'] = $c->country;
        }

        return $fields;
    }

    // ---------------------------------------------------------------- callback

    public function referenceFromCallback(array $payload): ?string
    {
        $ref = $payload['req_reference_number'] ?? $payload['reference_number'] ?? null;

        return $ref !== null && $ref !== '' ? (string) $ref : null;
    }

    /**
     * The return POST is HMAC-signed by Cybersource with the shared secret, so once the
     * signature checks out the result is as trustworthy as an API lookup and is marked verified.
     */
    public function handleCallback(array $payload): PaymentResult
    {
        if (! $this->signer()->verify($payload)) {
            $this->log('warning', 'Callback signature mismatch', ['reference' => $this->referenceFromCallback($payload)]);
            throw InvalidSignatureException::for($this->name()->value);
        }

        return $this->fromCallback($payload, 'callback');
    }

    // ---------------------------------------------------------------- webhook (Merchant POST URL)

    /**
     * The Merchant POST URL notification carries the same fields and signature as the receipt
     * POST (plus card_type_name, which is withheld from the browser POST).
     */
    public function verifyWebhookSignature(Request $request): bool
    {
        return $this->signer()->verify($request->all());
    }

    public function handleWebhook(Request $request): PaymentResult
    {
        $payload = $request->all();
        if (! $this->signer()->verify($payload)) {
            $this->log('warning', 'Webhook signature mismatch', ['reference' => $this->referenceFromCallback($payload)]);
            throw InvalidSignatureException::for($this->name()->value);
        }

        return $this->fromCallback($payload, 'webhook');
    }

    protected function fromCallback(array $payload, string $source = 'callback'): PaymentResult
    {
        $decision = strtoupper((string) ($payload['decision'] ?? ''));
        $status = $this->mapDecision($decision);
        $reference = $this->referenceFromCallback($payload) ?? '';
        $reasonCode = isset($payload['reason_code']) ? (string) $payload['reason_code'] : null;

        $amount = null;
        foreach (['auth_amount', 'req_amount'] as $key) {
            if (isset($payload[$key]) && is_numeric($payload[$key])) {
                $amount = Money::rupees($payload[$key], (string) ($payload['req_currency'] ?? 'NPR'));
                break;
            }
        }

        $paidAt = null;
        if ($status === PaymentStatus::Completed) {
            $paidAt = $this->parseTime($payload['auth_time'] ?? $payload['signed_date_time'] ?? null);
        }

        $cardType = isset($payload['req_card_type']) ? (string) $payload['req_card_type'] : null;

        return $this->result(
            $status,
            $reference,
            isset($payload['transaction_id']) ? (string) $payload['transaction_id'] : null,
            $amount,
            $payload + ['acquirer' => $this->acquirer()],
            true,
            $payload['message'] ?? $this->reasonMessage($reasonCode),
            null,
            $paidAt,
            [
                'acquirer' => $this->acquirer(),
                'decision' => $decision,
                'reason_code' => $reasonCode,
                'transaction_uuid' => $payload['req_transaction_uuid'] ?? null,
                'card_type' => $cardType,
                'card_type_name' => $payload['card_type_name'] ?? ($cardType !== null ? (self::CARD_TYPES[$cardType] ?? null) : null),
                'card_number' => $payload['req_card_number'] ?? null,
                'auth_code' => $payload['auth_code'] ?? null,
                'source' => $source,
            ],
        );
    }

    /**
     * decision values per the field reference: ACCEPT, DECLINE, REVIEW, ERROR, CANCEL.
     * REVIEW = "Authorization was declined; however, a capture might still be possible"
     * (reason codes 200/201/230/520) — treated as pending until the order is settled or rejected.
     */
    protected function mapDecision(string $decision): PaymentStatus
    {
        return match ($decision) {
            'ACCEPT' => PaymentStatus::Completed,
            'REVIEW' => PaymentStatus::Pending,
            'DECLINE', 'ERROR' => PaymentStatus::Failed,
            'CANCEL' => PaymentStatus::Cancelled,
            default => PaymentStatus::Ambiguous,
        };
    }

    /** Secure Acceptance reason codes (sa-reason-codes.html). 480 is a Decision Manager code from the SO API. */
    protected function reasonMessage(?string $code): ?string
    {
        return match ($code) {
            null => null,
            '100' => 'Successful transaction.',
            '101' => 'Request is missing one or more required fields.',
            '102' => 'One or more fields in the request contain invalid data.',
            '104' => 'Duplicate transaction: access_key and transaction_uuid match a request sent in the past 15 minutes.',
            '110' => 'Only a partial amount was approved.',
            '150' => 'General system failure.',
            '151' => 'Request received but a server timeout occurred.',
            '152' => 'Request received but a service timeout occurred.',
            '200' => 'Authorized by the issuing bank but declined by Cybersource because it did not pass the AVS check.',
            '201' => 'Issuing bank has questions about the request; call the processor for a verbal authorization.',
            '202' => 'Expired card, or the expiration date does not match the issuer records.',
            '203' => 'General decline of the card; no other information provided by the issuing bank.',
            '204' => 'Insufficient funds.',
            '205' => 'Stolen or lost card.',
            '207' => 'Issuing bank unavailable.',
            '208' => 'Inactive card or card not authorized for card-not-present transactions.',
            '210' => 'The card has reached its credit limit.',
            '211' => 'Invalid CVN.',
            '221' => 'The customer matched an entry on the processor negative file.',
            '222' => 'Account frozen.',
            '230' => 'Authorized by the issuing bank but declined by Cybersource because it did not pass the CVN check.',
            '231' => 'Invalid account number.',
            '232' => 'The card type is not accepted by the payment processor.',
            '233' => 'General decline by the processor.',
            '234' => 'A problem exists with your Cybersource merchant configuration.',
            '236' => 'Processor failure.',
            '240' => 'The card type sent is invalid or does not correlate with the card number.',
            '475' => 'The cardholder is enrolled for payer authentication (3-D Secure challenge required).',
            '476' => 'Payer authentication could not be completed.',
            '478' => 'Strong customer authentication (SCA) is required.',
            '480' => 'Order marked for review by Decision Manager.',
            '481' => 'Transaction declined based on the payment settings for the profile.',
            '520' => 'Authorized by the issuing bank but declined based on your Decision Manager settings.',
            default => "Cybersource reason code {$code}.",
        };
    }

    // ---------------------------------------------------------------- verify

    /**
     * Order of truth:
     *   1. $context['callback'] (or ['webhook']) whose Cybersource signature verifies → trusted signed result.
     *   2. REST Transaction Search when merchant_id + rest_key_id + rest_shared_secret are set.
     *   3. Otherwise there is nothing authoritative to consult → GatewayException.
     */
    public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult
    {
        $callback = $context['callback'] ?? $context['webhook'] ?? null;

        if (is_array($callback) && $this->signer()->verify($callback)) {
            $result = $this->fromCallback($callback, isset($context['callback']) ? 'callback' : 'webhook');
            if ($result->status === PaymentStatus::Completed) {
                $this->assertAmount($expectedAmount, $result->amount, $reference);
            }

            return $result->with(['reference' => $result->reference !== '' ? $result->reference : $reference, 'verified' => true]);
        }

        if ($this->hasRestCredentials()) {
            $result = $this->searchTransaction($reference);
            if ($result->status === PaymentStatus::Completed) {
                $this->assertAmount($expectedAmount, $result->amount, $reference);
            }

            return $result;
        }

        if (is_array($callback)) {
            $this->log('warning', 'verify(): callback payload failed signature check and no REST credentials configured', ['reference' => $reference]);
            throw InvalidSignatureException::for($this->name()->value);
        }

        throw new GatewayException('Cybersource verify requires the signed callback payload or REST API credentials');
    }

    public function hasRestCredentials(): bool
    {
        foreach (['merchant_id', 'rest_key_id', 'rest_shared_secret'] as $key) {
            if (empty($this->config[$key])) {
                return false;
            }
        }

        return true;
    }

    public function lookupTransaction(string $reference): PaymentResult
    {
        if (! $this->hasRestCredentials()) {
            throw new GatewayException('Cybersource transaction lookup requires merchant_id, rest_key_id and rest_shared_secret');
        }

        return $this->searchTransaction($reference);
    }

    /**
     * POST /pts/v2/payments/{id}/voids: cancels a sale that has not been sent to the processor yet, usually the
     * same day. Documented statuses are VOIDED, CANCELLED and FAILED; anything else leaves the outcome unknown.
     */
    public function void(RefundRequest $request): RefundResult
    {
        if (! $this->hasRestCredentials()) {
            throw new GatewayException('Cybersource void requires merchant_id, rest_key_id and rest_shared_secret');
        }
        $paymentId = $request->providerReference ?? $this->searchTransaction($request->reference)->providerReference
            ?? throw new GatewayException('Cybersource void: no transaction ID found for reference '.$request->reference);
        $body = json_encode(['clientReferenceInformation' => ['code' => substr($request->reference, 0, 50)]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $data = $this->restPost(sprintf(self::VOID_PATH, rawurlencode($paymentId)), $body, 'void');

        $status = strtoupper((string) ($data['status'] ?? ''));
        $this->log($status === 'VOIDED' ? 'info' : 'warning', 'void', ['reference' => $request->reference, 'payment_id' => $paymentId, 'status' => $status]);
        $success = match ($status) {
            'VOIDED', 'CANCELLED' => true,
            'FAILED' => false,
            default => $this->unknownOutcome('void', $status, $data),
        };

        return new RefundResult(
            $success,
            $this->name(),
            $request->reference,
            isset($data['id']) ? (string) $data['id'] : null,
            null,
            $success ? 'Payment voided.' : ($data['errorInformation']['message'] ?? 'The payment could not be voided; refund it instead.'),
            $data,
        );
    }

    /**
     * POST /pts/v2/payments/{id}/reversals: releases an authorization that was never captured. Checkout uses
     * `sale`, which captures at once, so this is only for authorizations your bank created another way.
     */
    public function reverseAuthorization(string $reference, ?string $paymentId = null, ?Money $amount = null): PaymentResult
    {
        if (! $this->hasRestCredentials()) {
            throw new GatewayException('Cybersource authorization reversal requires merchant_id, rest_key_id and rest_shared_secret');
        }
        if ($paymentId === null || $amount === null) {
            $original = $this->searchTransaction($reference);
            $paymentId ??= $original->providerReference;
            $amount ??= $original->amount;
        }
        if ($paymentId === null || $amount === null) {
            throw new GatewayException('Cybersource authorization reversal: no transaction found for reference '.$reference);
        }
        $body = json_encode([
            'clientReferenceInformation' => ['code' => substr($reference, 0, 50)],
            'reversalInformation' => ['amountDetails' => ['totalAmount' => $amount->toDecimalString(), 'currency' => $amount->currency]],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $data = $this->restPost(sprintf(self::REVERSAL_PATH, rawurlencode($paymentId)), $body, 'authorization reversal');
        $status = strtoupper((string) ($data['status'] ?? ''));

        return $this->result(
            $status === 'REVERSED' ? PaymentStatus::Cancelled : PaymentStatus::Ambiguous,
            $reference,
            isset($data['id']) ? (string) $data['id'] : $paymentId,
            $amount,
            $data,
            $status === 'REVERSED',
            $status,
        );
    }

    /** Transaction Search (TSS v2) by clientReferenceInformation.code. */
    protected function searchTransaction(string $reference): PaymentResult
    {
        $body = json_encode([
            'save' => false,
            'name' => 'epay-verify',
            'timezone' => 'UTC',
            'query' => 'clientReferenceInformation.code:'.$reference,
            'offset' => 0,
            'limit' => 20,
            'sort' => 'submitTimeUtc:desc',
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $data = $this->restPost(self::TSS_SEARCH_PATH, $body, 'transaction search', retry: true);

        $summaries = $data['_embedded']['transactionSummaries'] ?? [];
        if (! is_array($summaries) || $summaries === []) {
            return $this->result(PaymentStatus::NotFound, $reference, null, null, $data, true, 'No Cybersource transaction found for this reference.', null, null, ['acquirer' => $this->acquirer(), 'source' => 'rest']);
        }

        return $this->fromSummary($reference, $summaries, $data);
    }

    /**
     * Fold the summaries for one reference into a status. A Secure Acceptance "sale" is a
     * single auth+capture summary (ics_auth + ics_bill); later summaries (ics_void /
     * ics_auth_reversal / ics_credit) override it. rCode: 1 success, 0 declined, -1 error.
     */
    protected function fromSummary(string $reference, array $summaries, array $raw): PaymentResult
    {
        $primary = null;
        $voids = [];

        foreach ($summaries as $summary) {
            $apps = array_map(fn ($a) => strtolower((string) ($a['name'] ?? '')), $summary['applicationInformation']['applications'] ?? []);
            $ok = ((string) ($summary['applicationInformation']['rCode'] ?? '')) === '1'
                || ((string) ($summary['applicationInformation']['reasonCode'] ?? '')) === '100';

            // Newest first: a void followed by an older refund cancelled that refund, not the payment.
            if ($ok && in_array('ics_credit', $apps, true)) {
                if (array_pop($voids) !== null) {
                    continue;
                }

                return $this->summaryResult($reference, $summary, PaymentStatus::Refunded, $raw);
            }
            if ($ok && in_array('ics_void', $apps, true)) {
                $voids[] = $summary;

                continue;
            }
            if ($ok && array_intersect($apps, ['ics_auth_reversal', 'ics_auto_auth_reversal'])) {
                return $this->summaryResult($reference, $summary, PaymentStatus::Cancelled, $raw);
            }
            if ($primary === null && ($apps === [] || array_intersect($apps, ['ics_auth', 'ics_bill', 'ics_sale', 'ics_pa_enroll', 'ics_pa_validate']))) {
                $primary = $summary;
            }
        }

        if ($voids !== []) {
            $result = $this->summaryResult($reference, $voids[0], PaymentStatus::Cancelled, $raw);

            return $result->with(['meta' => ['voided' => true] + $result->meta]);
        }

        $primary ??= $summaries[0];
        $info = $primary['applicationInformation'] ?? [];
        $reasonCode = (string) ($info['reasonCode'] ?? '');
        $rCode = (string) ($info['rCode'] ?? '');
        $rFlag = strtoupper((string) ($info['rFlag'] ?? ''));

        $status = match (true) {
            $reasonCode === '100', $rCode === '1', $rFlag === 'SOK' => PaymentStatus::Completed,
            in_array($reasonCode, ['475', '480'], true), in_array($rFlag, ['DREVIEW', 'DAUTHENTICATE'], true) => PaymentStatus::Pending,
            $reasonCode === '' && $rCode === '' && $rFlag === '' => PaymentStatus::Ambiguous,
            default => PaymentStatus::Failed,
        };

        return $this->summaryResult($reference, $primary, $status, $raw);
    }

    protected function summaryResult(string $reference, array $summary, PaymentStatus $status, array $raw): PaymentResult
    {
        $amountDetails = $summary['orderInformation']['amountDetails'] ?? [];
        $amount = isset($amountDetails['totalAmount']) && is_numeric($amountDetails['totalAmount'])
            ? Money::rupees($amountDetails['totalAmount'], (string) ($amountDetails['currency'] ?? 'NPR'))
            : null;
        $info = $summary['applicationInformation'] ?? [];
        $reasonCode = isset($info['reasonCode']) ? (string) $info['reasonCode'] : null;

        // rMessage lives on the individual applications, not on the summary-level block.
        $message = $info['rMessage'] ?? null;
        foreach ($info['applications'] ?? [] as $app) {
            if ($message === null && isset($app['rMessage'])) {
                $message = (string) $app['rMessage'];
            }
        }

        $cardType = $summary['paymentInformation']['card']['type'] ?? null;

        return $this->result(
            $status,
            $reference,
            isset($summary['id']) ? (string) $summary['id'] : null,
            $amount,
            $raw + ['acquirer' => $this->acquirer()],
            true,
            $message ?? $this->reasonMessage($reasonCode),
            null,
            $status === PaymentStatus::Completed ? $this->parseTime($summary['submitTimeUtc'] ?? null) : null,
            [
                'acquirer' => $this->acquirer(),
                'reason_code' => $reasonCode,
                'r_code' => $info['rCode'] ?? null,
                'r_flag' => $info['rFlag'] ?? null,
                'card_type' => $cardType,
                'card_type_name' => $cardType !== null ? (self::CARD_TYPES[(string) $cardType] ?? null) : null,
                'card_suffix' => $summary['paymentInformation']['card']['suffix'] ?? null,
                'auth_code' => $summary['processorInformation']['approvalCode'] ?? null,
                'source' => 'rest',
            ],
        );
    }

    // ---------------------------------------------------------------- refund (REST)

    /**
     * POST /pts/v2/payments/{id}/refunds — valid for payments where authorization and capture
     * were requested together, which is exactly what a Secure Acceptance `sale` is. {id} is the
     * `transaction_id` from the signed reply (PaymentResult::$providerReference). Response
     * `status` is PENDING (accepted, settles in the next batch), DECLINED or INVALID_REQUEST.
     */
    public function refund(RefundRequest $request): RefundResult
    {
        if (! $this->hasRestCredentials()) {
            throw new GatewayException('Cybersource refunds require merchant_id, rest_key_id and rest_shared_secret');
        }

        $paymentId = $request->providerReference;
        $amount = $request->amount;

        if ($paymentId === null || $amount === null) {
            $original = $this->searchTransaction($request->reference);
            if ($original->status !== PaymentStatus::Completed || $original->providerReference === null) {
                throw new GatewayException('Cybersource refund: no completed payment found for reference '.$request->reference);
            }
            $paymentId ??= $original->providerReference;
            $amount ??= $original->amount;
        }

        if ($amount === null) {
            throw new GatewayException('Cybersource refund: amount unknown; pass RefundRequest::$amount');
        }

        $body = json_encode([
            'clientReferenceInformation' => ['code' => substr($request->meta['refund_reference'] ?? $request->reference, 0, 59)],
            'orderInformation' => ['amountDetails' => ['totalAmount' => $amount->toDecimalString(), 'currency' => $amount->currency]],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $data = $this->restPost(sprintf(self::REFUND_PATH, rawurlencode($paymentId)), $body, 'refund');

        $status = strtoupper((string) ($data['status'] ?? ''));
        $success = match ($status) {
            'PENDING' => true,
            'DECLINED', 'INVALID_REQUEST' => false,
            default => $this->unknownOutcome('refund', $status, $data),
        };
        $refunded = $data['refundAmountDetails']['refundAmount'] ?? null;

        $this->log($success ? 'info' : 'warning', 'refund', ['reference' => $request->reference, 'payment_id' => $paymentId, 'status' => $status]);

        return new RefundResult(
            $success,
            $this->name(),
            $request->reference,
            isset($data['id']) ? (string) $data['id'] : null,
            is_numeric($refunded) ? Money::rupees($refunded, (string) ($data['refundAmountDetails']['currency'] ?? $amount->currency)) : $amount,
            $success ? 'Refund accepted (status PENDING).' : ($data['errorInformation']['message'] ?? $data['message'] ?? "Refund {$status}."),
            $data,
        );
    }

    /** Cybersource accepted the request but the answer is not a documented one, so the money may have moved. */
    private function unknownOutcome(string $operation, string $status, array $data): never
    {
        throw new GatewayException("Cybersource {$operation}: unexpected status [{$status}]", $status, $data, 200);
    }

    // ---------------------------------------------------------------- REST plumbing

    /** POST a JSON body with REST auth headers and return the decoded body; throws on HTTP error. */
    protected function restPost(string $path, string $body, string $context, bool $retry = false): array
    {
        $url = rtrim($this->endpoint('api'), '/').$path;

        $response = $this->http($retry)
            ->withHeaders($this->restHeaders('post', $path, $body))
            ->withBody($body, 'application/json')
            ->post($url);

        $data = $this->json($response, $context);

        if ($response->failed()) {
            $this->fail(
                "{$context} failed: ".($data['message'] ?? $data['errorInformation']['message'] ?? $data['reason'] ?? 'HTTP '.$response->status()),
                $data['reason'] ?? $data['errorInformation']['reason'] ?? (string) $response->status(),
                $data,
                $response->status(),
            );
        }

        return $data;
    }

    /**
     * REST auth headers. `rest_auth` = "jwt" (default) or "http_signature".
     * Both use the same Business Center shared-secret key pair (rest_key_id + base64 secret).
     */
    protected function restHeaders(string $method, string $path, string $body, ?string $date = null): array
    {
        $scheme = strtolower((string) $this->cfg('rest_auth', 'jwt'));

        return $scheme === 'jwt'
            ? $this->jwtHeaders($method, $path, $body)
            : $this->httpSignatureHeaders($method, $path, $body, $date);
    }

    /**
     * HTTP Signature (deprecating March 2027), HmacSHA256.
     *
     * Signing string, one line per header, in the order listed in the `headers` parameter:
     *   host: {host}
     *   date: {RFC 1123 date, GMT}
     *   request-target: {lowercase method} {path}
     *   digest: SHA-256={base64 sha256(body)}      (omitted for GET)
     *   v-c-merchant-id: {merchant_id}
     * HMAC key = base64_decode(rest_shared_secret); signature = base64(HMAC).
     */
    protected function httpSignatureHeaders(string $method, string $path, string $body, ?string $date = null): array
    {
        $host = (string) parse_url($this->endpoint('api'), PHP_URL_HOST);
        $merchantId = (string) $this->cfg('merchant_id');
        $date ??= gmdate('D, d M Y H:i:s \G\M\T');
        $digest = 'SHA-256='.base64_encode(hash('sha256', $body, true));
        $method = strtolower($method);

        $signed = ['host', 'date', 'request-target', 'digest', 'v-c-merchant-id'];
        if ($method === 'get') {
            $signed = ['host', 'date', 'request-target', 'v-c-merchant-id'];
        }

        $lines = [
            'host' => "host: {$host}",
            'date' => "date: {$date}",
            'request-target' => "request-target: {$method} {$path}",
            'digest' => "digest: {$digest}",
            'v-c-merchant-id' => "v-c-merchant-id: {$merchantId}",
        ];
        $signingString = implode("\n", array_map(fn ($h) => $lines[$h], $signed));

        $signature = base64_encode(hash_hmac('sha256', $signingString, $this->restSecret(), true));

        $headers = [
            'v-c-merchant-id' => $merchantId,
            'Date' => $date,
            'Host' => $host,
            'Signature' => sprintf(
                'keyid="%s", algorithm="HmacSHA256", headers="%s", signature="%s"',
                (string) $this->cfg('rest_key_id'),
                implode(' ', $signed),
                $signature,
            ),
        ];
        if ($method !== 'get') {
            $headers['Digest'] = $digest;
        }

        return $headers;
    }

    /**
     * JSON Web Token (shared secret, HS256) — "Authorization: Bearer <JWS>".
     * Header {alg, typ, kid}; claims {digest, digestAlgorithm, iat, exp (≤ iat+120s), iss, jti,
     * request-host, request-method, request-resource-path, v-c-jwt-version: 2, v-c-merchant-id}.
     * digest = base64(sha256(body)), omitted together with digestAlgorithm for empty bodies.
     */
    protected function jwtHeaders(string $method, string $path, string $body): array
    {
        $host = (string) parse_url($this->endpoint('api'), PHP_URL_HOST);
        $merchantId = (string) $this->cfg('merchant_id');
        $now = Carbon::now('UTC')->getTimestamp();

        $header = ['alg' => 'HS256', 'typ' => 'JWT', 'kid' => (string) $this->cfg('rest_key_id')];
        $claims = [];
        if ($body !== '') {
            $claims['digest'] = base64_encode(hash('sha256', $body, true));
            $claims['digestAlgorithm'] = 'SHA-256';
        }
        $claims += [
            'iat' => $now,
            'exp' => $now + 120,
            'iss' => $merchantId,
            'jti' => (string) Str::uuid(),
            'request-host' => $host,
            'request-method' => strtolower($method),
            'request-resource-path' => $path,
            'v-c-jwt-version' => '2',
            'v-c-merchant-id' => $merchantId,
        ];

        $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $segment = $b64(json_encode($header, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))
            .'.'.$b64(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $token = $segment.'.'.$b64(hash_hmac('sha256', $segment, $this->restSecret(), true));

        return [
            'Authorization' => 'Bearer '.$token,
            'Host' => $host,
            'v-c-merchant-id' => $merchantId,
        ];
    }

    /** The Business Center shared secret is base64; decode it to the raw HMAC key. */
    protected function restSecret(): string
    {
        $secret = base64_decode((string) $this->cfg('rest_shared_secret'), true);

        return $secret === false ? (string) $this->cfg('rest_shared_secret') : $secret;
    }

    // ---------------------------------------------------------------- helpers

    protected function parseTime(mixed $value): ?CarbonInterface
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        // auth_time is documented only as "Time of authorization in UTC" (String 20); live replies use
        // the compact 2026-01-01T120000Z form. signed_date_time / submitTimeUtc are ISO-8601.
        if (preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2})(\d{2})(\d{2})Z$/', $value, $m)) {
            $value = "{$m[1]}T{$m[2]}:{$m[3]}:{$m[4]}Z";
        }
        try {
            return Carbon::parse($value, 'UTC');
        } catch (Throwable) {
            return null;
        }
    }
}
