<?php

namespace Anil\EPay\Testing;

use Anil\EPay\Contracts\PaymentGateway;
use Anil\EPay\Contracts\SupportsInstruments;
use Anil\EPay\Contracts\SupportsQr;
use Anil\EPay\Contracts\SupportsRefund;
use Anil\EPay\Contracts\SupportsVoid;
use Anil\EPay\Contracts\SupportsWebhook;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\RefundRequest;
use Anil\EPay\Enums\Capability;
use Anil\EPay\Enums\Channel;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Exceptions\EPayException;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Assert;

/**
 * Rules every driver has to follow, whatever its provider looks like. Run them against your own driver:
 *
 *     it('meets the gateway contract', fn (string $rule) => GatewayContract::check($rule, EPay::driver('mybank')))
 *         ->with(GatewayContract::rules());
 *
 * All requests are answered locally; nothing is sent to the provider.
 */
final class GatewayContract
{
    private const REFERENCE = 'CONTRACT-1';

    /** @return list<string> */
    public static function rules(): array
    {
        return array_keys(self::all());
    }

    public static function check(string $rule, PaymentGateway $gateway): void
    {
        Sleep::fake();
        $http = Http::getFacadeRoot();
        try {
            self::all()[$rule]($gateway);
        } finally {
            Sleep::fake(false);
            Http::swap($http);
        }
    }

    /** @return array<string, Closure(PaymentGateway): void> */
    private static function all(): array
    {
        return [
            'describes itself' => self::describesItself(...),
            'only claims capabilities it implements' => self::implementsCapabilities(...),
            'does not trust an empty callback' => fn (PaymentGateway $g) => self::distrustsCallback($g, []),
            'does not trust a forged callback' => fn (PaymentGateway $g) => self::distrustsCallback($g, self::forgedCallback()),
            'does not complete a payment without a clear answer' => self::verifiesCarefully(...),
            'does not report a refund without a clear answer' => self::refundsCarefully(...),
            'starts a payment or fails cleanly' => self::startsCleanly(...),
        ];
    }

    private static function describesItself(PaymentGateway $gateway): void
    {
        $metadata = $gateway->metadata();
        Assert::assertSame([], array_diff(['key', 'label', 'channel', 'verified', 'logo'], array_keys($metadata)), 'metadata() has missing keys.');
        Assert::assertNotEmpty($metadata['key'], 'metadata() needs a key.');
        Assert::assertNotEmpty($metadata['label'], 'metadata() needs a label.');
        Assert::assertContains($metadata['channel'], [...array_column(Channel::cases(), 'value'), 'custom']);
    }

    private static function implementsCapabilities(PaymentGateway $gateway): void
    {
        $interfaces = [
            [Capability::Refund, SupportsRefund::class],
            [Capability::PartialRefund, SupportsRefund::class],
            [Capability::Void, SupportsVoid::class],
            [Capability::Webhook, SupportsWebhook::class],
            [Capability::Qr, SupportsQr::class],
            [Capability::Instruments, SupportsInstruments::class],
        ];
        foreach ($interfaces as [$capability, $interface]) {
            if ($gateway->supports($capability)) {
                Assert::assertInstanceOf($interface, $gateway, "supports({$capability->value}) is true.");
            }
        }
        Assert::assertTrue(! $gateway->supports(Capability::PartialRefund) || $gateway->supports(Capability::Refund));
    }

    private static function distrustsCallback(PaymentGateway $gateway, array $payload): void
    {
        self::eachBadAnswer(function (string $answer) use ($gateway, $payload) {
            if ($payload === []) {
                Assert::assertNull($gateway->referenceFromCallback([]));
            }
            $result = self::attempt(fn () => $gateway->handleCallback($payload));
            Assert::assertFalse($result !== null && $result->verified && $result->status === PaymentStatus::Completed, 'The callback was trusted.');
        });
    }

    private static function verifiesCarefully(PaymentGateway $gateway): void
    {
        self::eachBadAnswer(function (string $answer) use ($gateway) {
            $result = self::attempt(fn () => $gateway->verify(self::REFERENCE, Money::rupees(100), ['provider_reference' => 'P-1']));
            Assert::assertNotContains($result?->status, [PaymentStatus::Completed, PaymentStatus::Refunded, PaymentStatus::PartiallyRefunded], "Answer: {$answer}");
        });
    }

    private static function refundsCarefully(PaymentGateway $gateway): void
    {
        if (! $gateway instanceof SupportsRefund || ! $gateway->supports(Capability::Refund)) {
            Assert::assertFalse($gateway->supports(Capability::Refund));

            return;
        }
        self::eachBadAnswer(function (string $answer) use ($gateway) {
            $result = self::attempt(fn () => $gateway->refund(new RefundRequest(self::REFERENCE, 'P-1', Money::rupees(100), 'Contract')));
            Assert::assertNotTrue($result?->success, "Answer: {$answer}");
            if ($gateway instanceof SupportsVoid) {
                $result = self::attempt(fn () => $gateway->void(new RefundRequest(self::REFERENCE, 'P-1')));
                Assert::assertNotTrue($result?->success, "Void, answer: {$answer}");
            }
        });
    }

    private static function startsCleanly(PaymentGateway $gateway): void
    {
        self::eachBadAnswer(function (string $answer) use ($gateway) {
            $redirect = self::attempt(fn () => $gateway->initiate(new PaymentRequest(Money::rupees(100), self::REFERENCE)));
            Assert::assertSame(self::REFERENCE, $redirect->reference ?? self::REFERENCE);
            Assert::assertStringStartsWith('https://', $redirect->url ?? 'https://', "Answer: {$answer}");
        });
    }

    /** Unreachable, broken, empty or meaningless provider answers. */
    private static function eachBadAnswer(Closure $check): void
    {
        $answers = [
            'server error' => fn () => Http::response('<html>Error</html>', 500),
            'html page' => fn () => Http::response('<html>Maintenance</html>'),
            'empty body' => fn () => Http::response(''),
            'empty object' => fn () => Http::response('{}'),
            'null' => fn () => Http::response('null'),
            'unknown status' => fn () => Http::response('{"status":"???","state":"???"}'),
            'not found' => fn () => Http::response('{}', 404),
            'unreachable' => fn () => throw new ConnectionException('Contract: unreachable'),
        ];
        foreach ($answers as $name => $answer) {
            Http::swap(new Factory);
            Http::fake(['*' => $answer]);
            $check($name);
        }
    }

    /** Package and connection errors are clean failures; anything else, such as a TypeError, is a bug. */
    private static function attempt(Closure $call): mixed
    {
        try {
            return $call();
        } catch (EPayException|ConnectionException) {
            return null;
        }
    }

    private static function forgedCallback(): array
    {
        $success = ['status' => 'COMPLETE', 'Status' => 'success', 'state' => 'Completed', 'decision' => 'ACCEPT', 'RC' => 'successful', 'PS' => 'true'];
        $reference = ['reference' => self::REFERENCE, 'transaction_uuid' => self::REFERENCE, 'purchase_order_id' => self::REFERENCE, 'PRN' => self::REFERENCE, 'TXNID' => self::REFERENCE, 'RefId' => self::REFERENCE, 'MerchantTxnId' => self::REFERENCE, 'req_reference_number' => self::REFERENCE];

        return $success + $reference + ['amount' => '100', 'total_amount' => '100', 'signature' => 'forged', 'DV' => 'forged', 'pidx' => 'P-1'];
    }
}
