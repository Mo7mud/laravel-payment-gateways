<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Tests\Support;

use Mo7mud\LaravelPaymentGateway\Gateways\PayPal\PayPalClientInterface;

/** Scriptable PayPal API: the order read back, the capture it becomes, and the calls made. */
final class FakePayPalClient implements PayPalClientInterface
{
    /** @var array<mixed> */
    public array $order = ['id' => 'ORDER-1', 'status' => 'CREATED', 'purchase_units' => [['reference_id' => 'PAY-1', 'amount' => ['currency_code' => 'USD', 'value' => '150.00']]]];

    /** @var array<mixed>|null */
    public ?array $created = null;

    /** @var list<string> */
    public array $captures = [];

    /** @var array<mixed>|null */
    public ?array $refunded = null;

    public ?string $refundKey = null;

    public bool $genuine = true;

    public ?string $verifiedEvent = null;

    public function createOrder(array $order, string $requestId): array
    {
        $this->created = $order;

        return ['id' => 'ORDER-1', 'status' => 'PAYER_ACTION_REQUIRED', 'links' => [
            ['rel' => 'self', 'href' => 'https://api-m.sandbox.paypal.com/v2/checkout/orders/ORDER-1'],
            ['rel' => 'payer-action', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=ORDER-1'],
        ]];
    }

    public function getOrder(string $orderId): array
    {
        return $this->order;
    }

    public function captureOrder(string $orderId, string $requestId): array
    {
        $this->captures[] = $requestId;
        $this->order['status'] = 'COMPLETED';
        $this->order['purchase_units'][0]['payments']['captures'] = [['id' => 'CAPTURE-1', 'status' => 'COMPLETED', 'amount' => ['currency_code' => 'USD', 'value' => '150.00']]];

        return $this->order;
    }

    public function refundCapture(string $captureId, array $body, string $requestId): array
    {
        $this->refunded = ['capture' => $captureId, ...$body];
        $this->refundKey = $requestId;

        return ['id' => 'REFUND-1', 'status' => 'COMPLETED', 'amount' => $body['amount'] ?? ['currency_code' => 'USD', 'value' => '150.00']];
    }

    public function verifyWebhookSignature(array $transmission, string $webhookId, string $rawEvent): bool
    {
        $this->verifiedEvent = $rawEvent;

        return $this->genuine;
    }
}
