<?php

use App\Http\Controllers\InertiaPaymentController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function () {
    Route::get('/inertia/orders/{order}', [InertiaPaymentController::class, 'show']);
    Route::post('/inertia/orders/{order}/pay', [InertiaPaymentController::class, 'pay']);
});
