<?php

use Anil\EPay\Http\Controllers\CallbackController;
use Anil\EPay\Http\Controllers\FakeCheckoutController;
use Anil\EPay\Http\Controllers\PaymentLinkController;
use Anil\EPay\Http\Controllers\QrStatusController;
use Anil\EPay\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

// Providers POST back without a token. Laravel 13 renamed the middleware, so exclude whichever exists.
$csrf = array_values(array_filter([
    'Illuminate\Foundation\Http\Middleware\PreventRequestForgery',
    'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken',
], 'class_exists'));

$prefix = trim(config('epay.routes.prefix', 'epay'), '/');
$throttle = 'throttle:'.config('epay.routes.rate_limit', '60,1');
$webhookLimit = (string) config('epay.routes.webhook_rate_limit', '300,1');
// Laravel counts requests per address across all plain limits; the prefix gives webhooks their own count.
$webhookThrottle = 'throttle:'.$webhookLimit.(preg_match('/^\d+,\d+$/', $webhookLimit) ? ',epay-webhook' : '');
Route::prefix($prefix)
    ->middleware(array_merge(config('epay.routes.middleware', ['web']), [$throttle]))
    ->name('epay.')
    ->group(function () use ($csrf) {
        Route::match(['GET', 'POST'], 'callback/{driver}/{merchant?}', [CallbackController::class, 'success'])
            ->withoutMiddleware($csrf)
            ->where('merchant', '[A-Za-z0-9_-]{1,64}')
            ->name('callback');
        Route::match(['GET', 'POST'], 'cancel/{driver}/{merchant?}', [CallbackController::class, 'cancel'])
            ->withoutMiddleware($csrf)
            ->where('merchant', '[A-Za-z0-9_-]{1,64}')
            ->name('cancel');
        Route::get('fake/{reference}', [FakeCheckoutController::class, 'show'])->name('fake.show');
        Route::post('fake/{reference}', [FakeCheckoutController::class, 'settle'])->name('fake.settle');
        Route::get('pay/{code}', [PaymentLinkController::class, 'show'])->name('pay.show');
        Route::post('pay/{code}', [PaymentLinkController::class, 'start'])->name('pay.start');
        Route::get('qr/status/{reference}', [QrStatusController::class, 'status'])->name('qr.status');
        Route::get('qr/{reference}', [QrStatusController::class, 'page'])->name('qr.page');
    });
Route::prefix($prefix)
    ->middleware(array_merge(
        config('epay.routes.webhook_middleware', ['api']),
        [$webhookThrottle]
    ))
    ->post('webhook/{driver}/{merchant?}', WebhookController::class)
    ->where('merchant', '[A-Za-z0-9_-]{1,64}')
    ->name('epay.webhook');
