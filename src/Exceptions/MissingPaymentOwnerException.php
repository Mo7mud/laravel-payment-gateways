<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Exceptions;

use RuntimeException;

/**
 * payment-gateway.owners.required is on and a package table was read or
 * written without an owner in context: failing closed instead of reaching
 * every owner's payments.
 */
final class MissingPaymentOwnerException extends RuntimeException implements PaymentGatewayExceptionInterface
{
    public static function make(): self
    {
        return new self('No payment owner in context, and payment-gateway.owners.required is on.');
    }
}
