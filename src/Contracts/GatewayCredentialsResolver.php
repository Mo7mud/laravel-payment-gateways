<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Contracts;

/**
 * Supplies a gateway's configuration for one owner: keys, mode, merchant id,
 * webhook and return URLs. The values returned replace the same keys of
 * config('payment-gateway.<gateway>'); keys left out keep the config value.
 *
 * Called each time a gateway is needed for an owner, so it must be cheap
 * (cache the stored settings) and must never return another owner's keys.
 */
interface GatewayCredentialsResolver
{
    /**
     * @param  string  $gateway  the gateway key, such as "kashier"
     * @param  string|null  $owner  the owner's public key, or null without one
     * @return array<string, mixed>
     */
    public function resolve(string $gateway, ?string $owner): array;
}
