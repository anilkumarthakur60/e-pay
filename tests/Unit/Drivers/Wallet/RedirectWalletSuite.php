<?php

/**
 * Shared Pest suite for the AbstractRedirectWalletDriver subclasses.
 * Each {Driver}Test.php requires this file and calls redirectWalletSuite() with its provider spec.
 */

use Anil\EPay\Drivers\Wallet\AbstractRedirectWalletDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\AmountMismatchException;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\GatewayException;
use Anil\EPay\Exceptions\InvalidSignatureException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

if (! function_exists('redirectWallet')) {
    function redirectWallet(string $driver, array $overrides = []): AbstractRedirectWalletDriver
    {
        test()->configureDriver($driver, array_merge(['merchant_id' => 'M-100', 'secret_key' => 'wallet-secret', 'mode' => 'sandbox'], $overrides));

        return app(EPayManager::class)->driver($driver);
    }

    function redirectWalletRequest(string $reference): PaymentRequest
    {
        return new PaymentRequest(amount: Money::rupees(100), reference: $reference, description: 'Test order', taxAmount: Money::rupees(10));
    }

    /**
     * @param array{
     *   driver: string, class: class-string, provider: Provider,
     *   initiate: string, status: string, live_initiate: string,
     *   initiate_response: array, status_response: callable(string $status, string|int $amount): array,
     *   assert_initiate: callable(Request): bool, assert_status: callable(Request): bool,
     *   callback: array, callback_signed: bool, callback_signature?: callable(array): string,
     *   wrong_amount: string|int, statuses: array<string, PaymentStatus>
     * } $spec
     */
    function redirectWalletSuite(array $spec): void
    {
        $driver = $spec['driver'];
        $reference = 'ORDER-'.strtoupper($driver).'-1';
        $sigField = $spec['callback_signature_field'] ?? 'signature';

        it('resolves from the manager with the right provider and config', function () use ($spec, $driver) {
            $gateway = redirectWallet($driver);
            expect($gateway)->toBeInstanceOf($spec['class'])
                ->and($gateway)->toBeInstanceOf(AbstractRedirectWalletDriver::class)
                ->and($gateway->name())->toBe($spec['provider'])
                ->and($gateway->requiredConfig())->toBe(['merchant_id', 'secret_key']);
        });

        it('throws ConfigurationException when merchant_id or secret_key is missing', function () use ($driver) {
            redirectWallet($driver, ['secret_key' => null]);
        })->throws(ConfigurationException::class, 'secret_key');

        it('initiates with a signed POST and returns the redirect URL', function () use ($spec, $driver, $reference) {
            Http::fake([$spec['initiate'] => Http::response($spec['initiate_response'])]);

            $redirect = redirectWallet($driver)->initiate(redirectWalletRequest($reference));

            expect($redirect->method)->toBe('GET')
                ->and($redirect->url)->toBe('https://wallet.test/pay/XYZ')
                ->and($redirect->reference)->toBe($reference)
                ->and($redirect->providerReference)->toBe('W-TXN-1');

            Http::assertSent(fn (Request $r) => $r->url() === $spec['initiate'] && $r->method() === 'POST' && ($spec['assert_initiate'])($r));
        });

        it('uses the live initiate endpoint in live mode', function () use ($spec, $driver, $reference) {
            Http::fake([$spec['live_initiate'] => Http::response($spec['initiate_response'])]);

            redirectWallet($driver, ['mode' => 'live', 'allow_live' => true])->initiate(redirectWalletRequest($reference));

            Http::assertSent(fn (Request $r) => $r->url() === $spec['live_initiate']);
        });

        it('throws GatewayException when initiate returns no redirect URL', function () use ($spec, $driver, $reference) {
            Http::fake([$spec['initiate'] => Http::response(['message' => 'Invalid merchant'], 400)]);

            redirectWallet($driver)->initiate(redirectWalletRequest($reference));
        })->throws(GatewayException::class);

        it('parses the return callback as an unverified hint', function () use ($spec, $driver, $reference, $sigField) {
            $payload = $spec['callback'];
            if ($spec['callback_signed']) {
                $payload[$sigField] = ($spec['callback_signature'])($payload);
            }

            $gateway = redirectWallet($driver);
            $result = $gateway->handleCallback($payload);

            expect($result->status)->toBe(PaymentStatus::Completed)
                ->and($result->verified)->toBeFalse()
                ->and($result->reference)->toBe($reference)
                ->and($result->amount?->paisa)->toBe(11000)
                ->and($gateway->referenceFromCallback($payload))->toBe($reference)
                ->and($gateway->referenceFromCallback([]))->toBeNull()
                ->and($gateway->handleCallback([])->status)->toBe(PaymentStatus::Pending);
        });

        if ($spec['callback_signed']) {
            it('throws InvalidSignatureException on a tampered callback', function () use ($spec, $driver, $sigField) {
                $payload = $spec['callback'];
                $payload[$sigField] = ($spec['callback_signature'])($payload);
                $payload['amount'] = '999.00';

                redirectWallet($driver)->handleCallback($payload);
            })->throws(InvalidSignatureException::class);
        }

        it('verifies with a signed status POST', function () use ($spec, $driver, $reference) {
            Http::fake([$spec['status'] => Http::response(($spec['status_response'])('SUCCESS', $spec['paid_amount']))]);

            $result = redirectWallet($driver)->verify($reference, Money::rupees(110));

            expect($result->status)->toBe(PaymentStatus::Completed)
                ->and($result->verified)->toBeTrue()
                ->and($result->reference)->toBe($reference)
                ->and($result->providerReference)->toBe('W-TXN-1')
                ->and($result->amount->paisa)->toBe(11000)
                ->and($result->paidAt)->not->toBeNull();

            Http::assertSent(fn (Request $r) => $r->url() === $spec['status'] && $r->method() === 'POST' && ($spec['assert_status'])($r));
        });

        it('maps every native status', function (string $native, PaymentStatus $expected) use ($spec, $driver, $reference) {
            Http::fake([$spec['status'] => Http::response(($spec['status_response'])($native, $spec['paid_amount']))]);

            $result = redirectWallet($driver)->verify($reference, Money::rupees(110));

            expect($result->status)->toBe($expected)->and($result->verified)->toBeTrue();
        })->with(array_map(null, array_keys($spec['statuses']), array_values($spec['statuses'])));

        it('throws AmountMismatchException when the paid amount differs', function () use ($spec, $driver, $reference) {
            Http::fake([$spec['status'] => Http::response(($spec['status_response'])('SUCCESS', $spec['wrong_amount']))]);

            redirectWallet($driver)->verify($reference, Money::rupees(110));
        })->throws(AmountMismatchException::class);

        it('returns NOT_FOUND on a 404 status response', function () use ($spec, $driver, $reference) {
            Http::fake([$spec['status'] => Http::response(['message' => 'not found'], 404)]);

            expect(redirectWallet($driver)->verify($reference)->status)->toBe(PaymentStatus::NotFound);
        });

        it('throws GatewayException when the status response is unusable', function () use ($spec, $driver, $reference) {
            Http::fake([$spec['status'] => Http::response('<html>', 500)]);

            redirectWallet($driver)->verify($reference);
        })->throws(GatewayException::class);
    }
}
