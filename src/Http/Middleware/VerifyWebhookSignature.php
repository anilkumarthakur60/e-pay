<?php

namespace Anil\EPay\Http\Middleware;

use Anil\EPay\Contracts\SupportsWebhook;
use Anil\EPay\EPayManager;
use Closure;
use Illuminate\Http\Request;

/**
 * Optional middleware for applications that mount their own webhook routes.
 * The package's WebhookController performs the same check inline.
 */
class VerifyWebhookSignature
{
    public function __construct(protected EPayManager $manager) {}

    public function handle(Request $request, Closure $next, string $driver, ?string $merchant = null): mixed
    {
        $gateway = $this->manager->driver($driver, $merchant);
        if (! $gateway instanceof SupportsWebhook || ! $gateway->verifyWebhookSignature($request)) {
            abort(401, 'Invalid webhook signature.');
        }

        return $next($request);
    }
}
