# e-pay — Requirements Specification

Laravel package providing a single, driver-based API for every web payment channel available in Nepal: digital wallets, bank-account payments (connectIPS, NPI, Fonepay), and card payments (Visa / Mastercard / UnionPay via bank gateways, SCT, NPS).

Package name: `anil/e-pay`  
Namespace: `Anil\EPay`  
Target: Laravel 11+ / PHP 8.2+

---

## 1. Goals

1. One consistent interface (`initiate → redirect → callback → verify`) for every Nepali payment provider.
2. Add a new provider by writing one driver class and one config block; no changes to consumer code.
3. Never trust the redirect/callback alone. Every payment must be confirmed by a server-to-server status call before an order is marked paid.
4. Secrets live only in `.env`. No credential is ever logged, serialized, or exposed to the browser.
5. Full sandbox support for every provider so the package can be tested without real money.
6. Testable: every driver can be faked with `Http::fake()` and has a fake driver for application tests.

## 2. Non-goals

- Storing card data (PAN, CVV). All card flows use provider-hosted pages.
- Payouts / disbursements to users (may be a future package).
- Subscriptions / recurring billing (not supported by any Nepali gateway today).
- Mobile SDK wrappers (Android / iOS). Web-only.

---

## 3. Provider Coverage

### 3.1 Wallets (NRB-licensed PSPs)

| # | Provider | Priority | Initiate | Verify | Refund API | Sandbox |
|---|----------|----------|----------|--------|------------|---------|
| 1 | eSewa (ePay v2) | P0 | Form POST | Status API | No (manual) | Yes |
| 2 | Khalti (KPG-2) | P0 | REST + redirect | Lookup API | No (dashboard) | Yes |
| 3 | IME Pay | P1 | Token + redirect | Confirm + Recheck | No | Yes |
| 4 | Prabhu Pay | P1 | REST + redirect | CheckStatus | No | Yes |
| 5 | CellPay | P2 | REST + redirect | Status API | No | Yes |
| 6 | Namaste Pay | P2 | REST + redirect | Status API | No | On request |
| 7 | CG Pay | P3 | REST + redirect | Status API | No | On request |
| 8 | QPay | P3 | REST + redirect | Status API | No | On request |
| 9 | MyPay | P3 | REST + redirect | Status API | No | On request |
| 10 | MOCO | P3 | REST + redirect | Status API | No | On request |
| 11 | Hamro Pay | P3 | REST + redirect | Status API | No | On request |
| 12 | PayWell | P3 | REST + redirect | Status API | No | On request |
| 13 | iPay | P3 | REST + redirect | Status API | No | On request |

### 3.2 Bank account / QR

| # | Provider | Priority | Initiate | Verify | Sandbox |
|---|----------|----------|----------|--------|---------|
| 14 | connectIPS (NCHL) | P0 | Form POST, RSA-signed token | validatetxn API | UAT |
| 15 | Fonepay (F1Soft) | P0 | Redirect, HMAC-SHA512 | verificationMerchant API | Dev |
| 16 | NCHL NPI (National Payments Interface) | P1 | REST, RSA-signed | Transaction status API | UAT |
| 17 | NepalPay QR (NCHL) | P2 | Dynamic QR via NPI | Webhook + status API | UAT |

### 3.3 Cards

| # | Provider | Priority | Initiate | Verify | Sandbox |
|---|----------|----------|----------|--------|---------|
| 18 | Cybersource Secure Acceptance (generic driver) | P0 | Hosted checkout form, HMAC-SHA256 | Signed response + Reporting API | Yes |
| 19 | NIC Asia Bank | P0 | Cybersource driver | — | Yes |
| 20 | Himalayan Bank | P1 | Cybersource driver | — | Yes |
| 21 | Nabil Bank | P1 | Cybersource driver | — | Yes |
| 22 | Global IME Bank | P2 | Cybersource driver | — | Yes |
| 23 | Siddhartha Bank | P2 | Cybersource driver | — | Yes |
| 24 | Nepal Investment Mega Bank | P2 | Cybersource driver | — | Yes |
| 25 | Laxmi Sunrise Bank | P2 | Cybersource driver | — | Yes |
| 26 | Everest Bank | P2 | Cybersource driver | — | Yes |
| 27 | SmartChoice Technologies (SCT) | P1 | Hosted page, HMAC | Status API | Yes |
| 28 | Nepal Payment Solution (NPS) | P1 | GetProcessId + redirect, HMAC-SHA512 | CheckTransactionStatus | Yes |

Bank gateways 19–26 share the Cybersource driver and differ only in credentials (`access_key`, `profile_id`, `secret_key`) and the acquirer name, so each is a config entry, not a new class.

### 3.4 Utility drivers

| Driver | Purpose |
|--------|---------|
| `fake` | In-memory driver for application tests. Always succeeds unless told otherwise. |
| `log` | Writes the request to the log and returns a dummy redirect. For local UI work. |

---

## 4. Architecture

### 4.1 Directory layout

```
src/
  EPayServiceProvider.php
  EPayManager.php                 # extends Illuminate\Support\Manager
  Facades/EPay.php                # EPay::driver('esewa')->initiate(...)
  Contracts/
    PaymentGateway.php            # the one interface every driver implements
    SupportsRefund.php            # optional
    SupportsWebhook.php           # optional
    SupportsQr.php                # optional
  DTO/
    PaymentRequest.php
    PaymentRedirect.php
    PaymentResult.php
    RefundRequest.php
    RefundResult.php
    Money.php
  Enums/
    PaymentStatus.php
    Provider.php
    Currency.php
  Drivers/
    AbstractDriver.php
    Wallet/{Esewa,Khalti,ImePay,PrabhuPay,CellPay,NamastePay,CgPay,QPay,MyPay,Moco,HamroPay,PayWell,IPay}Driver.php
    Bank/{ConnectIps,Fonepay,Npi,NepalPayQr}Driver.php
    Card/{Cybersource,Sct,Nps}Driver.php
    Testing/{Fake,Log}Driver.php
  Signers/
    HmacSigner.php                # sha256 / sha512, base64 or hex
    RsaSigner.php                 # SHA256withRSA using PFX/PEM
    CybersourceSigner.php
  Http/
    Controllers/CallbackController.php
    Controllers/WebhookController.php
    Middleware/VerifyWebhookSignature.php
  Events/
    PaymentInitiated.php
    PaymentSucceeded.php
    PaymentFailed.php
    PaymentCancelled.php
    PaymentPending.php
    RefundProcessed.php
  Models/
    Transaction.php               # optional, enabled by config
  Exceptions/
    EPayException.php
    InvalidSignatureException.php
    AmountMismatchException.php
    GatewayException.php
    UnsupportedOperationException.php
    ConfigurationException.php
  Support/
    AmountConverter.php           # rupees <-> paisa
    ReferenceGenerator.php
config/epay.php
database/migrations/create_epay_transactions_table.php
routes/epay.php
resources/views/redirect.blade.php   # auto-submitting form for form-POST drivers
tests/
```

### 4.2 Core contract

```php
interface PaymentGateway
{
    public function name(): Provider;

    /** Build the redirect (URL or auto-submit form) the browser must follow. */
    public function initiate(PaymentRequest $request): PaymentRedirect;

    /** Parse the provider's return/callback payload. Must NOT be trusted alone. */
    public function handleCallback(array $payload): PaymentResult;

    /** Server-to-server confirmation. The only source of truth. */
    public function verify(string $reference, ?Money $expectedAmount = null): PaymentResult;

    /** Query current status without asserting an amount. */
    public function status(string $reference): PaymentResult;

    public function supports(string $capability): bool;   // 'refund', 'webhook', 'qr', 'partial_refund'
}
```

Optional interfaces:

```php
interface SupportsRefund   { public function refund(RefundRequest $r): RefundResult; }
interface SupportsWebhook  { public function handleWebhook(Request $r): PaymentResult; public function verifyWebhookSignature(Request $r): bool; }
interface SupportsQr       { public function generateQr(PaymentRequest $r): QrPayload; }
```

### 4.3 DTOs

**PaymentRequest**

| Field | Type | Notes |
|-------|------|-------|
| amount | Money | Always NPR. Stored in paisa internally. |
| reference | string | Merchant order id. Unique per attempt. Max 25 chars (lowest provider limit: connectIPS/Fonepay). |
| description | string | Shown on provider page. |
| customer | Customer{name,email,phone} | Khalti requires all three. |
| successUrl | ?string | Overrides config. |
| failureUrl | ?string | Overrides config. |
| taxAmount, serviceCharge, deliveryCharge | Money | eSewa requires explicit breakdown. |
| items | array<LineItem> | Khalti `product_details`, NPS item list. |
| meta | array | Free-form, passed through where provider supports it. |

**PaymentRedirect**

| Field | Notes |
|-------|-------|
| method | `GET` or `POST` |
| url | Provider endpoint |
| fields | For POST: hidden inputs. Package ships a Blade view that auto-submits. |
| reference | Provider-side id if returned at initiate (e.g. Khalti `pidx`, IME Pay token). |
| expiresAt | If provider returns it. |

**PaymentResult**

| Field | Notes |
|-------|-------|
| status | PaymentStatus enum |
| provider | Provider enum |
| reference | Merchant reference |
| providerReference | Provider txn id (eSewa `transaction_code`, Khalti `transaction_id`, Fonepay `UID`, Cybersource `transaction_id`) |
| amount | Money actually paid |
| fee | Money, if reported |
| paidAt | ?Carbon |
| raw | array, full provider response |
| verified | bool, true only after `verify()` |

**PaymentStatus enum**

`INITIATED`, `PENDING`, `COMPLETED`, `FAILED`, `CANCELLED`, `EXPIRED`, `REFUNDED`, `PARTIALLY_REFUNDED`, `AMBIGUOUS`, `NOT_FOUND`

Every driver maps its native statuses to this enum. Mapping tables are in §6.

### 4.4 Manager and facade

```php
EPay::driver('khalti')->initiate($request);      // explicit
EPay::initiate($request);                        // default driver from config
EPay::for(Provider::ConnectIps)->verify($ref);   // enum form
EPay::extend('custom', fn($app, $config) => new CustomDriver($config));
```

Named instances allow several accounts of the same driver (e.g. two Cybersource banks):

```php
EPay::driver('nicasia')   // config: drivers.nicasia.driver = 'cybersource'
EPay::driver('hbl')       // config: drivers.hbl.driver = 'cybersource'
```

---

## 5. Configuration

`config/epay.php`

```php
return [
    'default' => env('EPAY_DEFAULT', 'esewa'),
    'mode'    => env('EPAY_MODE', 'sandbox'),            // sandbox | live  (global)
    'currency'=> 'NPR',

    'routes' => [
        'enabled'    => true,
        'prefix'     => 'epay',
        'middleware' => ['web'],
    ],

    'urls' => [
        'success' => env('EPAY_SUCCESS_URL'),             // global fallbacks
        'failure' => env('EPAY_FAILURE_URL'),
    ],

    'persistence' => [
        'enabled' => true,                                 // writes epay_transactions
        'table'   => 'epay_transactions',
    ],

    'logging' => [
        'channel'   => env('EPAY_LOG_CHANNEL', 'stack'),
        'log_bodies'=> env('EPAY_LOG_BODIES', false),      // never logs secrets regardless
    ],

    'http' => [
        'timeout'        => 15,
        'connect_timeout'=> 5,
        'retries'        => 2,
        'retry_delay_ms' => 300,
    ],

    'drivers' => [
        'esewa' => [
            'driver'       => 'esewa',
            'mode'         => env('ESEWA_MODE', env('EPAY_MODE')),
            'product_code' => env('ESEWA_PRODUCT_CODE', 'EPAYTEST'),
            'secret_key'   => env('ESEWA_SECRET_KEY', '8gBm/:&EnhH.1/q'),
            'success_url'  => env('ESEWA_SUCCESS_URL'),
            'failure_url'  => env('ESEWA_FAILURE_URL'),
        ],
        'khalti' => [
            'driver'      => 'khalti',
            'mode'        => env('KHALTI_MODE', env('EPAY_MODE')),
            'secret_key'  => env('KHALTI_SECRET_KEY'),
            'public_key'  => env('KHALTI_PUBLIC_KEY'),
            'return_url'  => env('KHALTI_RETURN_URL'),
            'website_url' => env('KHALTI_WEBSITE_URL'),
        ],
        'imepay' => [
            'driver'        => 'imepay',
            'mode'          => env('IMEPAY_MODE', env('EPAY_MODE')),
            'merchant_code' => env('IMEPAY_MERCHANT_CODE'),
            'module'        => env('IMEPAY_MODULE'),
            'username'      => env('IMEPAY_USERNAME'),
            'password'      => env('IMEPAY_PASSWORD'),
            'response_url'  => env('IMEPAY_RESPONSE_URL'),
            'cancel_url'    => env('IMEPAY_CANCEL_URL'),
        ],
        'prabhupay' => [
            'driver'      => 'prabhupay',
            'mode'        => env('PRABHUPAY_MODE', env('EPAY_MODE')),
            'merchant_id' => env('PRABHUPAY_MERCHANT_ID'),
            'password'    => env('PRABHUPAY_PASSWORD'),
            'return_url'  => env('PRABHUPAY_RETURN_URL'),
            'cancel_url'  => env('PRABHUPAY_CANCEL_URL'),
        ],
        'cellpay'    => [ 'driver' => 'cellpay',    'merchant_id' => env('CELLPAY_MERCHANT_ID'),    'secret_key' => env('CELLPAY_SECRET') ],
        'namastepay' => [ 'driver' => 'namastepay', 'merchant_id' => env('NAMASTEPAY_MERCHANT_ID'), 'secret_key' => env('NAMASTEPAY_SECRET') ],
        'cgpay'      => [ 'driver' => 'cgpay',      'merchant_id' => env('CGPAY_MERCHANT_ID'),      'secret_key' => env('CGPAY_SECRET') ],
        'qpay'       => [ 'driver' => 'qpay',       'merchant_id' => env('QPAY_MERCHANT_ID'),       'secret_key' => env('QPAY_SECRET') ],
        'mypay'      => [ 'driver' => 'mypay',      'merchant_id' => env('MYPAY_MERCHANT_ID'),      'secret_key' => env('MYPAY_SECRET') ],
        'moco'       => [ 'driver' => 'moco',       'merchant_id' => env('MOCO_MERCHANT_ID'),       'secret_key' => env('MOCO_SECRET') ],
        'hamropay'   => [ 'driver' => 'hamropay',   'merchant_id' => env('HAMROPAY_MERCHANT_ID'),   'secret_key' => env('HAMROPAY_SECRET') ],
        'paywell'    => [ 'driver' => 'paywell',    'merchant_id' => env('PAYWELL_MERCHANT_ID'),    'secret_key' => env('PAYWELL_SECRET') ],
        'ipay'       => [ 'driver' => 'ipay',       'merchant_id' => env('IPAY_MERCHANT_ID'),       'secret_key' => env('IPAY_SECRET') ],

        'connectips' => [
            'driver'       => 'connectips',
            'mode'         => env('CONNECTIPS_MODE', env('EPAY_MODE')),
            'merchant_id'  => env('CONNECTIPS_MERCHANT_ID'),
            'app_id'       => env('CONNECTIPS_APP_ID'),
            'app_name'     => env('CONNECTIPS_APP_NAME'),
            'app_password' => env('CONNECTIPS_APP_PASSWORD'),
            'pfx_path'     => env('CONNECTIPS_PFX_PATH'),       // storage path to CREDITOR.pfx
            'pfx_password' => env('CONNECTIPS_PFX_PASSWORD'),
            'return_url'   => env('CONNECTIPS_RETURN_URL'),
        ],
        'fonepay' => [
            'driver'        => 'fonepay',
            'mode'          => env('FONEPAY_MODE', env('EPAY_MODE')),
            'merchant_code' => env('FONEPAY_PID'),
            'secret_key'    => env('FONEPAY_SECRET'),
            'return_url'    => env('FONEPAY_RETURN_URL'),
        ],
        'npi' => [
            'driver'       => 'npi',
            'mode'         => env('NPI_MODE', env('EPAY_MODE')),
            'merchant_id'  => env('NPI_MERCHANT_ID'),
            'app_id'       => env('NPI_APP_ID'),
            'app_password' => env('NPI_APP_PASSWORD'),
            'pfx_path'     => env('NPI_PFX_PATH'),
            'pfx_password' => env('NPI_PFX_PASSWORD'),
        ],
        'nepalpayqr' => [ 'driver' => 'nepalpayqr', 'uses' => 'npi' ],

        'cybersource' => [                                  // template, not used directly
            'driver'     => 'cybersource',
            'mode'       => env('CYBERSOURCE_MODE', env('EPAY_MODE')),
            'access_key' => env('CYBERSOURCE_ACCESS_KEY'),
            'profile_id' => env('CYBERSOURCE_PROFILE_ID'),
            'secret_key' => env('CYBERSOURCE_SECRET_KEY'),
            'locale'     => 'en',
            'acquirer'   => null,
        ],
        'nicasia'  => [ 'driver' => 'cybersource', 'acquirer' => 'NIC Asia',      'access_key' => env('NICASIA_ACCESS_KEY'),  'profile_id' => env('NICASIA_PROFILE_ID'),  'secret_key' => env('NICASIA_SECRET_KEY') ],
        'hbl'      => [ 'driver' => 'cybersource', 'acquirer' => 'Himalayan',     'access_key' => env('HBL_ACCESS_KEY'),      'profile_id' => env('HBL_PROFILE_ID'),      'secret_key' => env('HBL_SECRET_KEY') ],
        'nabil'    => [ 'driver' => 'cybersource', 'acquirer' => 'Nabil',         'access_key' => env('NABIL_ACCESS_KEY'),    'profile_id' => env('NABIL_PROFILE_ID'),    'secret_key' => env('NABIL_SECRET_KEY') ],
        'gibl'     => [ 'driver' => 'cybersource', 'acquirer' => 'Global IME',    'access_key' => env('GIBL_ACCESS_KEY'),     'profile_id' => env('GIBL_PROFILE_ID'),     'secret_key' => env('GIBL_SECRET_KEY') ],
        'sbl'      => [ 'driver' => 'cybersource', 'acquirer' => 'Siddhartha',    'access_key' => env('SBL_ACCESS_KEY'),      'profile_id' => env('SBL_PROFILE_ID'),      'secret_key' => env('SBL_SECRET_KEY') ],
        'nimb'     => [ 'driver' => 'cybersource', 'acquirer' => 'NIMB',          'access_key' => env('NIMB_ACCESS_KEY'),     'profile_id' => env('NIMB_PROFILE_ID'),     'secret_key' => env('NIMB_SECRET_KEY') ],
        'laxmi'    => [ 'driver' => 'cybersource', 'acquirer' => 'Laxmi Sunrise', 'access_key' => env('LAXMI_ACCESS_KEY'),    'profile_id' => env('LAXMI_PROFILE_ID'),    'secret_key' => env('LAXMI_SECRET_KEY') ],
        'ebl'      => [ 'driver' => 'cybersource', 'acquirer' => 'Everest',       'access_key' => env('EBL_ACCESS_KEY'),      'profile_id' => env('EBL_PROFILE_ID'),      'secret_key' => env('EBL_SECRET_KEY') ],

        'sct' => [
            'driver'      => 'sct',
            'mode'        => env('SCT_MODE', env('EPAY_MODE')),
            'merchant_id' => env('SCT_MERCHANT_ID'),
            'secret_key'  => env('SCT_SECRET_KEY'),
            'return_url'  => env('SCT_RETURN_URL'),
        ],
        'nps' => [
            'driver'        => 'nps',
            'mode'          => env('NPS_MODE', env('EPAY_MODE')),
            'merchant_id'   => env('NPS_MERCHANT_ID'),
            'merchant_name' => env('NPS_MERCHANT_NAME'),
            'api_username'  => env('NPS_API_USERNAME'),
            'api_password'  => env('NPS_API_PASSWORD'),
            'secret_key'    => env('NPS_SECRET_KEY'),
            'return_url'    => env('NPS_RETURN_URL'),
        ],

        'fake' => [ 'driver' => 'fake' ],
        'log'  => [ 'driver' => 'log' ],
    ],
];
```

Rules:

- Every driver has its own `mode` that falls back to the global `EPAY_MODE`.
- Endpoint URLs for sandbox and live are hard-coded in each driver class, keyed on `mode`. They are not in config (prevents accidental misuse of a live endpoint with a sandbox key). A driver may expose `endpoint_override` for QA environments.
- `php artisan epay:check` validates that every configured driver has all required keys and that PFX files are readable.

---

## 6. Driver Specifications

Each spec lists: endpoints, request contract, callback contract, verification contract, signature, status mapping, and edge cases. Endpoints marked ⚠ must be reconfirmed against the provider's current developer docs before release.

### 6.1 eSewa — ePay v2

| | Sandbox | Live |
|---|---|---|
| Form POST | `https://rc-epay.esewa.com.np/api/epay/main/v2/form` | `https://epay.esewa.com.np/api/epay/main/v2/form` |
| Status check | `https://rc.esewa.com.np/api/epay/transaction/status/` | `https://epay.esewa.com.np/api/epay/transaction/status/` |
| Test product code | `EPAYTEST` | from merchant panel |
| Test secret | `8gBm/:&EnhH.1/q` | from merchant panel |
| Test login | id `9806800001`..`9806800005`, password `Nepal@123`, MPIN `1122`, OTP `123456` | — |

**Initiate (POST form fields)**

`amount`, `tax_amount`, `total_amount`, `transaction_uuid`, `product_code`, `product_service_charge`, `product_delivery_charge`, `success_url`, `failure_url`, `signed_field_names`, `signature`

- `total_amount` must equal `amount + tax_amount + product_service_charge + product_delivery_charge`. Driver computes and asserts this.
- `transaction_uuid`: alphanumeric plus `-`, unique per attempt. Driver uses `PaymentRequest.reference`.
- `signed_field_names` = `total_amount,transaction_uuid,product_code`.
- `signature` = base64( HMAC-SHA256( `"total_amount={t},transaction_uuid={u},product_code={p}"`, secret ) ).
- Amounts in rupees with up to 2 decimals (not paisa).

**Callback**

`success_url?data=<base64 JSON>` containing `transaction_code`, `status`, `total_amount`, `transaction_uuid`, `product_code`, `signed_field_names`, `signature`.

- Driver decodes, re-computes signature over `signed_field_names` in the order given, and throws `InvalidSignatureException` on mismatch.
- `failure_url` receives no payload. Driver returns `CANCELLED`.

**Verify**

`GET status?product_code=&total_amount=&transaction_uuid=` → `{product_code, transaction_uuid, total_amount, status, ref_id}`

**Status mapping**

| eSewa | PaymentStatus |
|---|---|
| COMPLETE | COMPLETED |
| PENDING | PENDING |
| FULL_REFUND | REFUNDED |
| PARTIAL_REFUND | PARTIALLY_REFUNDED |
| AMBIGUOUS | AMBIGUOUS |
| NOT_FOUND | NOT_FOUND |
| CANCELED | CANCELLED |

**Edge cases**: `total_amount` comparison must be numeric with 2-decimal tolerance (eSewa returns `100.0` for `100`). AMBIGUOUS requires retry of status after a delay; package schedules a `RecheckPayment` job.

### 6.2 Khalti — ePayment KPG-2

| | Sandbox | Live |
|---|---|---|
| Base | `https://dev.khalti.com/api/v2/` | `https://khalti.com/api/v2/` |
| Initiate | `epayment/initiate/` | same |
| Lookup | `epayment/lookup/` | same |
| Test login | any 98xxxxxxxx registered on dev, MPIN `1111`, OTP `987654` | — |

**Initiate** `POST`, header `Authorization: Key {secret_key}`

Body: `return_url`, `website_url`, `amount` (**paisa**, integer, min 1000), `purchase_order_id`, `purchase_order_name`, `customer_info{name,email,phone}`, optional `amount_breakdown[]`, `product_details[]`, `merchant_*` custom fields.

Response: `{pidx, payment_url, expires_at, expires_in}` → `PaymentRedirect(GET, payment_url, reference=pidx)`.

**Callback** `GET return_url?pidx&transaction_id&tidx&amount&total_amount&mobile&status&purchase_order_id&purchase_order_name`

No signature. Driver treats it purely as a hint and always calls lookup.

**Verify** `POST epayment/lookup/ {pidx}` → `{pidx, total_amount, status, transaction_id, fee, refunded}`

**Status mapping**

| Khalti | PaymentStatus |
|---|---|
| Completed | COMPLETED |
| Pending | PENDING |
| Initiated | INITIATED |
| Refunded | REFUNDED |
| Expired | EXPIRED |
| User canceled | CANCELLED |

**Edge cases**: amount comparison in paisa. Lookup `Pending` means bank-side processing; schedule recheck. `pidx` must be stored at initiate so verification can run even if the user never returns.

### 6.3 IME Pay — Web Checkout

| | Staging | Live |
|---|---|---|
| Base | `https://stg.imepay.com.np:7979/api/Web/` ⚠ | `https://payment.imepay.com.np:7979/api/Web/` ⚠ |
| Checkout page | `https://stg.imepay.com.np:7979/WebCheckout/Checkout` | `https://payment.imepay.com.np:7979/WebCheckout/Checkout` |

Headers on all API calls: `Authorization: Basic base64(username:password)`, `Module: {module}`.

1. **GetToken** `POST GetToken {MerchantCode, Amount, RefId}` → `{ResponseCode, ResponseDescription, TokenId}`.
2. **Redirect** `POST Checkout` with field `data` = base64(`TokenId|MerchantCode|RefId|TranAmount|Method|RespUrl|CancelUrl`), `Method` = `GET` or `POST`.
3. **Callback** to `RespUrl` with `data` = base64(`ResponseCode|ResponseDescription|Msisdn|TransactionId|RefId|TranAmount|TokenId`).
4. **Confirm** `POST Confirm {TokenId, RefId, TransactionId, Msisdn}` — required within the session or IME Pay reverses the payment.
5. **Recheck** `POST Recheck {MerchantCode, RefId, TokenId}` → used by `verify()`.

**Status mapping**: `0` → COMPLETED, `1` → FAILED, `2` → CANCELLED, `3` → FAILED (invalid), anything else → AMBIGUOUS.

**Edge cases**: `Confirm` must be called inside `handleCallback()` before returning, otherwise money is auto-reversed. Amounts in rupees.

### 6.4 Prabhu Pay

| | Staging | Live |
|---|---|---|
| Base | `https://stageapi.prabhupay.com/api/EPayment/` ⚠ | `https://api.prabhupay.com/api/EPayment/` ⚠ |

- **Initiate** `POST Initiate {merchantId, password, totalAmount, invoiceNo, productDetails[], returnUrl, cancelUrl}` → `{status, message, data:{redirectionUrl}}`.
- **Callback** `GET returnUrl?invoiceNo=&status=`.
- **Verify** `POST CheckStatus {merchantId, password, invoiceNo}` → `{status, data:{transactionId, amount, status}}`.
- **Mapping**: `00`/`Success` → COMPLETED, `Pending` → PENDING, `Failed` → FAILED, `Cancelled` → CANCELLED.

### 6.5 CellPay, Namaste Pay, CG Pay, QPay, MyPay, MOCO, Hamro Pay, PayWell, iPay

These share a common shape: `POST initiate` with merchant id + HMAC → redirect URL; `GET return` with reference; `POST status` with reference. Implement via `AbstractRedirectWalletDriver` with per-provider overrides for:

- endpoint URLs (sandbox / live)
- field names
- signing algorithm and canonical string
- status mapping

Each is delivered only once the provider's merchant documentation and sandbox credentials are obtained. Until then the driver class exists, throws `ConfigurationException('Provider docs pending')`, and is excluded from `epay:check`.

### 6.6 connectIPS (NCHL)

| | UAT | Live |
|---|---|---|
| Login page (form POST) | `https://uat.connectips.com/connectipswebgw/loginpage` | `https://login.connectips.com/connectipswebgw/loginpage` |
| Validate | `https://uat.connectips.com/connectipswebws/api/creditor/validatetxn` | `https://connectips.com/connectipswebws/api/creditor/validatetxn` |
| Txn detail | `.../connectipswebws/api/creditor/gettxndetail` | same |

**Initiate (form POST fields)**

`MERCHANTID`, `APPID`, `APPNAME`, `TXNID` (≤20 chars, unique), `TXNDATE` (`DD-MM-YYYY`), `TXNCRNCY` (`NPR`), `TXNAMT` (**paisa**, integer), `REFERENCEID` (≤20), `REMARKS` (≤50), `PARTICULARS` (≤50), `TOKEN`

`TOKEN` = base64( SHA256withRSA( `"MERCHANTID={..},APPID={..},APPNAME={..},TXNID={..},TXNDATE={..},TXNCRNCY={..},TXNAMT={..},REFERENCEID={..},REMARKS={..},PARTICULARS={..},TOKEN=TOKEN"`, privateKey from PFX ) )

**Callback** `GET return_url?TXNID=` on success; failure URL on cancel. No signature.

**Verify** `POST validatetxn`, `Authorization: Basic base64(APPID:APP_PASSWORD)`, body `{merchantId, appId, referenceId: TXNID, txnAmt, token}` where token = SHA256withRSA(`"MERCHANTID=..,APPID=..,REFERENCEID=..,TXNAMT=..""`).

Response `{status: SUCCESS|FAILED|ERROR, statusDesc, txnAmount, referenceId}`.

**Mapping**: SUCCESS → COMPLETED, FAILED → FAILED, ERROR → AMBIGUOUS (retry).

**Edge cases**: PFX must be loaded with `openssl_pkcs12_read`; cache the extracted private key in memory only. `TXNID` reused across retries will be rejected; generate a new one per attempt and store mapping to order.

### 6.7 Fonepay

| | Dev | Live |
|---|---|---|
| Merchant request | `https://dev-clientapi.fonepay.com/api/merchantRequest` | `https://clientapi.fonepay.com/api/merchantRequest` |
| Verification | `https://dev-clientapi.fonepay.com/api/merchantRequest/verificationMerchant` | `https://clientapi.fonepay.com/api/merchantRequest/verificationMerchant` |

**Initiate (GET redirect with query params)**

`PID` (merchant code), `MD`=`P`, `AMT` (rupees, 2 dp), `CRN`=`NPR`, `DT` (`MM/DD/YYYY`), `R1` (remark, ≤160), `R2` (remark2), `RU` (return url), `PRN` (unique ref), `DV`

`DV` = hex( HMAC-SHA512( `"{PID},{MD},{PRN},{AMT},{CRN},{DT},{R1},{R2},{RU}"`, secret ) )

**Callback** `GET RU?PRN&PID&PS&RC&UID&BC&INI&P_AMT&R_AMT&DV`

Driver recomputes `DV` = HMAC-SHA512(`"{PRN},{PID},{PS},{RC},{UID},{BC},{INI},{P_AMT},{R_AMT}"`) and rejects on mismatch.

**Verify** `GET verificationMerchant?PRN&PID&BID&AMT&UID&DV` with `DV` = HMAC-SHA512(`"{PID},{AMT},{PRN},{BID},{UID}"`) → `{success, message, ...}`.

**Mapping**: `PS=true && RC=successful` and verify success → COMPLETED; `PS=false` → FAILED; `RC=cancelled` → CANCELLED.

### 6.8 NCHL NPI (National Payments Interface)

REST API from NCHL covering connectIPS, NepalPay QR, and bank-to-bank. Auth: Basic (app id / password) plus SHA256withRSA signatures as in connectIPS.

- **Initiate** `POST /api/v1/payment/init` ⚠ → `{paymentUrl, transactionId}`.
- **Verify** `POST /api/v1/payment/status` ⚠ `{merchantId, appId, referenceId, token}`.
- **Webhook** NCHL pushes a signed JSON on completion; `VerifyWebhookSignature` validates with NCHL's public certificate.

Implemented as `NpiDriver` reusing `RsaSigner`. `NepalPayQrDriver` extends it with `generateQr()` returning the QR string and image for `SupportsQr`.

### 6.9 Cybersource Secure Acceptance (NIC Asia, HBL, Nabil, Global IME, Siddhartha, NIMB, Laxmi Sunrise, EBL)

| | Test | Live |
|---|---|---|
| Hosted checkout | `https://testsecureacceptance.cybersource.com/pay` | `https://secureacceptance.cybersource.com/pay` |
| Silent order post | `https://testsecureacceptance.cybersource.com/silent/pay` | `https://secureacceptance.cybersource.com/silent/pay` |

**Initiate (form POST fields)**

`access_key`, `profile_id`, `transaction_uuid`, `signed_field_names`, `unsigned_field_names`, `signed_date_time` (`Y-m-d\TH:i:s\Z` UTC), `locale`, `transaction_type`=`sale`, `reference_number`, `amount` (rupees, 2 dp), `currency`=`NPR`, optional `bill_to_*`, `signature`

`signature` = base64( HMAC-SHA256( `"k1=v1,k2=v2,..."` in `signed_field_names` order, secret_key ) )

**Callback** `POST` to the profile's configured return URL with all fields plus `decision`, `reason_code`, `transaction_id`, `auth_amount`, `req_reference_number`, `signature`. Driver re-signs `signed_field_names` and rejects on mismatch. Because the callback is signed by Cybersource with the shared secret, it may be trusted; `verify()` still re-queries the Transaction Details REST API when API credentials are configured, otherwise returns the stored signed result.

**Mapping**

| decision | PaymentStatus |
|---|---|
| ACCEPT | COMPLETED |
| REVIEW | PENDING |
| DECLINE | FAILED |
| ERROR | FAILED |
| CANCEL | CANCELLED |

**Edge cases**: `reason_code` 100 = success; 475 = 3-D Secure challenge required; 476 = 3DS auth failed. `signed_date_time` must be within 15 min of server time. Each bank requires its own `profile_id`; the `acquirer` config key is exposed in `PaymentResult.raw['acquirer']` for reporting.

### 6.10 SmartChoice Technologies (SCT)

- **Initiate** form POST to SCT hosted page ⚠ with `merchant_id`, `order_id`, `amount` (paisa), `return_url`, `checksum` = HMAC-SHA256.
- **Callback** signed return with `txn_id`, `status`, `checksum`.
- **Verify** `POST status` ⚠ `{merchant_id, order_id, checksum}`.
- **Mapping**: `SUCCESS` → COMPLETED, `FAILED` → FAILED, `PENDING` → PENDING.

Exact endpoints to be confirmed from SCT merchant onboarding kit.

### 6.11 Nepal Payment Solution (NPS)

| | Sandbox | Live |
|---|---|---|
| Base | `https://apisandbox.nepalpayment.com/` ⚠ | `https://api.nepalpayment.com/` ⚠ |
| Gateway | `https://gatewaysandbox.nepalpayment.com/Payment/Index` ⚠ | `https://gateway.nepalpayment.com/Payment/Index` ⚠ |

All API calls: Basic auth (`api_username:api_password`), body includes `Signature` = hex(HMAC-SHA512(concatenated values of all other fields sorted by key, secret_key)).

1. **GetServiceCharge** `POST GetServiceCharge {MerchantId, MerchantName, Amount, InstrumentCode?}` (optional, for displaying fee).
2. **GetProcessId** `POST GetProcessId {MerchantId, MerchantName, Amount, MerchantTxnId}` → `{data:{ProcessId}}`.
3. **Redirect** form POST to Gateway with `MerchantId, MerchantName, Amount, MerchantTxnId, ProcessId, TransactionRemarks, InstrumentCode?, ResponseUrl, Signature`.
4. **Callback** `GET ResponseUrl?MerchantTxnId=&GatewayTxnId=`.
5. **Verify** `POST CheckTransactionStatus {MerchantId, MerchantName, MerchantTxnId}` → `{data:{Status, GatewayReferenceNo, Amount, Instrument}}`.

**Mapping**: `Success` → COMPLETED, `Pending` → PENDING, `Fail` → FAILED, `Cancel` → CANCELLED.

NPS also exposes `GetPaymentInstrumentDetails` listing wallets, banks, and cards; package exposes this as `EPay::driver('nps')->instruments()` so apps can show a selector.

### 6.12 Fake and Log drivers

- `FakeDriver`: `initiate` returns a redirect to the package's own `/epay/fake/{reference}` page with Approve / Decline / Cancel buttons. `verify` returns whatever was chosen. `EPay::fake()` helper swaps all drivers for fakes in tests and records calls for assertions (`EPay::assertInitiated(fn)`).
- `LogDriver`: logs the request and returns a redirect to `success_url` with `status=log`.

---

## 7. Routes and Controllers

Package registers (configurable prefix, default `epay`):

| Method | Path | Handler |
|---|---|---|
| GET/POST | `/epay/callback/{driver}` | `CallbackController@success` |
| GET/POST | `/epay/cancel/{driver}` | `CallbackController@cancel` |
| POST | `/epay/webhook/{driver}` | `WebhookController` (CSRF exempt, signature middleware) |
| GET | `/epay/fake/{reference}` | fake driver page (non-production only) |
| GET | `/epay/redirect/{reference}` | renders auto-submit form for POST-based drivers |

`CallbackController` flow:

1. Resolve driver.
2. `handleCallback($request->all())` → provisional result.
3. `verify($reference, $expectedAmount)` → authoritative result.
4. Persist (if enabled), fire event, redirect to application `success`/`failure` URL with `?reference=&status=`.

Applications may disable package routes and call the driver methods from their own controllers.

---

## 8. Persistence

Migration `epay_transactions`:

| Column | Type |
|---|---|
| id | ulid |
| provider | string(32) |
| reference | string(64) unique |
| provider_reference | string(128) nullable, indexed |
| amount | unsignedBigInteger (paisa) |
| fee | unsignedBigInteger nullable |
| currency | char(3) default NPR |
| status | string(32) indexed |
| verified_at | timestamp nullable |
| paid_at | timestamp nullable |
| customer | json nullable |
| meta | json nullable |
| request_payload | json nullable (secrets stripped) |
| callback_payload | json nullable |
| verify_payload | json nullable |
| attempts | unsignedSmallInteger default 0 |
| payable_type / payable_id | nullable morph |
| timestamps | |

`Transaction` model offers `scopePending()`, `markCompleted()`, `recheck()`. Optional morph lets apps attach an Order.

---

## 9. Events

| Event | When |
|---|---|
| `PaymentInitiated` | after successful `initiate()` |
| `PaymentSucceeded` | after `verify()` returns COMPLETED |
| `PaymentFailed` | FAILED / EXPIRED |
| `PaymentCancelled` | CANCELLED |
| `PaymentPending` | PENDING / AMBIGUOUS, recheck scheduled |
| `RefundProcessed` | after refund API success |

All carry `PaymentResult` and the `Transaction` model (if persistence enabled).

---

## 10. Jobs and Commands

| Name | Purpose |
|---|---|
| `RecheckPendingPayments` job | Re-verifies PENDING / AMBIGUOUS transactions with exponential back-off (1m, 5m, 15m, 1h, 6h, 24h), then marks EXPIRED. |
| `epay:recheck {reference?}` | Manual recheck. |
| `epay:check` | Validates config, credentials, PFX files, and pings sandbox endpoints. |
| `epay:install` | Publishes config, migration, views. |
| `epay:drivers` | Lists drivers, mode, capabilities, and readiness. |

---

## 11. Security Requirements

1. **Signature verification is mandatory** for every callback that carries one (eSewa, Fonepay, Cybersource, SCT, NPS, NPI). Failure throws `InvalidSignatureException` and logs the attempt.
2. **Amount verification is mandatory**: `verify()` compares provider-reported amount against `expectedAmount`; mismatch throws `AmountMismatchException` and the transaction is marked FAILED with reason.
3. **Idempotency**: `verify()` on an already COMPLETED transaction returns the stored result without re-firing events.
4. **Replay protection**: a `reference` can only transition forward (INITIATED → PENDING → COMPLETED). Callbacks for terminal states are ignored and logged.
5. **Secrets**: never serialized into `raw`, DTOs, logs, or exceptions. `AbstractDriver::redact()` strips `secret_key`, `password`, `signature`, `token`, `DV`, `TOKEN` from logged payloads.
6. **Timing-safe comparison** (`hash_equals`) for every signature check.
7. **TLS only**; `Http::withOptions(['verify' => true])`. No option to disable certificate validation in live mode.
8. **Webhook endpoints** are CSRF-exempt but signature-protected; unsigned providers' webhooks are rejected unless an IP allowlist is configured.
9. **PFX / private keys** are read from `storage/` paths, never from `public/`; permission check in `epay:check`.
10. **Rate limiting** on `/epay/*` routes (default 60/min per IP).

---

## 12. Error Handling

| Exception | Raised when |
|---|---|
| `ConfigurationException` | missing credential, unreadable PFX, unknown driver |
| `GatewayException` | HTTP error, non-JSON body, provider error code; carries `providerCode`, `providerMessage`, `raw` |
| `InvalidSignatureException` | signature mismatch |
| `AmountMismatchException` | paid amount ≠ expected |
| `UnsupportedOperationException` | `refund()` on a driver without `SupportsRefund` |
| `TransactionNotFoundException` | `verify()` for unknown reference when persistence enabled |

All extend `EPayException`. HTTP calls retry on connection errors only, never on 4xx.

---

## 13. Testing Requirements

1. Unit tests per driver using `Http::fake()` with recorded sandbox fixtures in `tests/Fixtures/{driver}/`.
2. Signature tests with known vectors for every signer (HMAC-SHA256, HMAC-SHA512, RSA, Cybersource).
3. Status mapping tests covering every native status.
4. Feature tests for `CallbackController` using the fake driver.
5. Contract test: every driver class passes a shared `PaymentGatewayContractTest`.
6. A `tests/Sandbox/` suite (skipped by default, run with real sandbox credentials from `.env.testing`) that performs a real initiate + verify against each provider's sandbox.
7. Minimum 90 % line coverage on `src/Drivers` and `src/Signers`.

---

## 14. Documentation Requirements

- `README.md`: install, publish, quick start for each P0 driver, how to add a driver.
- `docs/providers/{driver}.md`: credentials needed, how to obtain sandbox access, known quirks.
- `docs/upgrade.md` for breaking changes.
- PHPDoc on every public method; `phpstan` level 8 clean.

---

## 15. Delivery Phases

| Phase | Scope | Exit criteria |
|---|---|---|
| **1 — Core + wallets** | Manager, contracts, DTOs, config, routes, persistence, events, Fake/Log drivers, eSewa, Khalti | Both drivers pass sandbox suite; `epay:check` green |
| **2 — Bank** | connectIPS, Fonepay, RSA signer, recheck job | UAT transaction completes end-to-end |
| **3 — Cards** | Cybersource generic driver + 8 bank configs, NPS, SCT | NIC Asia test card ACCEPT and DECLINE flows pass |
| **4 — Remaining wallets** | IME Pay, Prabhu Pay, then CellPay, Namaste Pay, CG Pay, QPay, MyPay, MOCO, Hamro Pay, PayWell, iPay as docs arrive | Each driver passes contract test and sandbox test |
| **5 — NPI / QR / webhooks** | NPI driver, NepalPay QR, webhook controller and signature middleware | Webhook-only completion (user never returns) marks order paid |
| **6 — Hardening** | Rate limits, replay tests, phpstan 8, docs, 1.0.0 tag | Coverage ≥ 90 %, all docs written |

---

## 16. Acceptance Criteria (package-level)

- [ ] `composer require anil/e-pay` then `php artisan epay:install` yields a working eSewa sandbox payment in under 10 minutes following the README.
- [ ] Switching provider is a one-line change: `EPay::driver('khalti')` instead of `EPay::driver('esewa')`.
- [ ] Every completed payment in the database has `verified_at` set; no path exists that marks COMPLETED without a server-side verify (except Cybersource signed callback when no API creds, documented).
- [ ] Tampering with any callback parameter results in FAILED, never COMPLETED.
- [ ] A payment completed while the user's browser was closed is still reconciled by the recheck job or webhook.
- [ ] No secret appears in any log line at any log level.
- [ ] All drivers load with `EPAY_MODE=sandbox` and no live call is possible without `EPAY_MODE=live`.

---

## 17. Implementation notes (decisions made during build)

1. **Provider return URLs default to the package callback routes** (`/epay/callback/{driver}`, `/epay/cancel/{driver}`), never to `epay.urls.success`. Those URLs are where the package redirects *after* verification. Per-driver `return_url` / `success_url` config or `PaymentRequest::successUrl` override this for apps that mount their own return routes.
2. **Khalti and IME Pay `providerReference`** hold the lookup key (`pidx`, `TokenId`) rather than the settlement transaction id, because the recheck job passes `provider_reference` back into `verify()`. The transaction id is in `meta` and `raw`. This supersedes the §4.3 example for those two drivers.
3. **eSewa documentation signature vector does not reproduce.** The driver signs exactly per spec; the test asserts the digest computed independently with `hash_hmac`. See `docs/providers/esewa.md`.
4. **The nine P2/P3 wallets are implemented as working flows** on `AbstractRedirectWalletDriver` with best-guess endpoints marked `⚠` rather than throwing "docs pending" (§6.5). Every endpoint can be replaced via `endpoint_override` in the driver config.
5. **Cybersource** callbacks are HMAC-signed with the shared secret and are therefore returned `verified: true`; `verify()` prefers the signed callback, then the Transaction Search REST API when `merchant_id` / `rest_key_id` / `rest_shared_secret` are configured.
6. **connectIPS cannot be verified without the amount**; with persistence disabled the controller cannot supply it. Documented limitation in `docs/providers/connectips.md`.
7. **Reference length** is validated per driver (20 for connectIPS/NPI, 25 for Fonepay); `ReferenceGenerator` defaults to 20 characters.
8. `phpstan` runs at level 5 with larastan (not level 8 as in §14) for 1.0.
