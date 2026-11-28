<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Ownership;

use Closure;
use Mo7mud\LaravelPaymentGateway\Contracts\PaymentOwnerContext;

/**
 * The default owner context: no owner unless run() names one. A single
 * application never names one, so its payments behave as before.
 */
final class SingleOwner implements PaymentOwnerContext
{
    private ?string $current = null;

    public function current(): ?string
    {
        return $this->current;
    }

    public function run(?string $owner, Closure $callback): mixed
    {
        $previous = $this->current;
        $this->current = $owner === '' ? null : $owner;

        try {
            return $callback();
        } finally {
            $this->current = $previous;
        }
    }
}
