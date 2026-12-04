<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Tests\Support;

use Mo7mud\LaravelPaymentGateway\Gateways\Stripe\Exceptions\StripeApiException;
use Mo7mud\LaravelPaymentGateway\Gateways\Stripe\StripeClientInterface;

/** Scriptable Stripe API: the session read back, and the calls made. */
final class FakeStripeClient implements StripeClientInterface
{
    /** @var array<mixed> */
    public array $session = ['id' => 'cs_test_1', 'status' => 'open', 'payment_status' => 'unpaid', 'amount_total' => 15000, 'currency' => 'usd', 'client_reference_id' => 'PAY-1'];

    /** @var array<mixed>|null */
    public ?array $created = null;

    public ?string $createKey = null;

    /** @var list<string> */
    public array $expired = [];

    public bool $refuseExpire = false;

    /** @var array<mixed>|null */
    public ?array $refunded = null;

    public ?string $refundKey = null;

    public function createCheckoutSession(array $params, string $idempotencyKey): array
    {
        $this->created = $params;
        $this->createKey = $idempotencyKey;

        return ['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1', 'status' => 'open', 'expires_at' => 1_800_000_000];
    }

    public function getCheckoutSession(string $sessionId): array
    {
        return $this->session;
    }

    public function expireCheckoutSession(string $sessionId): array
    {
        $this->expired[] = $sessionId;

        if ($this->refuseExpire) {
            throw new StripeApiException('Only Checkout Sessions with a status of open can be expired.', 400);
        }

        $this->session['status'] = 'expired';

        return $this->session;
    }

    public function createRefund(array $params, ?string $idempotencyKey): array
    {
        $this->refunded = $params;
        $this->refundKey = $idempotencyKey;

        return ['id' => 're_1', 'status' => 'succeeded', 'amount' => $params['amount'] ?? 15000, 'currency' => 'usd', 'created' => 1_800_000_000];
    }
}
