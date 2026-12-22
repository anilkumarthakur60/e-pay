<?php

namespace Anil\EPay\Testing;

use Anil\EPay\Contracts\PaymentGateway;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\Enums\Provider;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;

abstract class PaymentGatewayContract extends TestCase
{
    abstract protected function gateway(): PaymentGateway;

    abstract protected function paymentRequest(string $reference): PaymentRequest;

    public function test_initiate_and_verify_contract(): void
    {
        $gateway = $this->gateway();
        $request = $this->paymentRequest('EPAY-CONTRACT-'.substr(str_replace('-', '', (string) Str::uuid()), 0, 12));
        $redirect = $gateway->initiate($request);

        $this->assertSame($request->reference, $redirect->reference);
        $this->assertSame($gateway->name() instanceof Provider
            ? $gateway->name()->value
            : (string) $gateway->name(), $gateway->metadata()['key']);
        $this->assertContains($gateway->metadata()['channel'], ['wallet', 'bank', 'card', 'testing', 'custom']);
    }

    public function test_reference_from_callback_contract(): void
    {
        $gateway = $this->gateway();

        $this->assertTrue(
            $gateway->referenceFromCallback(['reference' => 'EPAY-CONTRACT']) === 'EPAY-CONTRACT'
            || $gateway->referenceFromCallback(['reference' => 'EPAY-CONTRACT']) === null,
        );
    }
}
