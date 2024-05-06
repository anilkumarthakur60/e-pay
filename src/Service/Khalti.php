<?php

namespace Anil\EPay\Service;

use Anil\EPay\Contracts\KhaltiInterface;
use Anil\EPay\Exceptions\KhaltiException;
use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Traits\Macroable;

class Khalti implements KhaltiInterface
{
    use Macroable;

    /**
     * @return array The response from the Khalti API.
     *
     * @throws KhaltiException If an error occurs during the initiation process.
     */
    public function initiateTransaction(
        int|float $amount,
        string $purchaseOrderId,
        string $purchaseOrderName,
        array $customerInfo,
        array $amountBreakdown = [],
        array $productDetails = []
    ): array {
        try {
            $this->initiateTransactionConfig();
            $response = Http::withHeaders([
                'Authorization' => 'key '.config('khalti.secret_key'),
            ])->post(config('khalti.initiate_url'), [
                'return_url' => config('khalti.return_url'),
                'website_url' => config('khalti.website_url'),
                'amount' => $amount,
                'purchase_order_id' => $purchaseOrderId,
                'purchase_order_name' => $purchaseOrderName,
                'customer_info' => $customerInfo,
                'amount_breakdown' => $amountBreakdown,
                'merchant_name' => config('khalti.merchant_name'),
                'merchant_extra' => config('khalti.merchant_extra'),
            ]);
            $decodedResponse = json_decode($response->body(), true);
            $this->checkResponse($decodedResponse);

            return $decodedResponse;
        } catch (Exception $exception) {
            throw new KhaltiException($exception);
        }
    }

    /**
     * Verifies a transaction with Khalti
     *
     * @return array The response from the Khalti API.
     *
     * @throws KhaltiException If an error occurs during the verification process.
     */
    public function verifyTransaction(string $pidx): array
    {
        try {
            $response = Http::withHeaders([
                'Authorization' => 'key '.config('khalti.secret_key'),
            ])->post(config('khalti.verify_url'), [
                'pidx' => $pidx,
            ]);

            return json_decode($response->body(), true);
        } catch (Exception $exception) {
            throw new KhaltiException($exception->getMessage());
        }
    }

    /**
     * @throws KhaltiException
     */
    private function checkResponse($response): void
    {
        if (isset($response['error_key']) && $response['error_key'] === 'validation_error') {
            if (isset($response['return_url'])) {
                throw KhaltiException::initiateResponseReturnUrlError($response);
            }
            if (isset($response['website_url'])) {
                throw KhaltiException::initiateResponseWebsiteUrlError($response);
            }
            if (isset($response['amount'])) {
                throw KhaltiException::initiateResponseAmountError($response);
            }
            if (isset($response['purchase_order_id'])) {
                throw KhaltiException::initiateResponsePurchaseOrderIdError($response);
            }
            if (isset($response['purchase_order_name'])) {
                throw KhaltiException::initiateResponsePurchaseOrderNameError($response);
            }
        }
    }

    /**
     * @throws KhaltiException
     */
    public function initiateTransactionConfig(): void
    {
        $this->checkSecretKey();
        $this->checkInitiateUrl();
        $this->checkReturnUrl();
        $this->checkWebsiteUrl();
    }

    /**
     * @throws KhaltiException
     */
    private function checkSecretKey(): void
    {
        if (config('khalti.secret_key') === null) {
            throw KhaltiException::configSecretKeyBlank();
        }
    }

    /**
     * @throws KhaltiException
     */
    private function checkInitiateUrl(): void
    {
        if (config('khalti.initiate_url') === null) {
            throw KhaltiException::configInitiateUrlBlank();
        }
    }

    /**
     * @throws KhaltiException
     */
    private function checkReturnUrl(): void
    {
        if (config('khalti.return_url') === null) {
            throw KhaltiException::configReturnUrlBlank();
        }
    }

    /**
     * @throws KhaltiException
     */
    private function checkWebsiteUrl(): void
    {
        if (config('khalti.website_url') === null) {
            throw KhaltiException::configWebsiteUrlBlank();
        }
    }
}
