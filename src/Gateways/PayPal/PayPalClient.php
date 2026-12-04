<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Gateways\PayPal;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Mo7mud\LaravelPaymentGateway\Gateways\PayPal\Exceptions\PayPalApiException;
use Mo7mud\LaravelPaymentGateway\Gateways\PayPal\Exceptions\PayPalConfigurationException;
use Throwable;

/**
 * PayPal's REST API: an OAuth access token from the client id and secret
 * (kept for the life of this instance), JSON requests, a PayPal-Request-Id
 * on every write so a repeat is harmless, and reads retried on transient
 * failures only.
 */
final class PayPalClient implements PayPalClientInterface
{
    private ?string $token = null;

    public function __construct(
        private readonly Factory $http,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $apiBaseUrl,
        private readonly int $timeout = 15,
        private readonly int $connectTimeout = 5,
        private readonly int $readRetries = 2,
    ) {}

    public function createOrder(array $order, string $requestId): array
    {
        return $this->request('post', '/v2/checkout/orders', $order, $requestId);
    }

    public function getOrder(string $orderId): array
    {
        return $this->request('get', '/v2/checkout/orders/'.rawurlencode($orderId));
    }

    public function captureOrder(string $orderId, string $requestId): array
    {
        return $this->request('post', '/v2/checkout/orders/'.rawurlencode($orderId).'/capture', null, $requestId);
    }

    public function refundCapture(string $captureId, array $body, string $requestId): array
    {
        return $this->request('post', '/v2/payments/captures/'.rawurlencode($captureId).'/refund', $body, $requestId);
    }

    public function verifyWebhookSignature(array $transmission, string $webhookId, string $rawEvent): bool
    {
        // The event goes back byte for byte: re-encoding it can change what PayPal signed.
        $fields = [];

        foreach (['auth_algo', 'cert_url', 'transmission_id', 'transmission_sig', 'transmission_time'] as $field) {
            $fields[] = json_encode($field).':'.json_encode($transmission[$field] ?? '');
        }

        $fields[] = '"webhook_id":'.json_encode($webhookId);
        $body = '{'.implode(',', $fields).',"webhook_event":'.$rawEvent.'}';

        return ($this->request('post', '/v1/notifications/verify-webhook-signature', null, null, $body)['verification_status'] ?? null) === 'SUCCESS';
    }

    /**
     * @param  array<mixed>|null  $body
     * @return array<mixed>
     */
    private function request(string $method, string $path, ?array $body = null, ?string $requestId = null, ?string $rawBody = null): array
    {
        try {
            $request = $this->http
                ->baseUrl(rtrim($this->apiBaseUrl, '/'))
                ->withToken($this->token())
                ->acceptJson()
                ->connectTimeout($this->connectTimeout)
                ->timeout($this->timeout);

            if ($requestId !== null) {
                $request = $request->withHeaders(['PayPal-Request-Id' => mb_substr($requestId, 0, 108)]);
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

            $response = match (true) {
                $method === 'get' => $request->get($path),
                $rawBody !== null => $request->withBody($rawBody, 'application/json')->post($path),
                // A capture takes an empty JSON object; an empty PHP array would be encoded as [].
                $body === null => $request->withBody('{}', 'application/json')->post($path),
                default => $request->asJson()->post($path, $body),
            };
        } catch (PayPalApiException|PayPalConfigurationException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new PayPalApiException('PayPal API request failed: '.$e::class, 0);
        }

        return $this->decode($response->json(), (string) $response->body(), $response->failed(), $response->status());
    }

    private function token(): string
    {
        if ($this->token !== null) {
            return $this->token;
        }

        if ($this->clientId === '' || $this->clientSecret === '') {
            throw new PayPalConfigurationException('PayPal client id and secret are required.');
        }

        try {
            $response = $this->http
                ->baseUrl(rtrim($this->apiBaseUrl, '/'))
                ->withBasicAuth($this->clientId, $this->clientSecret)
                ->asForm()
                ->acceptJson()
                ->connectTimeout($this->connectTimeout)
                ->timeout($this->timeout)
                ->post('/v1/oauth2/token', ['grant_type' => 'client_credentials']);
        } catch (Throwable $e) {
            throw new PayPalApiException('PayPal API request failed: '.$e::class, 0);
        }

        $json = $this->decode($response->json(), (string) $response->body(), $response->failed(), $response->status());
        $token = $json['access_token'] ?? null;

        if (! is_string($token) || $token === '') {
            throw new PayPalApiException('PayPal returned no access token.', $response->status());
        }

        return $this->token = $token;
    }

    /**
     * @return array<mixed>
     */
    private function decode(mixed $json, string $body, bool $failed, int $status): array
    {
        if (! is_array($json)) {
            $json = ['raw' => mb_substr($body, 0, 2000)];
        }

        if ($failed) {
            $message = $json['message'] ?? $json['error_description'] ?? 'PayPal API request failed.';

            throw new PayPalApiException(mb_substr((string) $message, 0, 300), $status, $json);
        }

        return $json;
    }
}
