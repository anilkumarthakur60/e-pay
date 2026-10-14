<?php

namespace Anil\EPay\DTO;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\View;

/**
 * Describes how the browser must reach the provider's payment page.
 * Returned by every driver's initiate().
 */
final class PaymentRedirect implements Responsable
{
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly array $fields = [],
        public readonly string $reference = '',
        public readonly ?string $providerReference = null,
        public readonly ?CarbonInterface $expiresAt = null,
        public readonly array $meta = [],
    ) {}

    /** @param  array  $query  optional query parameters appended by fullUrl() */
    public static function get(string $url, string $reference, ?string $providerReference = null, ?CarbonInterface $expiresAt = null, array $meta = [], array $query = []): self
    {
        return new self('GET', $url, $query, $reference, $providerReference, $expiresAt, $meta);
    }

    public static function post(string $url, array $fields, string $reference, ?string $providerReference = null, ?CarbonInterface $expiresAt = null, array $meta = []): self
    {
        return new self('POST', $url, $fields, $reference, $providerReference, $expiresAt, $meta);
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    /** Full URL including query string for GET redirects. */
    public function fullUrl(): string
    {
        if ($this->isPost() || $this->fields === []) {
            return $this->url;
        }
        $sep = str_contains($this->url, '?') ? '&' : '?';

        return $this->url.$sep.http_build_query($this->fields);
    }

    /** Renders an HTML page that auto-submits a form (for POST) or redirects (for GET). */
    public function toHtml(): string
    {
        return View::make('epay::redirect', ['redirect' => $this])->render();
    }

    public function toResponse($request): Response|RedirectResponse
    {
        if (! $this->isPost()) {
            return new RedirectResponse($this->fullUrl());
        }

        return new Response($this->toHtml(), 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public function toArray(): array
    {
        return [
            'method' => $this->method,
            'url' => $this->url,
            'fields' => $this->fields,
            'reference' => $this->reference,
            'provider_reference' => $this->providerReference,
            'expires_at' => $this->expiresAt?->toIso8601String(),
            'meta' => $this->meta,
        ];
    }
}
