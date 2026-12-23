<?php

namespace Anil\EPay;

use Anil\EPay\Contracts\PaymentGateway;
use Anil\EPay\Contracts\SupportsQr;
use Anil\EPay\Contracts\SupportsRefund;
use Anil\EPay\Drivers\AbstractDriver;
use Anil\EPay\Drivers\Testing\FakeDriver;
use Anil\EPay\Drivers\Testing\LogDriver;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentRedirect;
use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\DTO\QrPayload;
use Anil\EPay\DTO\RefundRequest;
use Anil\EPay\DTO\RefundResult;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\Enums\RefundStatus;
use Anil\EPay\Events\RefundFailed;
use Anil\EPay\Events\RefundProcessed;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Exceptions\GatewayException;
use Anil\EPay\Exceptions\ReferenceAlreadyUsedException;
use Anil\EPay\Exceptions\TransactionNotFoundException;
use Anil\EPay\Exceptions\UnsupportedOperationException;
use Anil\EPay\Models\Refund;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Support\Redactor;
use Anil\EPay\Support\ReferenceGenerator;
use Anil\EPay\Support\TransactionRecorder;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use Throwable;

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
        $this->assertAllowed($name, $cfg);

        return $this->build($cfg['driver'], $cfg);
    }

    /** Every route to a driver passes here, so renaming an instance or using runtime credentials cannot skip it. */
    protected function assertAllowed(string $name, array $cfg): void
    {
        if ($cfg['allow_live'] ?? false) {
            return;
        }
        $live = $cfg['mode'] === 'live';

        if (in_array($cfg['driver'], ['fake', 'log'], true)) {
            if ($this->app->environment('production') || ($live && ! $this->app->environment(['local', 'testing']))) {
                throw ConfigurationException::testingDriverInLive($name);
            }

            return;
        }

        // Drivers the application registered under its own key are the application's responsibility.
        $provider = Provider::tryFrom($cfg['driver']);
        if ($live && $provider && ! $provider->isVerifiedFor($name)) {
            throw ConfigurationException::unverifiedDriverInLive($name);
        }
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
        $this->assertAcceptable($request, $gateway, $name);
        $tx = $this->recorder()->recordInitiated($this->faked ? 'fake' : $name, $gateway, $request, null, $payable);
        $redirect = $gateway->initiate($request);

        if ($tx) {
            $tx->provider_reference = $redirect->providerReference;
            $tx->expires_at = $redirect->expiresAt;
            $tx->meta = array_merge($tx->meta ?? [], $redirect->meta);
            $tx->save();
        }

        return $redirect;
    }

    /** A new unique reference that the driver accepts, optionally starting with your own prefix. */
    public function newReference(string|Provider|null $driver = null, string $prefix = ''): string
    {
        return ReferenceGenerator::for($this->providerKey($this->driver($driver)), $prefix);
    }

    /** Refuse a payment the provider would reject, before anything is stored or sent. */
    protected function assertAcceptable(PaymentRequest $request, PaymentGateway $gateway, string $name): void
    {
        if ($this->recorder()->enabled() && Transaction::reference($request->reference)->exists()) {
            throw ReferenceAlreadyUsedException::for($request->reference);
        }
        ReferenceGenerator::validate($request->reference, $this->providerKey($gateway));
        $this->assertAmountAllowed($request->totalAmount(), $gateway, $name);
    }

    protected function assertAmountAllowed(Money $amount, PaymentGateway $gateway, string $name): void
    {
        $config = $this->config['drivers'][$name] ?? [];
        if (! in_array($amount->currency, $config['currencies'] ?? ['NPR'], true)) {
            throw new InvalidArgumentException("Currency [{$amount->currency}] is not supported by [{$name}].");
        }
        [$min, $max] = $gateway instanceof AbstractDriver ? $gateway->amountLimits() : [null, null];
        $min = $config['min_amount_paisa'] ?? $min;
        $max = $config['max_amount_paisa'] ?? $max;
        if ($min !== null && $amount->paisa < (int) $min) {
            throw new InvalidArgumentException("The smallest [{$name}] payment is Rs ".Money::paisa((int) $min)->toDecimalString().'.');
        }
        if ($max !== null && $amount->paisa > (int) $max) {
            throw new InvalidArgumentException("The largest [{$name}] payment is Rs ".Money::paisa((int) $max)->toDecimalString().'.');
        }
    }

    protected function providerKey(PaymentGateway $gateway): string
    {
        $name = $gateway->name();

        return $name instanceof Provider ? $name->value : (string) $name;
    }

    /**
     * Verify a payment with the provider and persist the outcome (events fire once per transition).
     * Uses the stored transaction to supply the expected amount and provider reference.
     */
    public function confirm(string $reference, string|Provider|null $driver = null, array $context = []): PaymentResult
    {
        $tx = $this->recorder()->enabled() ? Transaction::reference($reference)->first() : null;
        $requested = $driver instanceof Provider ? $driver->value : $driver;
        $name = $requested ?? ($tx ? $tx->driver : $this->getDefaultDriver());

        if ($tx && $requested && $tx->driver !== $name) {
            throw new EPayException(
                "Payment [{$reference}] was started by driver [{$tx->driver}], not [{$name}]."
            );
        }

        if ($tx && $tx->status === PaymentStatus::Completed
            && ! ($context['force_refresh'] ?? false)) {
            return new PaymentResult(
                PaymentStatus::Completed,
                $tx->provider,
                $tx->reference,
                $tx->provider_reference,
                $tx->money(),
                $tx->fee ? Money::paisa($tx->fee, $tx->currency) : null,
                $tx->paid_at,
                $tx->verify_payload ?? [],
                true,
                'Stored confirmed payment',
            );
        }

        $gateway = $this->driver($name);
        if ($tx) {
            $this->assertSameMode($tx, $gateway);
        }

        $expected = $context['expected_amount'] ?? $tx?->money();
        $context += ['provider_reference' => $tx?->provider_reference];

        $result = $gateway->verify($reference, $expected instanceof Money ? $expected : null, $context);
        $result = $this->recorder()->normalize($result);
        $this->recorder()->recordResult($result, $name);

        return $result;
    }

    /** A payment started in one mode must never be settled or refunded with the other mode's credentials. */
    public function assertSameMode(Transaction $tx, PaymentGateway $gateway): void
    {
        if ($tx->mode && $tx->mode !== $gateway->mode()->value) {
            throw new EPayException(
                "Payment [{$tx->reference}] was started in [{$tx->mode}] mode, not [{$gateway->mode()->value}] mode."
            );
        }
    }

    /** Record a refund made outside the package, such as in the provider's dashboard. */
    public function recordManualRefund(string $reference, ?Money $amount = null, ?string $reason = null, ?string $providerReference = null): Refund
    {
        return $this->recorder()->connection()->transaction(function () use ($reference, $amount, $reason, $providerReference) {
            $tx = Transaction::reference($reference)->lockForUpdate()->first() ?? throw TransactionNotFoundException::for($reference);
            $this->assertRefundable($tx);
            $refundAmount = $this->refundableAmount($tx, $amount);

            $refund = Refund::create([
                'transaction_id' => $tx->id,
                'provider_reference' => $providerReference,
                'amount' => $refundAmount->paisa,
                'currency' => $refundAmount->currency,
                'status' => RefundStatus::Completed,
                'reason' => $reason,
                'refunded_at' => now(),
            ]);
            $this->applyRefund($tx, $refundAmount->paisa, 'manual');

            return $refund;
        });
    }

    protected function assertRefundable(Transaction $tx): void
    {
        if (! in_array($tx->status, [PaymentStatus::Completed, PaymentStatus::PartiallyRefunded], true)) {
            throw new EPayException("Payment [{$tx->reference}] is not refundable.");
        }
    }

    /** The requested amount, or everything left. Call with the transaction row locked. */
    protected function refundableAmount(Transaction $tx, ?Money $amount): Money
    {
        if (Refund::where('transaction_id', $tx->id)->where('status', RefundStatus::Unknown)->exists()) {
            throw new EPayException("An earlier refund for [{$tx->reference}] has an unknown outcome. Check it with the provider and call EPay::resolveRefund() before refunding again.");
        }

        $reserved = (int) Refund::where('transaction_id', $tx->id)->where('status', RefundStatus::Pending)->sum('amount');
        $remaining = $tx->amount - $tx->refunded_amount - $reserved;
        $refundAmount = $amount ?? Money::paisa($remaining, $tx->currency);
        if ($refundAmount->paisa <= 0 || $refundAmount->paisa > $remaining) {
            throw new EPayException("Refund amount exceeds the remaining refundable balance for [{$tx->reference}].");
        }

        return $refundAmount;
    }

    public function recorder(): TransactionRecorder
    {
        return $this->app->make(TransactionRecorder::class);
    }

    public function checkoutJson(PaymentRequest $request, string|Provider|null $driver = null, mixed $payable = null): array
    {
        return $this->checkout($request, $driver, $payable)->toArray();
    }

    public function qr(PaymentRequest $request, string|Provider|null $driver = null, mixed $payable = null): QrPayload
    {
        $name = $driver instanceof Provider ? $driver->value : ($driver ?? $this->getDefaultDriver());
        $gateway = $this->driver($name);
        if (! $gateway instanceof SupportsQr) {
            $gatewayName = $gateway->name();
            throw UnsupportedOperationException::for($gatewayName instanceof Provider ? $gatewayName->value : (string) $gatewayName, 'QR');
        }
        $this->assertAcceptable($request, $gateway, $name);

        $tx = $this->recorder()->recordInitiated($this->faked ? 'fake' : $name, $gateway, $request, null, $payable);
        $qr = $gateway->generateQr($request);
        if ($tx) {
            $tx->provider_reference = $qr->providerReference;
            $tx->expires_at = $qr->expiresAt;
            $tx->meta = array_merge($tx->meta ?? [], ['qr' => $qr->qrString]);
            $tx->save();
        }

        return $qr;
    }

    public function refund(string $reference, ?Money $amount = null, ?string $reason = null, array $meta = []): RefundResult
    {
        [$tx, $refund, $gateway, $amount] = $this->recorder()->connection()->transaction(function () use ($reference, $amount, $reason) {
            $tx = Transaction::reference($reference)->lockForUpdate()->first();
            if (! $tx) {
                throw TransactionNotFoundException::for($reference);
            }
            $this->assertRefundable($tx);

            $gateway = $this->driver($tx->driver);
            $this->assertSameMode($tx, $gateway);
            if (! $gateway instanceof SupportsRefund) {
                $gatewayName = $gateway->name();
                throw UnsupportedOperationException::for($gatewayName instanceof Provider ? $gatewayName->value : (string) $gatewayName, 'refund');
            }

            if (isset($tx->meta['refund_amount_unknown'])) {
                throw new EPayException("The provider reported a partial refund for [{$reference}] without its amount. Record it with EPay::recordManualRefund() before refunding more.");
            }
            $refundAmount = $this->refundableAmount($tx, $amount);

            $refund = Refund::create([
                'transaction_id' => $tx->id,
                'amount' => $refundAmount->paisa,
                'currency' => $refundAmount->currency,
                'status' => RefundStatus::Pending,
                'reason' => $reason,
                'response_payload' => [],
            ]);

            // Drivers read a null amount as "refund everything", which is only right for an untouched payment.
            $sendAmount = $amount === null && $refundAmount->paisa === $tx->amount ? null : $refundAmount;

            return [$tx, $refund, $gateway, $sendAmount];
        });

        try {
            $result = $gateway->refund(new RefundRequest($reference, $tx->provider_reference, $amount, $reason, $meta));
        } catch (Throwable $e) {
            $unknown = $this->refundMayHaveHappened($e);
            $settled = $this->settleRefund($refund, $unknown ? RefundStatus::Unknown : RefundStatus::Failed, ['failure_reason' => $e->getMessage()]);
            if ($settled && ! $unknown) {
                event(new RefundFailed(new RefundResult(false, $tx->provider, $reference, null, $amount, $e->getMessage()), $tx));
            }

            throw $e;
        }

        $settled = $this->settleRefund($refund, $result->success ? RefundStatus::Completed : RefundStatus::Failed, [
            'provider_reference' => $result->refundReference,
            'failure_reason' => $result->success ? null : $result->message,
            'response_payload' => Redactor::redact($result->raw),
        ]);
        if ($settled) {
            event($result->success ? new RefundProcessed($result, $tx->fresh()) : new RefundFailed($result, $tx));
        }

        return $result;
    }

    /**
     * Save the outcome of a refund that is still in progress. Returns false when a status check
     * settled it while the provider call was running, so it is never applied or announced twice.
     */
    protected function settleRefund(Refund $refund, RefundStatus $status, array $attributes): bool
    {
        return $this->recorder()->connection()->transaction(function () use ($refund, $status, $attributes) {
            $tx = Transaction::whereKey($refund->transaction_id)->lockForUpdate()->firstOrFail();
            $refund = Refund::whereKey($refund->id)->lockForUpdate()->firstOrFail();
            if ($refund->status !== RefundStatus::Pending) {
                return false;
            }
            $refund->update($attributes + ['status' => $status, 'refunded_at' => $status === RefundStatus::Completed ? now() : null]);
            if ($status === RefundStatus::Completed) {
                $this->applyRefund($tx, $refund->amount, 'refund');
            }

            return true;
        });
    }

    /** Only a clear rejection, or an error raised before the request was sent, proves no money moved. */
    protected function refundMayHaveHappened(Throwable $e): bool
    {
        if (! $e instanceof EPayException) {
            return true;
        }
        $http = $e instanceof GatewayException ? $e->httpStatus : null;

        return $http !== null && ($http < 400 || $http === 408 || $http >= 500);
    }

    /**
     * Settle a refund left pending or unknown, after checking the real outcome with the provider.
     */
    public function resolveRefund(string $refundId, bool $succeeded, ?string $providerReference = null): Refund
    {
        [$tx, $refund] = $this->recorder()->connection()->transaction(function () use ($refundId, $succeeded, $providerReference) {
            $tx = Transaction::whereKey(Refund::findOrFail($refundId)->transaction_id)->lockForUpdate()->firstOrFail();
            $refund = Refund::whereKey($refundId)->lockForUpdate()->firstOrFail();
            if (! in_array($refund->status, [RefundStatus::Pending, RefundStatus::Unknown], true)) {
                throw new EPayException("Refund [{$refundId}] is already {$refund->status->value}.");
            }
            $refund->provider_reference = $providerReference ?? $refund->provider_reference;
            $refund->status = $succeeded ? RefundStatus::Completed : RefundStatus::Failed;
            $refund->refunded_at = $succeeded ? now() : null;
            $refund->save();
            if ($succeeded) {
                $this->applyRefund($tx, $refund->amount, 'manual');
            }

            return [$tx, $refund];
        });

        $result = new RefundResult($succeeded, $tx->provider, $tx->reference, $refund->provider_reference, Money::paisa($refund->amount, $refund->currency), 'Resolved manually');
        event($succeeded ? new RefundProcessed($result, $tx) : new RefundFailed($result, $tx));

        return $refund;
    }

    protected function applyRefund(Transaction $tx, int $paisa, string $source): void
    {
        $previous = $tx->status;
        $tx->refunded_amount += $paisa;
        $tx->status = $tx->refunded_amount >= $tx->amount
            ? PaymentStatus::Refunded
            : PaymentStatus::PartiallyRefunded;
        if (isset($tx->meta['refund_amount_unknown'])) {
            $tx->meta = Arr::except($tx->meta, ['refund_amount_unknown']);
        }
        $tx->save();
        $this->recorder()->recordHistory($tx, $previous, $source);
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

    /** @return array<int,array{key:string,label:string,channel:string,verified:bool,logo:?string}> */
    public function available(?Money $amount = null): array
    {
        $result = [];
        foreach ($this->configured() as $name) {
            try {
                $gateway = $this->driver($name);
            } catch (Throwable) {
                continue;
            }
            if ($amount) {
                try {
                    $this->assertAmountAllowed($amount, $gateway, $name);
                } catch (InvalidArgumentException) {
                    continue;
                }
            }
            $result[] = $gateway->metadata();
        }

        return array_values(array_unique($result, SORT_REGULAR));
    }

    public function withCredentials(string $name, array $credentials): PaymentGateway
    {
        $base = $this->config['drivers'][$name] ?? [];
        $cfg = $this->normalize($name, array_replace($base, $credentials));
        $this->assertAllowed($name, $cfg);

        return $this->build($cfg['driver'], $cfg);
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

    public function assertRefunded(string $reference, ?Money $amount = null): void
    {
        $tx = Transaction::reference($reference)->first();
        Assert::assertNotNull($tx, "Payment [{$reference}] was not recorded.");
        Assert::assertContains($tx->status, [PaymentStatus::Refunded, PaymentStatus::PartiallyRefunded]);
        if ($amount) {
            Assert::assertSame($amount->paisa, $tx->refunded_amount);
        }
    }

    public function settleLate(string $reference, PaymentStatus $status = PaymentStatus::Completed): void
    {
        FakeDriver::settle($reference, $status);
    }

    public function assertWebhookHandled(string $reference, ?string $driver = null): void
    {
        $tx = Transaction::reference($reference)->first();
        Assert::assertNotNull($tx, "Webhook payment [{$reference}] was not recorded.");
        if ($driver) {
            Assert::assertSame($driver, $tx->driver);
        }
    }

    // --------------------------------------------------------------- passthrough

    public function __call(string $method, array $parameters): mixed
    {
        return $this->driver()->$method(...$parameters);
    }
}
