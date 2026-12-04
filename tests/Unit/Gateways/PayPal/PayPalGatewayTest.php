<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Tests\Unit\Gateways\PayPal;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Mo7mud\LaravelPaymentGateway\DTOs\CreatePaymentRequest;
use Mo7mud\LaravelPaymentGateway\DTOs\PaymentReturnRequest;
use Mo7mud\LaravelPaymentGateway\DTOs\PaymentStatusRequest;
use Mo7mud\LaravelPaymentGateway\DTOs\RefundPaymentRequest;
use Mo7mud\LaravelPaymentGateway\DTOs\WebhookRequest;
use Mo7mud\LaravelPaymentGateway\Enums\PaymentStatus;
use Mo7mud\LaravelPaymentGateway\Enums\RefundStatus;
use Mo7mud\LaravelPaymentGateway\Enums\WebhookEventKind;
use Mo7mud\LaravelPaymentGateway\Exceptions\WebhookVerificationException;
use Mo7mud\LaravelPaymentGateway\Gateways\PayPal\PayPalClient;
use Mo7mud\LaravelPaymentGateway\Gateways\PayPal\PayPalGateway;
use Mo7mud\LaravelPaymentGateway\Tests\Support\FakePayPalClient;
use Mo7mud\LaravelPaymentGateway\ValueObjects\Currency;
use Mo7mud\LaravelPaymentGateway\ValueObjects\Money;
use PHPUnit\Framework\TestCase;

final class PayPalGatewayTest extends TestCase
{
    private const HEADERS = [
        'paypal-auth-algo' => ['SHA256withRSA'],
        'paypal-cert-url' => ['https://api.sandbox.paypal.com/v1/notifications/certs/CERT-1'],
        'paypal-transmission-id' => ['T-1'],
        'paypal-transmission-sig' => ['SIG'],
        'paypal-transmission-time' => ['2026-12-04T10:00:00Z'],
    ];

    private FakePayPalClient $client;

    private PayPalGateway $gateway;

    protected function setUp(): void
    {
        $this->client = new FakePayPalClient;
        $this->gateway = new PayPalGateway($this->client, ['return_url' => 'https://shop.example/return', 'webhook_id' => 'WH-1']);
    }

    public function test_it_creates_an_order_in_the_currency_scale(): void
    {
        $result = $this->gateway->createPayment(new CreatePaymentRequest('PAY-1', Money::fromMinorUnits(15000, Currency::fromIso('USD'))));

        $this->assertSame('ORDER-1', $result->gatewayReference);
        $this->assertSame('https://www.sandbox.paypal.com/checkoutnow?token=ORDER-1', $result->checkoutUrl);
        $this->assertSame(['currency_code' => 'USD', 'value' => '150.00'], $this->client->created['purchase_units'][0]['amount'] ?? null);
        $this->assertSame('PAY-1', $this->client->created['purchase_units'][0]['reference_id'] ?? null);
        $this->assertSame('CAPTURE', $this->client->created['intent'] ?? null);
        $this->assertSame('https://shop.example/return', $this->client->created['payment_source']['paypal']['experience_context']['return_url'] ?? null);
    }

    public function test_an_approved_order_is_captured_once_and_reported_paid(): void
    {
        $request = new PaymentStatusRequest('PAY-1', 'ORDER-1');

        $this->assertSame(PaymentStatus::PENDING, $this->gateway->getPaymentStatus($request)->status);
        $this->assertSame([], $this->client->captures);

        $this->client->order['status'] = 'APPROVED';
        $paid = $this->gateway->getPaymentStatus($request);

        $this->assertSame(PaymentStatus::SUCCEEDED, $paid->status);
        $this->assertSame('CAPTURE-1', $paid->gatewayTransactionId);
        $this->assertSame(15000, $paid->paidAmount?->minorAmount);
        $this->assertSame('PAY-1', $paid->merchantOrderReference);
        $this->assertSame(['capture-ORDER-1'], $this->client->captures);

        // Read again: already completed, so no second capture.
        $this->gateway->getPaymentStatus($request);
        $this->assertSame(['capture-ORDER-1'], $this->client->captures);
    }

    public function test_it_maps_refunds_pending_captures_and_voided_orders(): void
    {
        $request = new PaymentStatusRequest('PAY-1', 'ORDER-1');
        $unit = ['reference_id' => 'PAY-1', 'payments' => [
            'captures' => [['id' => 'CAPTURE-1', 'status' => 'PARTIALLY_REFUNDED', 'amount' => ['currency_code' => 'USD', 'value' => '150.00']]],
            'refunds' => [['status' => 'COMPLETED', 'amount' => ['currency_code' => 'USD', 'value' => '50.00']], ['status' => 'PENDING', 'amount' => ['currency_code' => 'USD', 'value' => '10.00']]],
        ]];

        $this->client->order = ['id' => 'ORDER-1', 'status' => 'COMPLETED', 'purchase_units' => [$unit]];
        $partial = $this->gateway->getPaymentStatus($request);
        $this->assertSame(PaymentStatus::PARTIALLY_REFUNDED, $partial->status);
        $this->assertSame(5000, $partial->refundedAmount?->minorAmount);

        $unit['payments']['captures'][0]['status'] = 'PENDING';
        $this->client->order['purchase_units'] = [$unit];
        $this->assertSame(PaymentStatus::PROCESSING, $this->gateway->getPaymentStatus($request)->status);

        $this->client->order = ['id' => 'ORDER-1', 'status' => 'VOIDED', 'purchase_units' => [['reference_id' => 'PAY-1']]];
        $this->assertSame(PaymentStatus::FAILED, $this->gateway->getPaymentStatus($request)->status);
    }

    public function test_cancelling_leaves_the_closing_to_the_package_unless_paid(): void
    {
        $request = new PaymentStatusRequest('PAY-1', 'ORDER-1');

        $this->assertNull($this->gateway->cancelPayment($request)->status);

        $this->client->captureOrder('ORDER-1', 'capture-ORDER-1');
        $this->assertSame(PaymentStatus::SUCCEEDED, $this->gateway->cancelPayment($request)->status);
    }

    public function test_it_refunds_the_capture(): void
    {
        $result = $this->gateway->refund(new RefundPaymentRequest(
            paymentReference: 'PAY-1',
            amount: Money::fromMinorUnits(5000, Currency::fromIso('USD')),
            reason: 'Customer asked',
            idempotencyKey: 'refund-uuid',
            metadata: ['gateway_transaction_id' => 'CAPTURE-1'],
        ));

        $this->assertSame(RefundStatus::SUCCEEDED, $result->status);
        $this->assertSame(5000, $result->amount?->minorAmount);
        $this->assertSame(['capture' => 'CAPTURE-1', 'amount' => ['currency_code' => 'USD', 'value' => '50.00'], 'note_to_payer' => 'Customer asked'], $this->client->refunded);
        $this->assertSame('refund-uuid', $this->client->refundKey);
    }

    public function test_the_return_only_names_the_order(): void
    {
        $result = $this->gateway->handleReturn(new PaymentReturnRequest(['token' => 'ORDER-1', 'PayerID' => 'P-1', 'status' => 'paid']));

        $this->assertSame('ORDER-1', $result->gatewayReference);
        $this->assertSame(PaymentStatus::PENDING, $result->observedStatus);
        $this->assertFalse($result->signatureVerified);
    }

    public function test_a_webhook_paypal_confirms_is_read_and_still_confirmed_with_the_api(): void
    {
        $body = (string) json_encode(['id' => 'WH-EVT-1', 'event_type' => 'PAYMENT.CAPTURE.COMPLETED', 'create_time' => '2026-12-04T10:00:00Z', 'resource' => [
            'id' => 'CAPTURE-1', 'status' => 'COMPLETED', 'custom_id' => 'PAY-1', 'amount' => ['currency_code' => 'USD', 'value' => '150.00'],
            'supplementary_data' => ['related_ids' => ['order_id' => 'ORDER-1']],
        ]]);

        $result = $this->gateway->handleWebhook(new WebhookRequest([], self::HEADERS, rawBody: $body));

        $this->assertSame($body, $this->client->verifiedEvent);
        $this->assertSame(WebhookEventKind::PAYMENT, $result->kind);
        $this->assertSame(PaymentStatus::SUCCEEDED, $result->status);
        $this->assertSame('PAY-1', $result->paymentReference);
        $this->assertSame('ORDER-1', $result->gatewayReference);
        $this->assertSame(15000, $result->amount?->minorAmount);
        $this->assertTrue($result->requiresVerification);
    }

    public function test_a_webhook_paypal_does_not_confirm_is_refused(): void
    {
        $body = (string) json_encode(['id' => 'WH-EVT-1', 'event_type' => 'CHECKOUT.ORDER.COMPLETED']);
        $this->client->genuine = false;

        foreach ([[self::HEADERS, $this->gateway], [[], $this->gateway], [self::HEADERS, new PayPalGateway($this->client, [])]] as [$headers, $gateway]) {
            try {
                $gateway->handleWebhook(new WebhookRequest([], $headers, rawBody: $body));
                $this->fail('The webhook was accepted.');
            } catch (WebhookVerificationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_client_takes_a_token_and_sends_the_event_back_unchanged(): void
    {
        $http = new Factory;
        $http->fake([
            '*/v1/oauth2/token' => $http->response(['access_token' => 'TOKEN-1']),
            '*/v1/notifications/verify-webhook-signature' => $http->response(['verification_status' => 'SUCCESS']),
        ]);
        $event = '{"id":"WH-EVT-1","resource":{"amount":{"value":"150.00"}}}';

        $genuine = (new PayPalClient($http, 'client', 'secret', 'https://api-m.sandbox.paypal.com'))
            ->verifyWebhookSignature(['auth_algo' => 'SHA256withRSA', 'cert_url' => 'https://x', 'transmission_id' => 'T-1', 'transmission_sig' => 'SIG', 'transmission_time' => 'now'], 'WH-1', $event);

        $this->assertTrue($genuine);
        $http->assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v1/oauth2/token') && $request->hasHeader('Authorization', 'Basic '.base64_encode('client:secret')));
        $http->assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/verify-webhook-signature')
            && $request->hasHeader('Authorization', 'Bearer TOKEN-1')
            && str_ends_with($request->body(), '"webhook_id":"WH-1","webhook_event":'.$event.'}'));
    }
}
