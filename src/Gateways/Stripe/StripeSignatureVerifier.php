<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Gateways\Stripe;

use Mo7mud\LaravelPaymentGateway\Exceptions\WebhookVerificationException;

/**
 * Stripe's webhook signature: the Stripe-Signature header holds a timestamp
 * (t) and one or more v1 signatures, each an HMAC-SHA256 of "{t}.{raw body}"
 * with the endpoint's signing secret. Events older than the tolerance are
 * refused, so a captured one cannot be replayed.
 */
final class StripeSignatureVerifier
{
    public function __construct(
        private readonly string $secret,
        private readonly int $toleranceSeconds = 300,
    ) {}

    /**
     * @param  array<mixed>  $headers
     * @return array<mixed> the event, decoded from the very bytes that were signed
     */
    public function verify(string $rawBody, array $headers, ?int $now = null): array
    {
        if ($this->secret === '') {
            throw new WebhookVerificationException('Stripe webhook signing secret is not configured.');
        }

        $header = $this->header($headers, 'stripe-signature');
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $signatures === []) {
            throw new WebhookVerificationException('Stripe webhook signature header is missing or malformed.');
        }

        if (abs(($now ?? time()) - $timestamp) > $this->toleranceSeconds) {
            throw new WebhookVerificationException('Stripe webhook timestamp is outside the tolerance.');
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$rawBody, $this->secret);
        $valid = false;

        foreach ($signatures as $signature) {
            $valid = hash_equals($expected, $signature) || $valid;
        }

        if (! $valid) {
            throw new WebhookVerificationException('Stripe webhook signature does not match.');
        }

        $event = json_decode($rawBody, true);

        if (! is_array($event)) {
            throw new WebhookVerificationException('Stripe webhook body is not JSON.');
        }

        return $event;
    }

    /**
     * @param  array<mixed>  $headers
     */
    private function header(array $headers, string $name): string
    {
        foreach ($headers as $key => $value) {
            if (is_string($key) && strtolower($key) === $name) {
                $value = is_array($value) ? reset($value) : $value;

                return is_scalar($value) ? (string) $value : '';
            }
        }

        return '';
    }
}
