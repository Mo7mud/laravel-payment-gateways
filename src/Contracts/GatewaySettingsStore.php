<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Contracts;

/**
 * Where the settings page keeps gateway settings, keyed by their environment
 * names (KASHIER_TEST_API_KEY, ...). The default writes the .env file; an
 * application can keep them elsewhere, such as encrypted settings per tenant.
 */
interface GatewaySettingsStore
{
    public function get(string $key, mixed $default = null): mixed;

    /**
     * @param  array<string, string>  $values
     */
    public function set(array $values): void;

    /** Whether a saved value only applies after the config cache is cleared and the queue restarted (the .env file). */
    public function needsRuntimeRefresh(): bool;
}
