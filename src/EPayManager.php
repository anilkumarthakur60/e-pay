<?php

namespace Anil\EPay;

use Anil\EPay\Contracts\PaymentGateway;
use Anil\EPay\Drivers\Testing\FakeDriver;
use Anil\EPay\Drivers\Testing\LogDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRedirect;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\Provider;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Support\TransactionRecorder;
use Closure;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use PHPUnit\Framework\Assert;

/**
 * Resolves named driver instances from config('epay.drivers').
 *
 * A config entry's key is the instance name (e.g. "nicasia"); its "driver" value
 * selects the implementation (e.g. "cybersource"). When "driver" is omitted the
 * key itself is used, so "esewa" => ['driver' => 'esewa'] and "esewa" => [] are equal.
 */
class EPayManager
{
    /** @var array<string, class-string<PaymentGateway>> */
    protected array $drivers = [
        'fake' => FakeDriver::class,
        'log' => LogDriver::class,
    ];

    /** @var array<string, Closure> */
    protected array $customCreators = [];

    /** @var array<string, PaymentGateway> */
    protected array $instances = [];

    protected bool $faked = false;

    public function __construct(
        protected Container $app,
        protected array $config,
    ) {}

    // --------------------------------------------------------------- resolution

    public function driver(string|Provider|null $name = null): PaymentGateway
    {
        $name = $name instanceof Provider ? $name->value : ($name ?? $this->getDefaultDriver());

        if ($this->faked) {
            return $this->instances['__fake'] ??= $this->build('fake', ['driver' => 'fake', '_name' => 'fake']);
        }

        return $this->instances[$name] ??= $this->resolve($name);
    }

    public function for(Provider $provider): PaymentGateway
    {
        return $this->driver($provider);
    }

    public function getDefaultDriver(): string
    {
        return (string) ($this->config['default'] ?? 'esewa');
    }

    protected function resolve(string $name): PaymentGateway
    {
        $cfg = $this->config['drivers'][$name] ?? null;
        if ($cfg === null) {
            // Allow using a bare implementation name without a config entry only for testing drivers.
            if (in_array($name, ['fake', 'log'], true)) {
                $cfg = [];
            } else {
                throw ConfigurationException::unknownDriver($name);
            }
        }
        $cfg = $this->normalize($name, $cfg);

        return $this->build($cfg['driver'], $cfg);
    }

    protected function normalize(string $name, array $cfg): array
    {
        $cfg['driver'] = $cfg['driver'] ?? $name;
        $cfg['_name'] = $name;
        $cfg['mode'] = $cfg['mode'] ?? $this->config['mode'] ?? 'sandbox';

        // "uses" lets an instance inherit another instance's credentials (e.g. nepalpayqr uses npi).
        if (! empty($cfg['uses']) && isset($this->config['drivers'][$cfg['uses']])) {
            $parent = $this->config['drivers'][$cfg['uses']];
            unset($parent['driver']);
            $cfg = array_replace($parent, $cfg);
        }

        return $cfg;
    }

    protected function build(string $driver, array $cfg): PaymentGateway
    {
        if (isset($this->customCreators[$driver])) {
            return ($this->customCreators[$driver])($this->app, $cfg, $this->config);
        }
        $class = $this->drivers[$driver] ?? throw new InvalidArgumentException("Unsupported payment driver [{$driver}].");

        return new $class($cfg, $this->config);
    }

    // --------------------------------------------------------------- high-level API

    /**
     * Initiate a payment AND record it (transaction row + PaymentInitiated event).
     * This is the recommended entry point for applications.
     *
     * @param  mixed  $payable  optional Eloquent model to attach (order, invoice ...)
     */
    public function checkout(PaymentRequest $request, string|Provider|null $driver = null, mixed $payable = null): PaymentRedirect
    {
        $name = $driver instanceof Provider ? $driver->value : ($driver ?? $this->getDefaultDriver());
        $gateway = $this->driver($name);
        $redirect = $gateway->initiate($request);
        $this->recorder()->recordInitiated($this->faked ? 'fake' : $name, $gateway, $request, $redirect->providerReference, $payable);

        return $redirect;
    }

    /**
     * Verify a payment with the provider and persist the outcome (events fire once per transition).
     * Uses the stored transaction to supply the expected amount and provider reference.
     */
    public function confirm(string $reference, string|Provider|null $driver = null, array $context = []): PaymentResult
    {
        $tx = $this->recorder()->enabled() ? Transaction::reference($reference)->first() : null;
        $name = $driver instanceof Provider ? $driver->value : ($driver ?? $tx->driver ?? $this->getDefaultDriver());
        $gateway = $this->driver($name);

        $expected = $context['expected_amount'] ?? $tx?->money();
        $context += ['provider_reference' => $tx?->provider_reference];

        $result = $gateway->verify($reference, $expected instanceof Money ? $expected : null, $context);
        $this->recorder()->recordResult($result, $name);

        return $result;
    }

    public function recorder(): TransactionRecorder
    {
        return $this->app->make(TransactionRecorder::class);
    }

    // --------------------------------------------------------------- registration

    /** Register an implementation class under a driver key. */
    public function register(string $driver, string $class): static
    {
        $this->drivers[$driver] = $class;

        return $this;
    }

    /** Register a closure creator: fn(Container $app, array $driverConfig, array $globalConfig): PaymentGateway */
    public function extend(string $driver, Closure $creator): static
    {
        $this->customCreators[$driver] = $creator;

        return $this;
    }

    /** @return array<string, class-string<PaymentGateway>> */
    public function registered(): array
    {
        return $this->drivers;
    }

    /** All configured instance names. */
    public function configured(): array
    {
        return array_keys($this->config['drivers'] ?? []);
    }

    public function has(string $name): bool
    {
        return isset($this->config['drivers'][$name]) || in_array($name, ['fake', 'log'], true);
    }

    public function forget(?string $name = null): static
    {
        if ($name === null) {
            $this->instances = [];
        } else {
            unset($this->instances[$name]);
        }

        return $this;
    }

    // --------------------------------------------------------------- testing

    /** Route every driver() call to the FakeDriver. */
    public function fake(): FakeDriver
    {
        $this->faked = true;
        FakeDriver::reset();
        $this->forget();
        $driver = $this->driver();
        if (! $driver instanceof FakeDriver) {
            throw new \LogicException('Fake driver could not be resolved.');
        }

        return $driver;
    }

    public function isFaked(): bool
    {
        return $this->faked;
    }

    public function assertInitiated(string $reference, ?Closure $callback = null): void
    {
        Assert::assertArrayHasKey($reference, FakeDriver::$initiated, "Payment [{$reference}] was not initiated.");
        if ($callback) {
            Assert::assertTrue((bool) $callback(FakeDriver::$initiated[$reference]), "Payment [{$reference}] did not match the expected request.");
        }
    }

    public function assertNothingInitiated(): void
    {
        Assert::assertSame([], FakeDriver::$initiated, 'Expected no payments to be initiated, but '.count(FakeDriver::$initiated).' were.');
    }

    // --------------------------------------------------------------- passthrough

    public function __call(string $method, array $parameters): mixed
    {
        return $this->driver()->$method(...$parameters);
    }
}
