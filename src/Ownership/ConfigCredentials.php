<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Ownership;

use Mo7mud\LaravelPaymentGateway\Contracts\GatewayCredentialsResolver;

/** The default: every owner uses config('payment-gateway.<gateway>') as it is. */
final class ConfigCredentials implements GatewayCredentialsResolver
{
    public function resolve(string $gateway, ?string $owner): array
    {
        return [];
    }
}
