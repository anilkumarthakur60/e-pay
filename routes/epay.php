<?php

use Anil\EPay\Http\Controllers\CallbackController;
use Anil\EPay\Http\Controllers\FakeCheckoutController;
use Anil\EPay\Http\Controllers\WebhookController;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;

$prefix = trim(config('epay.routes.prefix', 'epay'), '/');
$throttle = 'throttle:'.config('epay.routes.rate_limit', '60,1');

Route::prefix($prefix)
    ->middleware(array_merge(config('epay.routes.middleware', ['web']), [$throttle]))
    ->name('epay.')
    ->group(function () {
        Route::match(['GET', 'POST'], 'callback/{driver}', [CallbackController::class, 'success'])
            ->withoutMiddleware([VerifyCsrfToken::class])
            ->name('callback');
        Route::match(['GET', 'POST'], 'cancel/{driver}', [CallbackController::class, 'cancel'])
            ->withoutMiddleware([VerifyCsrfToken::class])
            ->name('cancel');

        Route::get('fake/{reference}', [FakeCheckoutController::class, 'show'])->name('fake.show');
        Route::post('fake/{reference}', [FakeCheckoutController::class, 'settle'])->name('fake.settle');
    });

Route::prefix($prefix)
    ->middleware(array_merge(config('epay.routes.webhook_middleware', ['api']), [$throttle]))
    ->post('webhook/{driver}', WebhookController::class)
    ->name('epay.webhook');
