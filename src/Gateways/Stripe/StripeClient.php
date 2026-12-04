<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Gateways\Stripe;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Mo7mud\LaravelPaymentGateway\Gateways\Stripe\Exceptions\StripeApiException;
use Mo7mud\LaravelPaymentGateway\Gateways\Stripe\Exceptions\StripeConfigurationException;
use Throwable;

/**
 * Stripe's REST API: form-encoded requests with the secret key as a bearer
 * token, an Idempotency-Key on every create, and reads retried on transient
 * failures only.
 */
final class StripeClient implements StripeClientInterface
{
    public function __construct(
        private readonly Factory $http,
        private readonly string $secretKey,
        private readonly string $apiBaseUrl = 'https://api.stripe.com',
        private readonly int $timeout = 15,
        private readonly int $connectTimeout = 5,
        private readonly int $readRetries = 2,
    ) {}

    public function createCheckoutSession(array $params, string $idempotencyKey): array
    {
        return $this->request('post', '/v1/checkout/sessions', $params, $idempotencyKey);
    }

    public function getCheckoutSession(string $sessionId): array
    {
        return $this->request('get', '/v1/checkout/sessions/'.rawurlencode($sessionId).'?'.http_build_query(['expand' => ['payment_intent.latest_charge']]));
    }

    public function expireCheckoutSession(string $sessionId): array
    {
        return $this->request('post', '/v1/checkout/sessions/'.rawurlencode($sessionId).'/expire', []);
    }

    public function createRefund(array $params, ?string $idempotencyKey): array
    {
        return $this->request('post', '/v1/refunds', $params, $idempotencyKey);
    }

    /**
     * @param  array<mixed>|null  $body
     * @return array<mixed>
     */
    private function request(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): array
    {
        if ($this->secretKey === '') {
            throw new StripeConfigurationException('Stripe secret key is required.');
        }

        try {
            $request = $this->http
                ->baseUrl(rtrim($this->apiBaseUrl, '/'))
                ->withToken($this->secretKey)
                ->acceptJson()
                ->asForm()
                ->connectTimeout($this->connectTimeout)
                ->timeout($this->timeout);

            if ($idempotencyKey !== null && $idempotencyKey !== '') {
                $request = $request->withHeaders(['Idempotency-Key' => mb_substr($idempotencyKey, 0, 255)]);
            }

            if ($method === 'get' && $this->readRetries > 0) {
                $request = $request->retry(
                    array_slice([300, 1000, 3000], 0, $this->readRetries),
                    0,
                    static fn (Throwable $e): bool => $e instanceof ConnectionException
                        || ($e instanceof RequestException && in_array($e->response->status(), [429, 500, 502, 503, 504], true)),
                    false,
                );
            }

            $response = $method === 'get' ? $request->get($path) : $request->post($path, $body ?? []);
        } catch (Throwable $e) {
            throw new StripeApiException('Stripe API request failed: '.$e::class, 0);
        }

        $json = $response->json();
        if (! is_array($json)) {
            $json = ['raw' => mb_substr((string) $response->body(), 0, 2000)];
        }

        if ($response->failed()) {
            $message = $json['error']['message'] ?? 'Stripe API request failed.';

            throw new StripeApiException(mb_substr((string) $message, 0, 300), $response->status(), $json);
        }

        return $json;
    }
}
