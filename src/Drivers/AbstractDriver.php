<?php

namespace Anil\EPay\Drivers;

use Anil\EPay\Contracts\PaymentGateway;
use Anil\EPay\Contracts\SupportsInstruments;
use Anil\EPay\Contracts\SupportsQr;
use Anil\EPay\Contracts\SupportsRefund;
use Anil\EPay\Contracts\SupportsVoid;
use Anil\EPay\Contracts\SupportsWebhook;
use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\PaymentResult;
use Anil\EPay\Enums\Capability;
use Anil\EPay\Enums\Mode;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\Exceptions\AmountMismatchException;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\GatewayException;
use Anil\EPay\Support\Endpoints;
use Anil\EPay\Support\Redactor;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

abstract class AbstractDriver implements PaymentGateway
{
    protected Mode $mode;

    protected ?Endpoints $endpoints = null;

    /**
     * @param  array  $config  the driver block from config/epay.php (already merged with defaults)
     * @param  array  $global  the full epay config (http, urls, logging ...)
     */
    public function __construct(
        protected readonly array $config,
        protected readonly array $global = [],
    ) {
        $this->mode = Mode::from($config['mode'] ?? $global['mode'] ?? 'sandbox');
        $this->assertConfigured();
    }

    // ---------------------------------------------------------------- contract defaults

    public function mode(): Mode
    {
        return $this->mode;
    }

    public function supports(Capability $capability): bool
    {
        return in_array($capability, $this->capabilities(), true);
    }

    /** Built-in providers bring defaults; label, channel, verified and logo can be set per instance in config. */
    public function metadata(): array
    {
        $name = $this->name();
        $provider = $name instanceof Provider ? $name : null;
        $bank = $this->config['acquirer'] ?? null;

        return [
            'key' => $this->config['_name'] ?? $this->driverKey(),
            'label' => $this->config['label'] ?? ($bank ? "Card ({$bank})" : ($provider ? $provider->label() : (string) $name)),
            'channel' => $this->config['channel'] ?? ($provider ? $provider->channel()->value : 'custom'),
            'verified' => (bool) ($this->config['verified'] ?? ($provider ? $provider->isVerified() : false)),
            'logo' => $this->config['logo'] ?? null,
        ];
    }

    protected function driverKey(): string
    {
        $name = $this->name();

        return $name instanceof Provider ? $name->value : (string) $name;
    }

    protected function driverLabel(): string
    {
        return $this->metadata()['label'];
    }

    /**
     * What supports() reports. By default everything the driver implements; override it when
     * an operation also depends on configuration.
     *
     * @return Capability[]
     */
    protected function capabilities(): array
    {
        return array_values(array_filter([
            $this instanceof SupportsRefund ? Capability::Refund : null,
            $this instanceof SupportsVoid ? Capability::Void : null,
            $this instanceof SupportsWebhook ? Capability::Webhook : null,
            $this instanceof SupportsQr ? Capability::Qr : null,
            $this instanceof SupportsInstruments ? Capability::Instruments : null,
        ]));
    }

    public function requiredConfig(): array
    {
        return [];
    }

    /**
     * The provider's published limits in paisa; null means none is known. An application can replace
     * them with min_amount_paisa and max_amount_paisa in the driver's config.
     *
     * @return array{0: ?int, 1: ?int} minimum and maximum
     */
    public function amountLimits(): array
    {
        return [null, null];
    }

    /** True when this webhook cannot be checked by signature, so the IP allowlist may decide instead. */
    public function acceptsUnsignedWebhook(Request $request): bool
    {
        return false;
    }

    /** True when the provider reads the result in the webhook response, so it cannot be queued. */
    public function webhookNeedsReply(): bool
    {
        return false;
    }

    public function status(string $reference, array $context = []): PaymentResult
    {
        return $this->verify($reference, null, $context);
    }

    // ---------------------------------------------------------------- endpoints

    /** @return array{sandbox: array<string,string>, live: array<string,string>} */
    abstract protected function endpointMap(): array;

    protected function endpoint(string $key): string
    {
        if (! $this->endpoints) {
            $map = $this->endpointMap();
            $this->endpoints = new Endpoints(
                $this->mode,
                $map['sandbox'],
                $map['live'],
                $this->config['endpoint_override'] ?? [],
            );
        }

        return $this->endpoints->get($key);
    }

    // ---------------------------------------------------------------- config helpers

    protected function assertConfigured(): void
    {
        $missing = [];
        foreach ($this->requiredConfig() as $key) {
            if (! isset($this->config[$key]) || $this->config[$key] === '') {
                $missing[] = $key;
            }
        }
        if ($missing) {
            $name = $this->name();
            throw ConfigurationException::missing($name instanceof Provider ? $name->value : (string) $name, $missing);
        }
    }

    protected function cfg(string $key, mixed $default = null): mixed
    {
        return $this->config[$key] ?? $default;
    }

    /**
     * URL the PROVIDER sends the customer back to on success.
     * Defaults to the package callback route so the signature/verify step always runs.
     * (config('epay.urls.success') is where the package redirects AFTER verification — never the provider.)
     */
    protected function successUrl(?string $override = null): string
    {
        return $override
            ?? $this->cfg('success_url')
            ?? $this->cfg('return_url')
            ?? $this->packageCallbackUrl('callback');
    }

    /** URL the PROVIDER sends the customer back to on cancel/failure. */
    protected function failureUrl(?string $override = null): string
    {
        return $override
            ?? $this->cfg('failure_url')
            ?? $this->cfg('cancel_url')
            ?? $this->packageCallbackUrl('cancel');
    }

    protected function packageCallbackUrl(string $type): string
    {
        $prefix = trim($this->global['routes']['prefix'] ?? 'epay', '/');
        $driverKey = $this->config['_name'] ?? $this->driverKey();

        return rtrim((string) (function_exists('url') ? url('/') : ''), '/')."/{$prefix}/{$type}/{$driverKey}".(isset($this->config['_merchant']) ? '/'.$this->config['_merchant'] : '');
    }

    // ---------------------------------------------------------------- http

    /** Pass $retry = false for calls that move money: a dropped connection may still have reached the provider. */
    protected function http(bool $retry = true): PendingRequest
    {
        $http = $this->global['http'] ?? [];
        $req = Http::acceptJson()
            ->timeout((int) ($http['timeout'] ?? 15))
            ->connectTimeout((int) ($http['connect_timeout'] ?? 5))
            ->withOptions(['verify' => true]);

        $retries = $retry ? (int) ($http['retries'] ?? 2) : 0;
        if ($retries > 0) {
            // Retry only on connection errors, never on HTTP error responses.
            $req = $req->retry(
                $retries,
                (int) ($http['retry_delay_ms'] ?? 300),
                fn ($e) => $e instanceof ConnectionException,
                throw: false,
            );
        }

        return $req;
    }

    /**
     * Decode a JSON response or throw a GatewayException with provider context.
     */
    protected function json(Response $response, string $context = 'request'): array
    {
        $data = $response->json();
        if (! is_array($data)) {
            $this->log('error', "Non-JSON response during {$context}", $this->describeBody($response));
            throw new GatewayException(
                sprintf('%s: non-JSON response (HTTP %d) during %s.', $this->driverLabel(), $response->status(), $context),
                null,
                $this->describeBody($response),
                $response->status(),
            );
        }
        if ($response->failed()) {
            $this->log('warning', "HTTP {$response->status()} during {$context}", ['body' => Redactor::redact($data)]);
        }

        return $data;
    }

    /** An unparsed body cannot be redacted, so only its shape is logged or attached to exceptions. */
    protected function describeBody(Response $response): array
    {
        return [
            'status' => $response->status(),
            'content_type' => $response->header('Content-Type'),
            'body_bytes' => strlen($response->body()),
        ];
    }

    protected function fail(string $message, ?string $code = null, array $raw = [], ?int $http = null): never
    {
        throw new GatewayException($this->driverLabel().': '.$message, $code, $raw, $http);
    }

    // ---------------------------------------------------------------- results

    protected function result(
        PaymentStatus $status,
        string $reference,
        ?string $providerReference = null,
        ?Money $amount = null,
        array $raw = [],
        bool $verified = false,
        ?string $message = null,
        ?Money $fee = null,
        ?CarbonInterface $paidAt = null,
        array $meta = [],
    ): PaymentResult {
        return new PaymentResult(
            status: $status,
            provider: $this->name(),
            reference: $reference,
            providerReference: $providerReference,
            amount: $amount,
            fee: $fee,
            paidAt: $paidAt,
            raw: $raw,
            verified: $verified,
            message: $message,
            meta: $meta,
        );
    }

    /**
     * Enforce amount equality after verification. Called by every driver's verify().
     */
    protected function assertAmount(?Money $expected, ?Money $actual, string $reference): void
    {
        if ($expected === null) {
            return;
        }
        if ($actual === null || ! $expected->equals($actual)) {
            $this->log('error', 'Amount mismatch', ['reference' => $reference, 'expected' => (string) $expected, 'actual' => $actual ? (string) $actual : null]);
            throw new AmountMismatchException($expected, $actual, $reference);
        }
    }

    // ---------------------------------------------------------------- logging

    protected function log(string $level, string $message, array $context = []): void
    {
        $channel = $this->global['logging']['channel'] ?? null;
        $logger = $channel ? Log::channel($channel) : Log::getFacadeRoot();
        $logger->log($level, '[epay:'.$this->driverKey()."] {$message}", Redactor::redact($context));
    }

    protected function logBodies(): bool
    {
        return (bool) ($this->global['logging']['log_bodies'] ?? false);
    }
}
