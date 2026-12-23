<?php

/*
|--------------------------------------------------------------------------
| e-pay configuration
|--------------------------------------------------------------------------
| Each key under "drivers" is an *instance name*. Its "driver" value picks the
| implementation. Several instances may share one implementation (e.g. every
| bank card gateway is a "cybersource" instance with its own credentials).
|
| Endpoint URLs are hard-coded inside each driver and chosen by "mode"
| (sandbox|live). A sandbox key can therefore never reach a live endpoint.
*/

return [

    'default' => env('EPAY_DEFAULT', 'esewa'),

    // Global mode. Each driver may override with its own *_MODE.
    'mode' => env('EPAY_MODE', 'sandbox'),

    'currency' => 'NPR',

    'routes' => [
        'enabled' => env('EPAY_ROUTES', true),
        'prefix' => env('EPAY_ROUTE_PREFIX', 'epay'),
        'middleware' => ['web'],
        'webhook_middleware' => ['api'],
        'rate_limit' => env('EPAY_RATE_LIMIT', '60,1'), // throttle:60,1
        'webhook_rate_limit' => env('EPAY_WEBHOOK_RATE_LIMIT', '300,1'),
    ],

    // Where the package's own callback controller sends the user afterwards.
    'urls' => [
        'success' => env('EPAY_SUCCESS_URL'),
        'failure' => env('EPAY_FAILURE_URL'),
    ],

    'persistence' => [
        'enabled' => env('EPAY_PERSIST', true),
        'table' => 'epay_transactions',
        'refunds_table' => 'epay_refunds',
        // Key type of the models you attach as "payable": int, uuid or ulid.
        // null follows the app's Schema::defaultMorphKeyType(). Set before migrating.
        'payable_key_type' => null,
        'connection' => env('EPAY_DB_CONNECTION'),
    ],

    'logging' => [
        'channel' => env('EPAY_LOG_CHANNEL'),
        'log_bodies' => env('EPAY_LOG_BODIES', false),
    ],

    'http' => [
        'timeout' => 15,
        'connect_timeout' => 5,
        'retries' => 2,
        'retry_delay_ms' => 300,
    ],

    'recheck' => [
        'queue' => env('EPAY_RECHECK_QUEUE', 'default'),
        'backoff_minutes' => [1, 5, 15, 60, 360, 1440],
    ],
    'retention' => [
        'days' => env('EPAY_RETENTION_DAYS', 365),
        'encrypt_customer_payloads' => env('EPAY_ENCRYPT_CUSTOMER_PAYLOADS', false),
    ],

    'webhooks' => [
        // Providers without signed webhooks are only accepted from these IPs/CIDRs.
        'ip_allowlist' => array_values(array_filter(array_map('trim', explode(',', (string) env('EPAY_WEBHOOK_IPS', ''))))),
        'queue' => env('EPAY_WEBHOOK_QUEUE'),
    ],

    'drivers' => [

        /*
        |------------------------------------------------------------------
        | Wallets
        |------------------------------------------------------------------
        */

        'esewa' => [
            'driver' => 'esewa',
            'mode' => env('ESEWA_MODE', env('EPAY_MODE', 'sandbox')),
            'product_code' => env('ESEWA_PRODUCT_CODE', 'EPAYTEST'),
            'secret_key' => env('ESEWA_SECRET_KEY', '8gBm/:&EnhH.1/q'),
            'success_url' => env('ESEWA_SUCCESS_URL'),
            'failure_url' => env('ESEWA_FAILURE_URL'),
        ],

        'khalti' => [
            'driver' => 'khalti',
            'mode' => env('KHALTI_MODE', env('EPAY_MODE', 'sandbox')),
            'secret_key' => env('KHALTI_SECRET_KEY'),
            'public_key' => env('KHALTI_PUBLIC_KEY'),
            'return_url' => env('KHALTI_RETURN_URL'),
            'website_url' => env('KHALTI_WEBSITE_URL', env('APP_URL')),
        ],

        'imepay' => [
            'driver' => 'imepay',
            'mode' => env('IMEPAY_MODE', env('EPAY_MODE', 'sandbox')),
            'merchant_code' => env('IMEPAY_MERCHANT_CODE'),
            'module' => env('IMEPAY_MODULE'),
            'username' => env('IMEPAY_USERNAME'),
            'password' => env('IMEPAY_PASSWORD'),
            'response_url' => env('IMEPAY_RESPONSE_URL'),
            'cancel_url' => env('IMEPAY_CANCEL_URL'),
            'response_method' => env('IMEPAY_RESPONSE_METHOD', 'POST'),
        ],

        'prabhupay' => [
            'driver' => 'prabhupay',
            'mode' => env('PRABHUPAY_MODE', env('EPAY_MODE', 'sandbox')),
            'merchant_id' => env('PRABHUPAY_MERCHANT_ID'),
            'password' => env('PRABHUPAY_PASSWORD'),
            'return_url' => env('PRABHUPAY_RETURN_URL'),
            'cancel_url' => env('PRABHUPAY_CANCEL_URL'),
        ],

        'cellpay' => [
            'driver' => 'cellpay',
            'mode' => env('CELLPAY_MODE', env('EPAY_MODE', 'sandbox')),
            'merchant_id' => env('CELLPAY_MERCHANT_ID'),
            'secret_key' => env('CELLPAY_SECRET_KEY'),
            'return_url' => env('CELLPAY_RETURN_URL'),
        ],

        'namastepay' => [
            'driver' => 'namastepay',
            'mode' => env('NAMASTEPAY_MODE', env('EPAY_MODE', 'sandbox')),
            'merchant_id' => env('NAMASTEPAY_MERCHANT_ID'),
            'secret_key' => env('NAMASTEPAY_SECRET_KEY'),
            'return_url' => env('NAMASTEPAY_RETURN_URL'),
        ],

        'cgpay' => [
            'driver' => 'cgpay',
            'mode' => env('CGPAY_MODE', env('EPAY_MODE', 'sandbox')),
            'merchant_id' => env('CGPAY_MERCHANT_ID'),
            'secret_key' => env('CGPAY_SECRET_KEY'),
            'return_url' => env('CGPAY_RETURN_URL'),
        ],

        'qpay' => [
            'driver' => 'qpay',
            'mode' => env('QPAY_MODE', env('EPAY_MODE', 'sandbox')),
            'merchant_id' => env('QPAY_MERCHANT_ID'),
            'secret_key' => env('QPAY_SECRET_KEY'),
            'return_url' => env('QPAY_RETURN_URL'),
        ],

        'mypay' => [
            'driver' => 'mypay',
            'mode' => env('MYPAY_MODE', env('EPAY_MODE', 'sandbox')),
            'merchant_id' => env('MYPAY_MERCHANT_ID'),
            'secret_key' => env('MYPAY_SECRET_KEY'), // sent as the API_KEY header
            'username' => env('MYPAY_USERNAME'),
            'password' => env('MYPAY_PASSWORD'),
            'return_url' => env('MYPAY_RETURN_URL'),
        ],

        'moco' => [
            'driver' => 'moco',
            'mode' => env('MOCO_MODE', env('EPAY_MODE', 'sandbox')),
            'merchant_id' => env('MOCO_MERCHANT_ID'),
            'secret_key' => env('MOCO_SECRET_KEY'),
            'return_url' => env('MOCO_RETURN_URL'),
        ],

        'hamropay' => [
            'driver' => 'hamropay',
            'mode' => env('HAMROPAY_MODE', env('EPAY_MODE', 'sandbox')),
            'merchant_id' => env('HAMROPAY_MERCHANT_ID'),
            'secret_key' => env('HAMROPAY_SECRET_KEY'),
            'return_url' => env('HAMROPAY_RETURN_URL'),
        ],

        'paywell' => [
            'driver' => 'paywell',
            'mode' => env('PAYWELL_MODE', env('EPAY_MODE', 'sandbox')),
            'merchant_id' => env('PAYWELL_MERCHANT_ID'),
            'secret_key' => env('PAYWELL_SECRET_KEY'),
            'return_url' => env('PAYWELL_RETURN_URL'),
        ],

        'ipay' => [
            'driver' => 'ipay',
            'mode' => env('IPAY_MODE', env('EPAY_MODE', 'sandbox')),
            'merchant_id' => env('IPAY_MERCHANT_ID'),
            'secret_key' => env('IPAY_SECRET_KEY'),
            'return_url' => env('IPAY_RETURN_URL'),
        ],

        /*
        |------------------------------------------------------------------
        | Bank account / QR
        |------------------------------------------------------------------
        */

        'connectips' => [
            'driver' => 'connectips',
            'mode' => env('CONNECTIPS_MODE', env('EPAY_MODE', 'sandbox')),
            'merchant_id' => env('CONNECTIPS_MERCHANT_ID'),
            'app_id' => env('CONNECTIPS_APP_ID'),
            'app_name' => env('CONNECTIPS_APP_NAME'),
            'app_password' => env('CONNECTIPS_APP_PASSWORD'),
            'pfx_path' => env('CONNECTIPS_PFX_PATH'),
            'pfx_password' => env('CONNECTIPS_PFX_PASSWORD'),
            'return_url' => env('CONNECTIPS_RETURN_URL'),
        ],

        'fonepay' => [
            'driver' => 'fonepay',
            'mode' => env('FONEPAY_MODE', env('EPAY_MODE', 'sandbox')),
            'merchant_code' => env('FONEPAY_PID'),
            'secret_key' => env('FONEPAY_SECRET_KEY'),
            'return_url' => env('FONEPAY_RETURN_URL'),
            // Optional: Dynamic QR API credentials (issued by Fonepay with the merchant code). Enables generateQr().
            'qr_username' => env('FONEPAY_QR_USERNAME'),
            'qr_password' => env('FONEPAY_QR_PASSWORD'),
        ],

        // ⚠ Unverified: the public NPI spec is a member fund-transfer API (OAuth 2.0), not a merchant
        // checkout. See docs/providers/npi.md before enabling.
        'npi' => [
            'driver' => 'npi',
            'mode' => env('NPI_MODE', env('EPAY_MODE', 'sandbox')),
            'merchant_id' => env('NPI_MERCHANT_ID'),
            'app_id' => env('NPI_APP_ID'),
            'app_name' => env('NPI_APP_NAME'),
            'app_password' => env('NPI_APP_PASSWORD'),
            'pfx_path' => env('NPI_PFX_PATH'),
            'pfx_password' => env('NPI_PFX_PASSWORD'),
            'nchl_public_cert' => env('NPI_NCHL_PUBLIC_CERT'), // PEM path used to verify NCHL webhooks
            'return_url' => env('NPI_RETURN_URL'),
        ],

        // NEPALPAY QR — merchant dynamic QR through NPI (doc.connectips.com → NepalPAY-QR). Own credentials.
        'nepalpayqr' => [
            'driver' => 'nepalpayqr',
            'mode' => env('NEPALPAYQR_MODE', env('EPAY_MODE', 'sandbox')),
            'acquirer_id' => env('NEPALPAYQR_ACQUIRER_ID'),              // e.g. 00001701
            'merchant_id' => env('NEPALPAYQR_MERCHANT_ID'),              // creditor id / merchant code, e.g. 17012UVSTIR
            'merchant_name' => env('NEPALPAYQR_MERCHANT_NAME'),          // ≤ 25 chars
            'merchant_category_code' => env('NEPALPAYQR_MCC'),           // 4-digit MCC
            'merchant_city' => env('NEPALPAYQR_MERCHANT_CITY'),
            'merchant_country' => env('NEPALPAYQR_MERCHANT_COUNTRY'),      // defaults to NP in the driver
            'merchant_postal_code' => env('NEPALPAYQR_MERCHANT_POSTAL_CODE'),
            'store_label' => env('NEPALPAYQR_STORE_LABEL'),              // ≤ 25 chars
            'terminal_label' => env('NEPALPAYQR_TERMINAL_LABEL'),        // optional
            'user_id' => env('NEPALPAYQR_USER_ID'),                      // NPI user id (last element of the token string)
            'api_username' => env('NEPALPAYQR_API_USERNAME'),            // Basic auth for generateQR / merchanttxnreport
            'api_password' => env('NEPALPAYQR_API_PASSWORD'),
            'pfx_path' => env('NEPALPAYQR_PFX_PATH'),                    // merchant NPI.pfx for SHA256withRSA tokens
            'pfx_password' => env('NEPALPAYQR_PFX_PASSWORD'),
            'nchl_public_cert' => env('NEPALPAYQR_NCHL_PUBLIC_CERT'),    // PEM used to verify confirm-payment webhooks
            'webhook_username' => env('NEPALPAYQR_WEBHOOK_USERNAME'),    // Basic credentials NPI uses to call our webhook
            'webhook_password' => env('NEPALPAYQR_WEBHOOK_PASSWORD'),
            'qr_image' => env('NEPALPAYQR_QR_IMAGE'),                    // true (default) also returns a base64 PNG
            'qr_page_url' => env('NEPALPAYQR_PAGE_URL'),                 // your page that renders the QR (initiate())
        ],

        /*
        |------------------------------------------------------------------
        | Cards — Cybersource Secure Acceptance (one instance per bank)
        |------------------------------------------------------------------
        */

        'nicasia' => [
            'driver' => 'cybersource',
            'acquirer' => 'NIC Asia Bank',
            'mode' => env('NICASIA_MODE', env('EPAY_MODE', 'sandbox')),
            'access_key' => env('NICASIA_ACCESS_KEY'),
            'profile_id' => env('NICASIA_PROFILE_ID'),
            'secret_key' => env('NICASIA_SECRET_KEY'),
            // Optional REST API credentials for server-side verification (Transaction Search)
            'merchant_id' => env('NICASIA_MERCHANT_ID'),
            'rest_key_id' => env('NICASIA_REST_KEY_ID'),
            'rest_shared_secret' => env('NICASIA_REST_SHARED_SECRET'),
            'rest_auth' => env('NICASIA_REST_AUTH', 'jwt'),   // http_signature (deprecated) | jwt
            'webhook_url' => env('NICASIA_WEBHOOK_URL'),                 // Merchant POST URL; defaults to /epay/webhook/{instance}, false to omit
        ],
        'hbl' => [
            'driver' => 'cybersource',
            'acquirer' => 'Himalayan Bank',
            'mode' => env('HBL_MODE', env('EPAY_MODE', 'sandbox')),
            'access_key' => env('HBL_ACCESS_KEY'),
            'profile_id' => env('HBL_PROFILE_ID'),
            'secret_key' => env('HBL_SECRET_KEY'),
            // Optional REST API credentials for server-side verification (Transaction Search)
            'merchant_id' => env('HBL_MERCHANT_ID'),
            'rest_key_id' => env('HBL_REST_KEY_ID'),
            'rest_shared_secret' => env('HBL_REST_SHARED_SECRET'),
            'rest_auth' => env('HBL_REST_AUTH', 'jwt'),   // http_signature (deprecated by Cybersource March 2027) | jwt
            'webhook_url' => env('HBL_WEBHOOK_URL'),                 // Merchant POST URL; defaults to /epay/webhook/{instance}, false to omit
        ],
        'nabil' => [
            'driver' => 'cybersource',
            'acquirer' => 'Nabil Bank',
            'mode' => env('NABIL_MODE', env('EPAY_MODE', 'sandbox')),
            'access_key' => env('NABIL_ACCESS_KEY'),
            'profile_id' => env('NABIL_PROFILE_ID'),
            'secret_key' => env('NABIL_SECRET_KEY'),
            // Optional REST API credentials for server-side verification (Transaction Search)
            'merchant_id' => env('NABIL_MERCHANT_ID'),
            'rest_key_id' => env('NABIL_REST_KEY_ID'),
            'rest_shared_secret' => env('NABIL_REST_SHARED_SECRET'),
            'rest_auth' => env('NABIL_REST_AUTH', 'jwt'),   // http_signature (deprecated by Cybersource March 2027) | jwt
            'webhook_url' => env('NABIL_WEBHOOK_URL'),                 // Merchant POST URL; defaults to /epay/webhook/{instance}, false to omit
        ],
        'gibl' => [
            'driver' => 'cybersource',
            'acquirer' => 'Global IME Bank',
            'mode' => env('GIBL_MODE', env('EPAY_MODE', 'sandbox')),
            'access_key' => env('GIBL_ACCESS_KEY'),
            'profile_id' => env('GIBL_PROFILE_ID'),
            'secret_key' => env('GIBL_SECRET_KEY'),
            // Optional REST API credentials for server-side verification (Transaction Search)
            'merchant_id' => env('GIBL_MERCHANT_ID'),
            'rest_key_id' => env('GIBL_REST_KEY_ID'),
            'rest_shared_secret' => env('GIBL_REST_SHARED_SECRET'),
            'rest_auth' => env('GIBL_REST_AUTH', 'jwt'),   // http_signature (deprecated by Cybersource March 2027) | jwt
            'webhook_url' => env('GIBL_WEBHOOK_URL'),                 // Merchant POST URL; defaults to /epay/webhook/{instance}, false to omit
        ],
        'sbl' => [
            'driver' => 'cybersource',
            'acquirer' => 'Siddhartha Bank',
            'mode' => env('SBL_MODE', env('EPAY_MODE', 'sandbox')),
            'access_key' => env('SBL_ACCESS_KEY'),
            'profile_id' => env('SBL_PROFILE_ID'),
            'secret_key' => env('SBL_SECRET_KEY'),
            // Optional REST API credentials for server-side verification (Transaction Search)
            'merchant_id' => env('SBL_MERCHANT_ID'),
            'rest_key_id' => env('SBL_REST_KEY_ID'),
            'rest_shared_secret' => env('SBL_REST_SHARED_SECRET'),
            'rest_auth' => env('SBL_REST_AUTH', 'jwt'),   // http_signature (deprecated by Cybersource March 2027) | jwt
            'webhook_url' => env('SBL_WEBHOOK_URL'),                 // Merchant POST URL; defaults to /epay/webhook/{instance}, false to omit
        ],
        'nimb' => [
            'driver' => 'cybersource',
            'acquirer' => 'Nepal Investment Mega Bank',
            'mode' => env('NIMB_MODE', env('EPAY_MODE', 'sandbox')),
            'access_key' => env('NIMB_ACCESS_KEY'),
            'profile_id' => env('NIMB_PROFILE_ID'),
            'secret_key' => env('NIMB_SECRET_KEY'),
            // Optional REST API credentials for server-side verification (Transaction Search)
            'merchant_id' => env('NIMB_MERCHANT_ID'),
            'rest_key_id' => env('NIMB_REST_KEY_ID'),
            'rest_shared_secret' => env('NIMB_REST_SHARED_SECRET'),
            'rest_auth' => env('NIMB_REST_AUTH', 'jwt'),   // http_signature (deprecated by Cybersource March 2027) | jwt
            'webhook_url' => env('NIMB_WEBHOOK_URL'),                 // Merchant POST URL; defaults to /epay/webhook/{instance}, false to omit
        ],
        'laxmi' => [
            'driver' => 'cybersource',
            'acquirer' => 'Laxmi Sunrise Bank',
            'mode' => env('LAXMI_MODE', env('EPAY_MODE', 'sandbox')),
            'access_key' => env('LAXMI_ACCESS_KEY'),
            'profile_id' => env('LAXMI_PROFILE_ID'),
            'secret_key' => env('LAXMI_SECRET_KEY'),
            // Optional REST API credentials for server-side verification (Transaction Search)
            'merchant_id' => env('LAXMI_MERCHANT_ID'),
            'rest_key_id' => env('LAXMI_REST_KEY_ID'),
            'rest_shared_secret' => env('LAXMI_REST_SHARED_SECRET'),
            'rest_auth' => env('LAXMI_REST_AUTH', 'jwt'),   // http_signature (deprecated by Cybersource March 2027) | jwt
            'webhook_url' => env('LAXMI_WEBHOOK_URL'),                 // Merchant POST URL; defaults to /epay/webhook/{instance}, false to omit
        ],
        'ebl' => [
            'driver' => 'cybersource',
            'acquirer' => 'Everest Bank',
            'mode' => env('EBL_MODE', env('EPAY_MODE', 'sandbox')),
            'access_key' => env('EBL_ACCESS_KEY'),
            'profile_id' => env('EBL_PROFILE_ID'),
            'secret_key' => env('EBL_SECRET_KEY'),
            // Optional REST API credentials for server-side verification (Transaction Search)
            'merchant_id' => env('EBL_MERCHANT_ID'),
            'rest_key_id' => env('EBL_REST_KEY_ID'),
            'rest_shared_secret' => env('EBL_REST_SHARED_SECRET'),
            'rest_auth' => env('EBL_REST_AUTH', 'jwt'),   // http_signature (deprecated by Cybersource March 2027) | jwt
            'webhook_url' => env('EBL_WEBHOOK_URL'),                 // Merchant POST URL; defaults to /epay/webhook/{instance}, false to omit
        ],

        /*
        |------------------------------------------------------------------
        | Cards — other networks / aggregators
        |------------------------------------------------------------------
        */

        'sct' => [
            'driver' => 'sct',
            'mode' => env('SCT_MODE', env('EPAY_MODE', 'sandbox')),
            'merchant_id' => env('SCT_MERCHANT_ID'),
            'secret_key' => env('SCT_SECRET_KEY'),
            'return_url' => env('SCT_RETURN_URL'),
        ],

        'nps' => [
            'driver' => 'nps',
            'mode' => env('NPS_MODE', env('EPAY_MODE', 'sandbox')),
            'merchant_id' => env('NPS_MERCHANT_ID'),
            'merchant_name' => env('NPS_MERCHANT_NAME'),
            'api_username' => env('NPS_API_USERNAME'),
            'api_password' => env('NPS_API_PASSWORD'),
            'secret_key' => env('NPS_SECRET_KEY'),
            'return_url' => env('NPS_RETURN_URL'),
            // The live API host is not public (api.nepalpayment.com does not resolve). Set the
            // hosts from your OnePG integration guide here when going live.
            'endpoint_override' => array_filter([
                'api' => env('NPS_API_BASE'),
                'gateway' => env('NPS_GATEWAY_URL'),
            ]),
        ],

        /*
        |------------------------------------------------------------------
        | Testing
        |------------------------------------------------------------------
        */

        'fake' => ['driver' => 'fake'],
        'log' => ['driver' => 'log'],
    ],
];
