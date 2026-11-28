<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Ownership;

use Closure;
use Illuminate\Container\Container;
use Mo7mud\LaravelPaymentGateway\Contracts\PaymentOwnerContext;
use Mo7mud\LaravelPaymentGateway\Exceptions\MissingPaymentOwnerException;
use Mo7mud\LaravelPaymentGateway\Support\PackageConfig;
use Throwable;

/**
 * How package tables follow the owner in context: queries are limited to it,
 * new rows take it, and with owners.required on, a missing owner fails closed.
 * Only the package's own scheduled work reads across owners, through
 * acrossOwners(), and then handles each payment as its owner.
 */
final class PaymentOwnership
{
    private static int $acrossOwners = 0;

    /** The owner key stored on rows of a payment without an owner. */
    public const NONE = '';

    public static function context(): ?PaymentOwnerContext
    {
        try {
            $container = Container::getInstance();
            if ($container->bound(PaymentOwnerContext::class)) {
                return $container->make(PaymentOwnerContext::class);
            }
        } catch (Throwable) {
            // Outside a booted application (plain unit tests).
        }

        return null;
    }

    public static function current(): ?string
    {
        $owner = self::context()?->current();

        return $owner === null || $owner === '' ? null : $owner;
    }

    public static function required(): bool
    {
        return filter_var(PackageConfig::get('owners.required', false), FILTER_VALIDATE_BOOLEAN);
    }

    public static function isAcrossOwners(): bool
    {
        return self::$acrossOwners > 0;
    }

    /**
     * The owner a query is limited to, or null for no limit. Throws when an
     * owner is required and none is in context.
     */
    public static function scope(): ?string
    {
        $owner = self::current();
        if ($owner !== null || self::isAcrossOwners()) {
            return $owner;
        }

        if (self::required()) {
            throw MissingPaymentOwnerException::make();
        }

        return null;
    }

    /**
     * Reads every owner's rows: for the package's scheduled commands only,
     * which then handle each payment through runAs().
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public static function acrossOwners(Closure $callback): mixed
    {
        self::$acrossOwners++;

        try {
            return $callback();
        } finally {
            self::$acrossOwners--;
        }
    }

    /**
     * Runs $callback as the owner stored on a row, so its queries and its
     * gateway credentials are that owner's.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public static function runAs(?string $owner, Closure $callback): mixed
    {
        $owner = $owner === self::NONE ? null : $owner;
        $context = self::context();

        if ($context === null) {
            return $callback();
        }

        $previous = self::$acrossOwners;
        self::$acrossOwners = 0;

        try {
            return $context->run($owner, $callback);
        } finally {
            self::$acrossOwners = $previous;
        }
    }
}
