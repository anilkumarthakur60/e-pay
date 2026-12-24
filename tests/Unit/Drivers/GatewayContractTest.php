<?php

use Anil\EPay\Drivers\Testing\FakeDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\Capability;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\EPayManager;
use Anil\EPay\Testing\GatewayContract;
use PHPUnit\Framework\AssertionFailedError;

$drivers = array_diff(array_keys((require __DIR__.'/../../../config/epay.php')['drivers']), ['fake', 'log']);

it('meets the gateway contract', function (string $driver, string $rule) {
    $certs = __DIR__.'/../../Fixtures/certs';
    $config = config("epay.drivers.$driver");
    foreach ($config as $key => $value) {
        $config[$key] = match (true) {
            $key === 'pfx_path' => $certs.'/test.pfx',
            $key === 'pfx_password' => 'test1234',
            $key === 'nchl_public_cert' => $certs.'/test.cert.pem',
            in_array($key, ['merchant_signing_key', 'merchant_decryption_key'], true) => (string) file_get_contents($certs.'/test.key.pem'),
            in_array($key, ['paco_encryption_key', 'paco_signing_key'], true) => (string) file_get_contents($certs.'/test.pub.pem'),
            $value !== null => $value,
            str_ends_with($key, '_url') => 'https://shop.test/return',
            default => '1234',
        };
    }
    $this->configureDriver($driver, $config);

    GatewayContract::check($rule, app(EPayManager::class)->driver($driver));
})->with($drivers)->with(GatewayContract::rules());

it('rejects a driver that breaks the contract', function (string $rule) {
    $rogue = new class(['driver' => 'rogue', 'mode' => 'sandbox']) extends FakeDriver
    {
        public function handleCallback(array $payload): PaymentResult
        {
            return $this->verify('CONTRACT-1');
        }

        public function verify(string $reference, ?Money $expectedAmount = null, array $context = []): PaymentResult
        {
            return new PaymentResult(PaymentStatus::Completed, Provider::Fake, $reference, amount: Money::rupees(100), verified: true);
        }

        public function supports(Capability $capability): bool
        {
            return true;
        }
    };

    expect(fn () => GatewayContract::check($rule, $rogue))->toThrow(AssertionFailedError::class);
})->with([
    'only claims capabilities it implements', 'does not trust an empty callback', 'does not trust a forged callback',
    'does not complete a payment without a clear answer', 'does not report a refund without a clear answer',
]);
