<?php

namespace Anil\EPay;

use Anil\EPay\Contracts\PaymentGateway;
use Anil\EPay\Contracts\SupportsQr;
use Anil\EPay\Contracts\SupportsRefund;
use Anil\EPay\Contracts\SupportsVoid;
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
use Anil\EPay\Enums\Capability;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\Enums\RefundStatus;
use Anil\EPay\Events\ProviderError;
use Anil\EPay\Events\RefundFailed;
use Anil\EPay\Events\RefundProcessed;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Exceptions\GatewayException;
use Anil\EPay\Exceptions\ReferenceAlreadyUsedException;
use Anil\EPay\Exceptions\TransactionNotFoundException;
use Anil\EPay\Exceptions\UnsupportedOperationException;
use Anil\EPay\Http\Controllers\WebhookController;
use Anil\EPay\Jobs\RecheckPendingPayment;
use Anil\EPay\Models\PaymentLink;
use Anil\EPay\Models\Refund;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Models\Webhook;
use Anil\EPay\Support\ProviderHealth;
use Anil\EPay\Support\Redactor;
use Anil\EPay\Support\ReferenceGenerator;
use Anil\EPay\Support\TransactionRecorder;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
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

    protected ?Closure $merchantResolver = null;

    /** Platform settings that say nothing about whose account is paid. */
    private const SHARED_WITH_MERCHANTS = [
        'driver', 'mode', 'label', 'channel', 'logo', 'verified', 'allow_live', 'acquirer', 'currencies', 'min_amount_paisa',
        'max_amount_paisa', 'endpoint_override', 'locale', 'rest_auth', 'request_3ds', 'response_method', 'qr_image', 'website_url', 'qr_page_url',
    ];

    public function __construct(
        protected Container $app,
        protected array $config,
    ) {}

    // --------------------------------------------------------------- resolution

    /**
     * With a merchant, the driver is built with that merchant's credentials (see resolveMerchantUsing())
     * and never cached, so accounts cannot be mixed up.
     */
    public function driver(string|Provider|null $name = null, ?string $merchant = null): PaymentGateway
    {
        $name = $name instanceof Provider ? $name->value : ($name ?? $this->getDefaultDriver());

        if ($merchant !== null) {
            return $this->resolveMerchant($name, $merchant);
        }
        if ($this->faked) {
            return $this->instances['__fake'] ??= $this->build('fake', ['driver' => 'fake', '_name' => 'fake']);
        }

        return $this->instances[$name] ??= $this->resolve($name);
    }

    /**
     * Tell the package where merchant credentials live. The callback gets the merchant and the driver name
     * and returns that merchant's driver settings, or null when there are none.
     *
     * @param  Closure(string, string): ?array  $resolver
     */
    public function resolveMerchantUsing(Closure $resolver): static
    {
        $this->merchantResolver = $resolver;

        return $this;
    }

    protected function resolveMerchant(string $name, string $merchant): PaymentGateway
    {
        if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $merchant)) {
            throw new InvalidArgumentException('A merchant key may only contain letters, digits, dash and underscore, up to 64 characters.');
        }
        if ($this->faked) {
            return $this->build('fake', ['driver' => 'fake', '_name' => 'fake', '_merchant' => $merchant]);
        }

        $base = $this->config['drivers'][$name] ?? throw ConfigurationException::unknownDriver($name);
        if (in_array($base['driver'] ?? $name, ['fake', 'log'], true)) {
            $settings = [];
        } elseif (! $this->merchantResolver) {
            throw new ConfigurationException('Register EPay::resolveMerchantUsing() before using merchants.');
        } else {
            $settings = ($this->merchantResolver)($merchant, $name)
                ?? throw new ConfigurationException("Merchant [{$merchant}] has no settings for [{$name}].");
        }

        // Only neutral settings come from the platform. A missing credential must fail, not pay the platform.
        $cfg = array_replace(
            Arr::only($base, self::SHARED_WITH_MERCHANTS),
            Arr::except($settings, ['driver', 'uses', 'allow_live', 'verified', 'endpoint_override']),
        );
        $cfg = ['_merchant' => $merchant] + $this->normalize($name, $cfg);
        $this->assertAllowed($name, $cfg);

        return $this->build($cfg['driver'], $cfg);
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
        if ($live && $provider && ! ($cfg['verified'] ?? $provider->isVerified())) {
            throw ConfigurationException::unverifiedDriverInLive($name);
        }
    }

    protected function normalize(string $name, array $cfg): array
    {
        $cfg['driver'] = $cfg['driver'] ?? $name;
        $cfg['_name'] = $name;
        $cfg['mode'] = $cfg['mode'] ?? $this->config['mode'] ?? 'sandbox';

        // "uses" lets an instance inherit another instance's credentials.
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
        $class = $this->drivers[$driver] ?? throw ConfigurationException::unsupportedDriver($driver);

        return new $class($cfg, $this->config);
    }

    // --------------------------------------------------------------- high-level API

    /**
     * Initiate a payment AND record it (transaction row + PaymentInitiated event).
     * This is the recommended entry point for applications.
     *
     * @param  mixed  $payable  optional Eloquent model to attach (order, invoice ...)
     * @param  ?string  $merchant  whose account receives the money; null is your own
     * @param  ?PaymentLink  $link  the shared link this payment came from
     */
    public function checkout(PaymentRequest $request, string|Provider|null $driver = null, mixed $payable = null, ?string $merchant = null, ?PaymentLink $link = null): PaymentRedirect
    {
        $name = $driver instanceof Provider ? $driver->value : ($driver ?? $this->getDefaultDriver());

        $gateway = $this->driver($name, $merchant);
        $this->assertAcceptable($request, $gateway, $name);
        $tx = $this->recorder()->recordInitiated($this->faked ? 'fake' : $name, $gateway, $request, null, $payable, $merchant, $link);
        $redirect = $this->ask($name, 'checkout', $request->reference, $merchant, fn () => $gateway->initiate($request));

        if ($tx) {
            $tx->provider_reference = $redirect->providerReference;
            $tx->expires_at = $redirect->expiresAt;
            $tx->meta = array_merge($tx->meta ?? [], $redirect->meta);
            $tx->save();
        }

        return $redirect;
    }

    /**
     * Call a provider, reporting an error as a ProviderError event and counting outages.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     *
     * @internal
     */
    public function ask(string $driver, string $operation, ?string $reference, ?string $merchant, Closure $call): mixed
    {
        try {
            $answer = $call();
        } catch (GatewayException|HttpClientException $e) {
            $error = ProviderError::from($e, $driver, $operation, $reference, $merchant);
            if ($error->isOutage) {
                $this->health()->failed($driver, $merchant);
            }
            event($error);

            throw $e;
        }
        // Starting a payment often only builds a form, which says nothing about the provider.
        if (! in_array($operation, ['checkout', 'qr'], true)) {
            $this->health()->succeeded($driver, $merchant);
        }

        return $answer;
    }

    public function health(): ProviderHealth
    {
        return $this->app->make(ProviderHealth::class);
    }

    /**
     * An address you can send to a customer to pay a fixed amount once: EPay::paymentLink(...)->url().
     *
     * @param  ?Model  $payable  the order or invoice the payment is for
     */
    public function paymentLink(Money $amount, ?string $description = null, ?Model $payable = null, ?CarbonInterface $expiresAt = null, ?string $merchant = null): PaymentLink
    {
        if (! $this->recorder()->enabled()) {
            throw new ConfigurationException('Payment links need epay.persistence.enabled.');
        }
        if ($amount->isZero()) {
            throw new InvalidArgumentException('A payment link needs an amount above zero.');
        }
        if ($expiresAt?->isPast()) {
            throw new InvalidArgumentException('A payment link must expire in the future.');
        }

        return PaymentLink::create([
            'code' => strtolower(Str::random(20)),
            'amount' => $amount->paisa,
            'currency' => $amount->currency,
            'description' => $description,
            'merchant' => $merchant,
            'payable_type' => $payable?->getMorphClass(),
            'payable_id' => $payable?->getKey(),
            'expires_at' => $expiresAt,
        ]);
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
        $symbol = $amount->currency === 'NPR' ? 'Rs' : $amount->currency;
        [$min, $max] = $gateway instanceof AbstractDriver ? $gateway->amountLimits() : [null, null];
        $min = $config['min_amount_paisa'] ?? $min;
        $max = $config['max_amount_paisa'] ?? $max;
        if ($min !== null && $amount->paisa < (int) $min) {
            throw new InvalidArgumentException("The smallest [{$name}] payment is {$symbol} ".Money::paisa((int) $min)->toDecimalString().'.');
        }
        if ($max !== null && $amount->paisa > (int) $max) {
            throw new InvalidArgumentException("The largest [{$name}] payment is {$symbol} ".Money::paisa((int) $max)->toDecimalString().'.');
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

        $gateway = $this->driver($name, $tx?->merchant);
        if ($tx) {
            $this->assertSameMode($tx, $gateway);
        }

        $expected = $context['expected_amount'] ?? $tx?->money();
        $context += $tx?->verifyContext() ?? ['provider_reference' => null];

        $result = $this->ask($name, 'verify', $reference, $tx?->merchant, fn () => $gateway->verify($reference, $expected instanceof Money ? $expected : null, $context));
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

    /** A callback or webhook must arrive at the address of the merchant whose payment it is. */
    public function assertSameMerchant(Transaction $tx, ?string $merchant): void
    {
        if ($tx->merchant !== $merchant) {
            throw new EPayException("Payment [{$tx->reference}] belongs to another merchant.");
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
        if ($refundAmount->currency !== $tx->currency) {
            throw new EPayException("Payment [{$tx->reference}] was made in {$tx->currency}, so it cannot be refunded in {$refundAmount->currency}.");
        }
        if ($refundAmount->paisa <= 0 || $refundAmount->paisa > $remaining) {
            throw new EPayException("Refund amount exceeds the remaining refundable balance for [{$tx->reference}].");
        }

        return $refundAmount;
    }

    public function recorder(): TransactionRecorder
    {
        return $this->app->make(TransactionRecorder::class);
    }

    public function checkoutJson(PaymentRequest $request, string|Provider|null $driver = null, mixed $payable = null, ?string $merchant = null): array
    {
        return $this->checkout($request, $driver, $payable, $merchant)->toArray();
    }

    public function qr(PaymentRequest $request, string|Provider|null $driver = null, mixed $payable = null, ?string $merchant = null): QrPayload
    {
        $name = $driver instanceof Provider ? $driver->value : ($driver ?? $this->getDefaultDriver());
        $gateway = $this->driver($name, $merchant);
        if (! $gateway instanceof SupportsQr || ! $gateway->supports(Capability::Qr)) {
            throw UnsupportedOperationException::for($name, 'QR (check its configuration)');
        }
        $this->assertAcceptable($request, $gateway, $name);

        $tx = $this->recorder()->recordInitiated($this->faked ? 'fake' : $name, $gateway, $request, null, $payable, $merchant);
        $qr = $this->ask($name, 'qr', $request->reference, $merchant, fn () => $gateway->generateQr($request));
        if ($tx) {
            $tx->provider_reference = $qr->providerReference;
            $tx->expires_at = $qr->expiresAt;
            $socket = str_starts_with((string) $qr->webSocketUrl, 'wss://') ? ['qr_socket' => $qr->webSocketUrl] : [];
            $tx->meta = array_merge($tx->meta ?? [], ['qr' => $qr->qrString], $socket);
            $tx->save();
        }

        return $qr;
    }

    public function refund(string $reference, ?Money $amount = null, ?string $reason = null, array $meta = []): RefundResult
    {
        return $this->returnMoney($reference, $amount, $reason, $meta, false);
    }

    /**
     * Cancel a whole payment before the provider settles it. It is recorded like a full refund.
     * When it is too late to void, the result is not successful and you can still refund().
     */
    public function void(string $reference, ?string $reason = null): RefundResult
    {
        return $this->returnMoney($reference, null, $reason, [], true);
    }

    protected function returnMoney(string $reference, ?Money $amount, ?string $reason, array $meta, bool $void): RefundResult
    {
        [$tx, $refund, $gateway, $amount] = $this->recorder()->connection()->transaction(function () use ($reference, $amount, $reason, $void) {
            $tx = Transaction::reference($reference)->lockForUpdate()->first();
            if (! $tx) {
                throw TransactionNotFoundException::for($reference);
            }
            $this->assertRefundable($tx);

            $gateway = $this->driver($tx->driver, $tx->merchant);
            $this->assertSameMode($tx, $gateway);
            if ($void && (! $gateway instanceof SupportsVoid || ! $gateway->supports(Capability::Void))) {
                throw UnsupportedOperationException::for($tx->driver, 'void (check its configuration)');
            }
            if (! $void && (! $gateway instanceof SupportsRefund || ! $gateway->supports(Capability::Refund))) {
                throw UnsupportedOperationException::for($tx->driver, 'refund (check its configuration)');
            }

            if (isset($tx->meta['refund_amount_unknown'])) {
                throw new EPayException("The provider reported a partial refund for [{$reference}] without its amount. Record it with EPay::recordManualRefund() before refunding more.");
            }
            $refundAmount = $this->refundableAmount($tx, $amount);
            if ($void && $refundAmount->paisa !== $tx->amount) {
                throw new EPayException("Payment [{$reference}] is partly refunded, so it can no longer be voided. Refund the rest instead.");
            }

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
            $request = new RefundRequest($reference, $tx->provider_reference, $amount, $reason, $meta);
            $result = $this->ask($tx->driver, $void ? 'void' : 'refund', $reference, $tx->merchant, fn () => match (true) {
                $void && $gateway instanceof SupportsVoid => $gateway->void($request),
                ! $void && $gateway instanceof SupportsRefund => $gateway->refund($request),
                default => throw UnsupportedOperationException::for($tx->driver, $void ? 'void' : 'refund'),
            });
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
        ], $void ? 'void' : 'refund');
        if ($settled) {
            event($result->success ? new RefundProcessed($result, $tx->fresh()) : new RefundFailed($result, $tx));
        }

        return $result;
    }

    /**
     * Save the outcome of a refund that is still in progress. Returns false when a status check
     * settled it while the provider call was running, so it is never applied or announced twice.
     */
    protected function settleRefund(Refund $refund, RefundStatus $status, array $attributes, string $source = 'refund'): bool
    {
        return $this->recorder()->connection()->transaction(function () use ($refund, $status, $attributes, $source) {
            $tx = Transaction::whereKey($refund->transaction_id)->lockForUpdate()->firstOrFail();
            $refund = Refund::whereKey($refund->id)->lockForUpdate()->firstOrFail();
            if ($refund->status !== RefundStatus::Pending) {
                return false;
            }
            $refund->update($attributes + ['status' => $status, 'refunded_at' => $status === RefundStatus::Completed ? now() : null]);
            if ($status === RefundStatus::Completed) {
                $this->applyRefund($tx, $refund->amount, $source);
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

    /**
     * Register an implementation class under a driver key.
     *
     * @param  class-string<PaymentGateway>  $class
     */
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

    /**
     * Methods a customer can choose. One that keeps failing is left out for a while (epay.health), unless nothing else is left.
     *
     * @return array<int,array{key:string,label:string,channel:string,verified:bool,logo:?string}>
     */
    public function available(?Money $amount = null, ?string $merchant = null): array
    {
        $result = $hidden = [];
        foreach ($this->configured() as $name) {
            try {
                $gateway = $this->driver($name, $merchant);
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
            // Under fake() every method is the fake driver, but keeps its own key so your checks still work.
            $method = ($this->faked ? ['key' => $name] : []) + $gateway->metadata();
            if (! $this->faked && $this->health()->isHidden($name, $merchant)) {
                $hidden[] = $method;
            } else {
                $result[] = $method;
            }
        }

        return array_values(array_unique($result ?: $hidden, SORT_REGULAR));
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

    public function assertNotRefunded(string $reference): void
    {
        $refunded = (int) Transaction::reference($reference)->value('refunded_amount');
        Assert::assertSame(0, $refunded, "Payment [{$reference}] was refunded.");
    }

    /** Make the fake driver decline the next refund. */
    public function failNextRefund(string $message = 'Refund declined'): void
    {
        FakeDriver::$nextRefundFailure = $message;
    }

    /** The customer paid after leaving your site: settle the fake payment and run the recheck that finds it. */
    public function settleLate(string $reference, PaymentStatus $status = PaymentStatus::Completed): void
    {
        Assert::assertNotNull(FakeDriver::settle($reference, $status), "Fake payment [{$reference}] was not started.");
        dispatch_sync(new RecheckPendingPayment($reference, force: true));
    }

    /**
     * Settle the fake payment and deliver the provider's webhook for it.
     *
     * @return TestResponse<JsonResponse>
     */
    public function sendWebhook(string $reference, PaymentStatus $status = PaymentStatus::Completed): TestResponse
    {
        Assert::assertNotNull(FakeDriver::settle($reference, $status), "Fake payment [{$reference}] was not started.");
        $tx = Transaction::reference($reference)->firstOrFail();
        $request = Request::create('/epay/webhook/fake', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['reference' => $reference, 'status' => $status->value]));

        return TestResponse::fromBaseResponse($this->app->make(WebhookController::class)($request, $tx->driver, $tx->merchant));
    }

    public function assertWebhookHandled(string $reference, ?string $driver = null): void
    {
        $handled = Webhook::where('reference', $reference)
            ->when($driver, fn ($query) => $query->where('driver', $driver))
            ->whereNotIn('status', [Webhook::RECEIVED, Webhook::QUEUED, Webhook::FAILED])
            ->exists();
        Assert::assertTrue($handled, "No webhook was handled for payment [{$reference}].");
    }

    // --------------------------------------------------------------- passthrough

    public function __call(string $method, array $parameters): mixed
    {
        return $this->driver()->$method(...$parameters);
    }
}
