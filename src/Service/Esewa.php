<?php

namespace Anil\EPay\Service;

use App\Contracts\KhaltiInterface;
use App\Exceptions\KhaltiException;
use Exception;
use Illuminate\Support\Facades\Http;

class Esewa implements KhaltiInterface
{
    /**
     * Initiates a transaction with Khalti.
     *
     * @return array The response from the Khalti API.
     *
     * @throws KhaltiException If an error occurs during the initiation process.
     */
    public function initiateTransaction(int|float|array $amount, string $purchaseOrderId, string $purchaseOrderName, array $customerInfo): array
    {

        try {
            $data = Http::withHeaders([
                'Authorization' => 'key '.config('khalti.secret_key'),
            ])->post(config('khalti.initiate_url'), [
                'return_url' => config('khalti.return_url'),
                'website_url' => config('khalti.website_url'),
                'amount' => $amount,
                'purchase_order_id' => $purchaseOrderId,
                'purchase_order_name' => $purchaseOrderName,
                'customer_info' => $customerInfo,
            ]);

            return json_decode($data->body(), true);
        } catch (Exception $exception) {

            throw new KhaltiException($exception);
        }

    }

    /**
     * Verifies a transaction with Khalti.
     *
     * @return array The response from the Khalti API.
     *
     * @throws KhaltiException If an error occurs during the verification process.
     */
    public function verifyTransaction(string $token, int|float $amount): array
    {
        try {
            $response = Http::withHeaders([
                'Authorization' => config('khalti.secret_key'),
            ])->post(config('khalti.verify_url'), [
                'token' => $token,
                'amount' => $amount,
            ]);

            return json_decode($response->body(), true);
        } catch (Exception $exception) {

            throw new KhaltiException($exception->getMessage());
        }

    }

    /**
     * Gets the merchant transaction from Khalti.
     *
     * @throws KhaltiException If an error occurs during the merchant transaction process.
     */
    public function merchantTransaction(): array
    {
        try {
            $response = Http::withHeaders([
                'Authorization' => config('khalti.secret_key'),
            ])
                ->get(config('khalti.merchant_transaction_url'));

            return json_decode($response->body(), true);
        } catch (Exception $exception) {

            throw new KhaltiException($exception->getMessage());
        }

    }

    /**
     * Gets the transaction detail from Khalti.
     *
     *
     * @throws KhaltiException If an error occurs during the transaction detail process.
     */
    public function transactionDetail($idx): array
    {
        try {
            $response = Http::withHeaders([
                'Authorization' => config('khalti.secret_key'),
            ])
                ->get(config('khalti.merchant_transaction_url').$idx);

            return json_decode($response->body(), true);
        } catch (Exception $exception) {

            throw new KhaltiException($exception->getMessage());
        }

    }

    /**
     * Checks the payment status of a transaction with Khalti.
     *
     * @return array The response from the Khalti API.
     *
     * @throws KhaltiException If an error occurs during the status check process.
     */
    public function paymentStatus($token, $amount): array
    {
        try {

            $response = Http::withHeaders([
                'Authorization' => config('khalti.secret_key'),
            ])
                ->post(config('khalti.payment_status_url'), [
                    'token' => $token,
                    'amount' => $amount,
                ]);

            return json_decode($response->body(), true);
        } catch (Exception $exception) {

            throw new KhaltiException($exception->getMessage());
        }

    }
}
