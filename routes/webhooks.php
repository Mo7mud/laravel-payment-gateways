<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Mo7mud\LaravelPaymentGateway\Http\Controllers\ReturnController;
use Mo7mud\LaravelPaymentGateway\Http\Controllers\WebhookController;
use Mo7mud\LaravelPaymentGateway\Http\Middleware\EnterPaymentOwner;

Route::middleware([...(array) config('payment-gateway.routes.middleware', ['api']), EnterPaymentOwner::class])
    ->prefix((string) config('payment-gateway.routes.prefix', 'payment-gateway'))
    ->group(function (): void {
        // Fawaterk: configure one dashboard URL per type, e.g. .../webhooks/fawaterk/paid_json,
        // .../fawaterk/failed, .../fawaterk/cancel, .../fawaterk/refund.
        Route::post('webhooks/{gateway}/{type?}', WebhookController::class)
            ->where(['gateway' => '[a-z0-9_-]+', 'type' => '[a-z_]+'])
            ->name('payment-gateway.webhook');

        Route::match(['get', 'post'], 'return/{gateway}', ReturnController::class)
            ->where('gateway', '[a-z0-9_-]+')
            ->name('payment-gateway.return');

        // The same endpoints for one owner (a tenant's public key): each owner
        // gives its gateway dashboard these URLs, verified with its own keys.
        Route::prefix('owners/{owner}')->where(['owner' => '[A-Za-z0-9_-]{1,64}'])->group(function (): void {
            Route::post('webhooks/{gateway}/{type?}', WebhookController::class)
                ->where(['gateway' => '[a-z0-9_-]+', 'type' => '[a-z_]+'])
                ->name('payment-gateway.owner.webhook');

            Route::match(['get', 'post'], 'return/{gateway}', ReturnController::class)
                ->where('gateway', '[a-z0-9_-]+')
                ->name('payment-gateway.owner.return');
        });
    });
