<?php

namespace Anil\EPay\Drivers\Bank;

use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRedirect;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\Exceptions\GatewayException;
use Illuminate\Support\Carbon;

/**
 * connectIPS (Nepal Clearing House Ltd) — bank-account payments.
 *
 * Official spec (NCHL developer portal, verified 2026-10):
 *   https://doc.connectips.com/docs_gw/connectIPS-Gateway/merchant-interface      (login form, fields, TOKEN)
 *   https://doc.connectips.com/docs_gw/connectIPS-Gateway/payment-validation      (validatetxn)
 *   https://doc.connectips.com/docs_gw/connectIPS-Gateway/txn_details             (gettxndetail)
 *   https://doc.connectips.com/docs_gw/connectIPS-Gateway/validateTxn-getTxnDetail (status list)
 *   https://doc.connectips.com/docs_gw/connectIPS-Gateway/exception               (401/403 handling)
 *
 * Endpoints — the official doc only gives paths under "https://{base_url}"; the hosts below are the
 * ones NCHL hands out with UAT credentials and are used by every public integration.
 *   UAT  login     https://uat.connectips.com/connectipswebgw/loginpage
 *   UAT  validate  https://uat.connectips.com/connectipswebws/api/creditor/validatetxn
 *   UAT  detail    https://uat.connectips.com/connectipswebws/api/creditor/gettxndetail
 *   Live login     https://login.connectips.com/connectipswebgw/loginpage          // ⚠ host not in public doc; confirm with your NCHL go-live mail
 *   Live validate  https://connectips.com/connectipswebws/api/creditor/validatetxn  // ⚠ host not in public doc
 *   Live detail    https://connectips.com/connectipswebws/api/creditor/gettxndetail // ⚠ host not in public doc
 * Use config `endpoint_override` if NCHL gives you different hosts.
 *
 * Flow
 *   initiate()        auto-submitting form POST (x-www-form-urlencoded) to the login page,
 *                     TOKEN = base64(SHA256withRSA("MERCHANTID=..,...,PARTICULARS=..,TOKEN=TOKEN"))
 *   handleCallback()  GET successURL?TXNID=... (no signature, no status) → Pending, unverified.
 *                     The failureURL (?TXNID=...) is hit when the user presses "Return".
 *   verify()          POST validatetxn, Basic APPID:password, JSON {merchantId, appId, referenceId, txnAmt, token}
 *                     token = SHA256withRSA("MERCHANTID=..,APPID=..,REFERENCEID=<TXNID>,TXNAMT=<paisa>")
 *                     → {status: SUCCESS|FAILED|ERROR, statusDesc, txnAmt, referenceId, merchantId, appId}
 *
 * Field limits (official): MERCHANTID 20 int, APPID 15, APPNAME 30, TXNID 20 (unique per app),
 * TXNDATE DD-MM-YYYY, TXNCRNCY 3, TXNAMT paisa integer, REFERENCEID 20, REMARKS 50, PARTICULARS 100, TOKEN 512.
 *
 * Status values (official): SUCCESS "TRANSACTION SUCCESSFUL"; FAILED "TRANSACTION UNSUCCESSFUL" (debit or
 * credit failed); ERROR "TRANSACTION NOT FOUND" (customer never transacted); ERROR "TRANSACTION INCOMPLETE"
 * (customer left before OTP). Both ERROR cases are not final → Ambiguous (recheck).
 *
 * Quirks
 *   - TXNAMT is in paisa (integer), not rupees. The response echoes it as a string in `txnAmt`.
 *   - The success/failure URLs are registered once with NCHL per app; nothing in the form changes them.
 *   - validatetxn REQUIRES the amount: it cannot look a transaction up by id alone.
 *     verify() takes it from $expectedAmount, then $context['amount'] (paisa), then
 *     $context['callback']['TXNAMT']; otherwise it throws GatewayException.
 *   - A TXNID that was already submitted in the same session is rejected with HTTP 403; use a fresh
 *     reference per attempt. HTTP 401 on validatetxn means wrong Basic-auth credentials.
 *
 * Spec: requirement.md §6.6
 */
class ConnectIpsDriver extends AbstractNchlDriver
{
    public const TXNID_MAX = 20;

    public const REFERENCE_MAX = 20;

    public const REMARKS_MAX = 50;

    public const PARTICULARS_MAX = 100;

    public function name(): Provider
    {
        return Provider::ConnectIps;
    }

    protected function endpointMap(): array
    {
        return [
            'sandbox' => [
                'login' => 'https://uat.connectips.com/connectipswebgw/loginpage',
                'validate' => 'https://uat.connectips.com/connectipswebws/api/creditor/validatetxn',
                'detail' => 'https://uat.connectips.com/connectipswebws/api/creditor/gettxndetail',
            ],
            'live' => [
                'login' => 'https://login.connectips.com/connectipswebgw/loginpage',
                'validate' => 'https://connectips.com/connectipswebws/api/creditor/validatetxn',
                'detail' => 'https://connectips.com/connectipswebws/api/creditor/gettxndetail',
            ],
        ];
    }

    // ---------------------------------------------------------------- initiate

    public function initiate(PaymentRequest $request): PaymentRedirect
    {
        $txnId = self::assertMaxLength($request->reference, self::TXNID_MAX, 'connectIPS TXNID (reference)');
        $referenceId = self::assertMaxLength((string) ($request->meta['reference_id'] ?? $request->reference), self::REFERENCE_MAX, 'connectIPS REFERENCEID');

        $fields = [
            'MERCHANTID' => (string) $this->cfg('merchant_id'),
            'APPID' => (string) $this->cfg('app_id'),
            'APPNAME' => (string) $this->cfg('app_name'),
            'TXNID' => $txnId,
            'TXNDATE' => Carbon::now()->format('d-m-Y'),
            'TXNCRNCY' => 'NPR',
            'TXNAMT' => (string) $request->totalAmount()->paisa,
            'REFERENCEID' => $referenceId,
            'REMARKS' => self::limit((string) ($request->meta['remarks'] ?? $request->description), self::REMARKS_MAX),
            'PARTICULARS' => self::limit((string) ($request->meta['particulars'] ?? $request->description), self::PARTICULARS_MAX),
        ];
        $fields['TOKEN'] = $this->sign($fields + ['TOKEN' => 'TOKEN']);

        $this->log('info', 'initiate', ['reference' => $request->reference, 'amount' => $fields['TXNAMT']]);

        return PaymentRedirect::post($this->endpoint('login'), $fields, $request->reference);
    }

    /** The exact string connectIPS expects under the initiate TOKEN. */
    public static function initiateMessage(array $fields): string
    {
        $keys = ['MERCHANTID', 'APPID', 'APPNAME', 'TXNID', 'TXNDATE', 'TXNCRNCY', 'TXNAMT', 'REFERENCEID', 'REMARKS', 'PARTICULARS'];
        $pairs = [];
        foreach ($keys as $k) {
            $pairs[$k] = (string) ($fields[$k] ?? '');
        }
        $pairs['TOKEN'] = 'TOKEN';

        return self::canonical($pairs);
    }

    // ---------------------------------------------------------------- callback

    public function referenceFromCallback(array $payload): ?string
    {
        $ref = $payload['TXNID'] ?? $payload['txnId'] ?? $payload['txnid'] ?? null;

        return $ref !== null && $ref !== '' ? (string) $ref : null;
    }

    /**
     * connectIPS returns the user with only TXNID on the query string. There is no
     * signature and no status, so the result is always provisional.
     */
    public function handleCallback(array $payload): PaymentResult
    {
        $reference = $this->referenceFromCallback($payload);
        if ($reference === null) {
            return $this->result(PaymentStatus::Failed, '', null, null, $payload, false, 'Callback did not include TXNID.');
        }

        return $this->result(PaymentStatus::Pending, $reference, null, null, $payload, false, 'Awaiting server-side validation.');
    }

    // ---------------------------------------------------------------- verify

    public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult
    {
        $txnAmt = $this->resolveAmount($expectedAmount, $context, $reference);
        $body = $this->validationBody($reference, $txnAmt);

        $response = $this->authed()->asJson()->post($this->endpoint('validate'), $body);
        $data = $this->json($response, 'validatetxn');

        if ($response->failed() && ! isset($data['status'])) {
            $this->fail("validatetxn returned HTTP {$response->status()}", (string) ($data['errorCode'] ?? ''), $data, $response->status());
        }

        $native = strtoupper((string) ($data['status'] ?? ''));
        $status = match ($native) {
            'SUCCESS' => PaymentStatus::Completed,
            'FAILED' => PaymentStatus::Failed,
            default => PaymentStatus::Ambiguous,   // ERROR or unknown — retry later
        };

        // Official response field is `txnAmt` (paisa, returned as a string such as "500" or "1000.00").
        $actual = self::paisaFrom($data['txnAmt'] ?? $data['txnAmount'] ?? null) ?? $txnAmt;

        if ($status === PaymentStatus::Completed) {
            $this->assertAmount($expectedAmount, $actual, $reference);
        }

        return $this->result(
            status: $status,
            reference: $reference,
            providerReference: isset($data['referenceId']) ? (string) $data['referenceId'] : null,
            amount: $status === PaymentStatus::Completed ? $actual : null,
            raw: $data,
            verified: true,
            message: $data['statusDesc'] ?? ($native ?: 'No status in response'),
            paidAt: $status === PaymentStatus::Completed ? Carbon::now() : null,
        );
    }

    /**
     * Raw transaction detail from gettxndetail. Same auth, same body as validatetxn.
     * Returns the decoded response; useful for support tooling and reconciliation.
     */
    public function transactionDetail(string $reference, Money|int $amount): array
    {
        $money = $amount instanceof Money ? $amount : Money::paisa($amount);
        $response = $this->authed()->asJson()->post($this->endpoint('detail'), $this->validationBody($reference, $money));

        return $this->json($response, 'gettxndetail');
    }

    /** Body shared by validatetxn and gettxndetail (official sample sends merchantId as a JSON integer). */
    protected function validationBody(string $reference, Money $amount): array
    {
        $merchantId = (string) $this->cfg('merchant_id');
        $appId = (string) $this->cfg('app_id');

        return [
            'merchantId' => ctype_digit($merchantId) ? (int) $merchantId : $merchantId,
            'appId' => $appId,
            'referenceId' => $reference,
            'txnAmt' => $amount->paisa,
            'token' => $this->sign([
                'MERCHANTID' => $merchantId,
                'APPID' => $appId,
                'REFERENCEID' => $reference,
                'TXNAMT' => (string) $amount->paisa,
            ]),
        ];
    }

    /** The exact string connectIPS expects under the validatetxn token. */
    public static function validationMessage(string $merchantId, string $appId, string $reference, int $paisa): string
    {
        return self::canonical([
            'MERCHANTID' => $merchantId,
            'APPID' => $appId,
            'REFERENCEID' => $reference,
            'TXNAMT' => (string) $paisa,
        ]);
    }

    /** "500", "1000.00" or 500 → Money in paisa. */
    protected static function paisaFrom(mixed $raw): ?Money
    {
        return is_numeric($raw) ? Money::paisa((int) round((float) $raw)) : null;
    }

    protected function resolveAmount(?Money $expected, array $context, string $reference): Money
    {
        if ($expected !== null) {
            return $expected;
        }
        if (isset($context['amount'])) {
            return $context['amount'] instanceof Money ? $context['amount'] : Money::paisa((int) $context['amount']);
        }
        if (isset($context['callback']['TXNAMT']) && is_numeric($context['callback']['TXNAMT'])) {
            return Money::paisa((int) $context['callback']['TXNAMT']);
        }

        throw new GatewayException(sprintf(
            'connectIPS: cannot validate [%s] without the transaction amount. validatetxn requires txnAmt; pass $expectedAmount or $context[\'amount\'] (paisa).',
            $reference,
        ));
    }
}
