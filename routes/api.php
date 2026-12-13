<?php

use App\Http\Controllers\BlackoutBulkController;
use App\Http\Controllers\BlackoutController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\BookingGroupController;
use App\Http\Controllers\BookingLookupController;
use App\Http\Controllers\BookingSearchController;
use App\Http\Controllers\BookingSeriesController;
use App\Http\Controllers\BusyRangesController;
use App\Http\Controllers\ResourceController;
use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

// Unauthenticated on purpose: k8s probes and external uptime monitors (Uptime
// Kuma) can't carry an API key, so this stays outside the auth.apikey group.
// Actually checks DB connectivity rather than returning a static 200, so a
// broken DB connection surfaces as unhealthy instead of a false-positive pass.
Route::get('/health', function () {
    try {
        DB::connection()->getPdo();
    } catch (Throwable $e) {
        return response()->json(['status' => 'error', 'database' => 'unreachable', 'message' => 'Database unavailable.', 'code' => 'database_unavailable'], 503);
    }

    return response()->json(['status' => 'ok']);
});

Route::get('/ping', fn () => response()->noContent());

Route::pattern('resource', '[1-9][0-9]{0,17}');
Route::pattern('blackout', '[1-9][0-9]{0,17}');
Route::pattern('booking', '[1-9][0-9]{0,17}');
Route::pattern('group', '[1-9][0-9]{0,17}');
Route::pattern('webhook', '[1-9][0-9]{0,17}');
Route::pattern('series', '[1-9][0-9]{0,17}');

Route::middleware(['auth.apikey', 'throttle:api'])->group(function () {
    Route::post('/resources/{resource}/bookings', [BookingController::class, 'store']);
    Route::get('/resources/{resource}/bookings', [BookingController::class, 'index']);
    Route::get('/resources/{resource}/bookings/{booking}', [BookingController::class, 'show']);
    Route::patch('/resources/{resource}/bookings/{booking}', [BookingController::class, 'update']);
    Route::delete('/resources/{resource}/bookings/{booking}', [BookingController::class, 'destroy']);

    Route::post('/resources/{resource}/bookings/{booking}/confirm', [BookingController::class, 'confirm']);
    Route::post('/resources/{resource}/bookings/{booking}/extend', [BookingController::class, 'extend']);

    Route::post('/booking-groups', [BookingGroupController::class, 'store']);
    Route::get('/booking-groups/{group}', [BookingGroupController::class, 'show']);
    Route::patch('/booking-groups/{group}', [BookingGroupController::class, 'update']);
    Route::delete('/booking-groups/{group}', [BookingGroupController::class, 'destroy']);
    Route::post('/booking-groups/{group}/confirm', [BookingGroupController::class, 'confirm']);
    Route::post('/booking-groups/{group}/extend', [BookingGroupController::class, 'extend']);

    Route::post('/booking-series', [BookingSeriesController::class, 'store']);
    Route::get('/booking-series/{series}', [BookingSeriesController::class, 'show']);
    Route::delete('/booking-series/{series}', [BookingSeriesController::class, 'destroy']);

    Route::post('/blackouts/bulk', BlackoutBulkController::class);
    Route::get('/bookings/lookup', BookingLookupController::class);
    Route::post('/bookings/search', BookingSearchController::class);
    Route::post('/busy', [BusyRangesController::class, 'batch']);
    Route::post('/resources', [ResourceController::class, 'store']);
    Route::get('/resources/{resource}', [ResourceController::class, 'show']);
    Route::patch('/resources/{resource}', [ResourceController::class, 'update']);
    Route::get('/resources/{resource}/busy', [BusyRangesController::class, 'index']);

    Route::get('/resources/{resource}/blackouts', [BlackoutController::class, 'index']);
    Route::post('/resources/{resource}/blackouts', [BlackoutController::class, 'store']);
    Route::delete('/resources/{resource}/blackouts/{blackout}', [BlackoutController::class, 'destroy']);

    Route::get('/webhooks', [WebhookController::class, 'index']);
    Route::post('/webhooks', [WebhookController::class, 'store']);
    Route::get('/webhooks/{webhook}', [WebhookController::class, 'show']);
    Route::patch('/webhooks/{webhook}', [WebhookController::class, 'update']);
    Route::delete('/webhooks/{webhook}', [WebhookController::class, 'destroy']);
    Route::post('/webhooks/{webhook}/test', [WebhookController::class, 'test']);
    Route::get('/webhooks/{webhook}/deliveries', [WebhookController::class, 'deliveries']);

});
