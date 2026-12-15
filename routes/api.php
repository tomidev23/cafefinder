<?php

use App\Http\Controllers\Api\CafeController;
use App\Http\Controllers\Api\GeocodeController;
use App\Http\Controllers\Api\MidtransSubscriptionWebhookController;
use App\Http\Controllers\Api\RouteController;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:public-cafes')->group(function (): void {
    Route::get('/v2/cafes/viewport', [CafeController::class, 'viewportV2'])->name('api.v2.cafes.viewport');
    Route::get('/v2/cafes', [CafeController::class, 'indexV2'])->name('api.v2.cafes.index');
    Route::get('/cafes', [CafeController::class, 'index'])->name('api.cafes.index');
    Route::get('/cafes/{id}', [CafeController::class, 'show'])->where('id', '[0-9]{1,20}')->name('api.cafes.show');
});

Route::middleware('throttle:public-geocoding')->group(function (): void {
    Route::get('/geocode', [GeocodeController::class, 'search'])->name('api.geocode');
    Route::get('/places/search', [GeocodeController::class, 'search'])->name('api.places.search');
});

Route::get('/route', [RouteController::class, 'getRoute'])->middleware('throttle:public-routing')->name('api.route');

Route::post('/webhooks/midtrans/subscriptions', MidtransSubscriptionWebhookController::class)
    ->middleware('throttle:subscription-webhooks')
    ->name('api.webhooks.midtrans.subscriptions');
