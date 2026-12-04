<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Gateways\PayPal;

/** PayPal's REST API, as the gateway uses it (docs/gateways/paypal.md). */
interface PayPalClientInterface
{
    /**
     * @param  array<mixed>  $order
     * @return array<mixed>
     */
    public function createOrder(array $order, string $requestId): array;

    /**
     * @return array<mixed>
     */
    public function getOrder(string $orderId): array;

    /**
     * @return array<mixed>
     */
    public function captureOrder(string $orderId, string $requestId): array;

    /**
     * @param  array<mixed>  $body
     * @return array<mixed>
     */
    public function refundCapture(string $captureId, array $body, string $requestId): array;

    /**
     * Asks PayPal whether a webhook it sent is genuine.
     *
     * @param  array<string, string>  $transmission  auth_algo, cert_url, transmission_id, transmission_sig, transmission_time
     */
    public function verifyWebhookSignature(array $transmission, string $webhookId, string $rawEvent): bool;
}
