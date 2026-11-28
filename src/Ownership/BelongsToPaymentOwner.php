<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Ownership;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Mo7mud\LaravelPaymentGateway\Exceptions\MissingPaymentOwnerException;

/**
 * For package models: queries see the current owner's rows only, and a new
 * row takes the current owner. The column holds the owner's public key, or
 * an empty string without an owner.
 *
 * @property string $owner_key
 */
trait BelongsToPaymentOwner
{
    public static function bootBelongsToPaymentOwner(): void
    {
        static::addGlobalScope('payment-owner', static function (Builder $query): void {
            $owner = PaymentOwnership::scope();
            if ($owner !== null) {
                $query->where($query->qualifyColumn('owner_key'), $owner);
            }
        });

        static::creating(static function (Model $model): void {
            $owner = PaymentOwnership::current();
            if ($owner === null && PaymentOwnership::required()) {
                throw MissingPaymentOwnerException::make();
            }

            $model->setAttribute('owner_key', $owner ?? PaymentOwnership::NONE);
        });
    }
}
