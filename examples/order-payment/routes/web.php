<?php

use App\Http\Controllers\OrderPaymentController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function () {
    Route::get('/orders/{order}', [OrderPaymentController::class, 'show'])->name('orders.show');
    Route::post('/orders/{order}/pay', [OrderPaymentController::class, 'pay'])->name('orders.pay');
    Route::post('/orders/{order}/refund', [OrderPaymentController::class, 'refund'])->name('orders.refund');
});
