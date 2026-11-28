<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Contracts;

use Closure;

/**
 * Who owns the payments being handled right now (a tenant, a merchant, an
 * account). Every package table carries the owner's public key, every query
 * is limited to it, and gateway credentials are resolved for it.
 *
 * The default implementation has no owner, which keeps a single application
 * working as before. A multi-tenant application binds its own: current()
 * returns the public key of the tenant in context, and run() switches the
 * application to the owner of a stored payment (webhooks, scheduled commands).
 */
interface PaymentOwnerContext
{
    /** The public key of the current owner, or null when there is none. */
    public function current(): ?string;

    /**
     * Runs $callback as $owner and restores the previous owner afterwards.
     * Throws UnknownPaymentOwnerException when $owner does not exist.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function run(?string $owner, Closure $callback): mixed;
}
