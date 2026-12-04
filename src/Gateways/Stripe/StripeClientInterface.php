<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Gateways\Stripe;

/** Stripe's REST API, as the gateway uses it (docs/gateways/stripe.md). */
interface StripeClientInterface
{
    /**
     * @param  array<mixed>  $params
     * @return array<mixed>
     */
    public function createCheckoutSession(array $params, string $idempotencyKey): array;

    /**
     * The session with its payment intent and that intent's latest charge expanded.
     *
     * @return array<mixed>
     */
    public function getCheckoutSession(string $sessionId): array;

    /**
     * @return array<mixed>
     */
    public function expireCheckoutSession(string $sessionId): array;

    /**
     * @param  array<mixed>  $params
     * @return array<mixed>
     */
    public function createRefund(array $params, ?string $idempotencyKey): array;
}
