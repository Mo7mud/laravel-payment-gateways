<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Mo7mud\LaravelPaymentGateway\Ownership\PaymentOwnership;

/**
 * Base for package events. Events carry scalars only (serialisable for queued
 * listeners) and are dispatched after the database transaction commits.
 *
 * $owner is the public key of the payment's owner (null without owners), so a
 * listener, queued or not, handles the event as that owner.
 */
abstract class PaymentEvent implements ShouldDispatchAfterCommit
{
    public readonly ?string $owner;

    public function __construct(
        public readonly string $paymentReference,
        public readonly string $gateway,
    ) {
        $this->owner = PaymentOwnership::current();
    }
}
