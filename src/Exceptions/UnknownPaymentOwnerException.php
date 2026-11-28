<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Exceptions;

use RuntimeException;

/** The owner named by a route or a stored payment does not exist. */
final class UnknownPaymentOwnerException extends RuntimeException implements PaymentGatewayExceptionInterface
{
    public static function for(string $owner): self
    {
        return new self(sprintf('Payment owner [%s] does not exist.', mb_substr($owner, 0, 64)));
    }
}
