<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Tests\Unit\Gateways\Stripe;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Mo7mud\LaravelPaymentGateway\DTOs\CreatePaymentRequest;
use Mo7mud\LaravelPaymentGateway\DTOs\CustomerData;
use Mo7mud\LaravelPaymentGateway\DTOs\PaymentReturnRequest;
use Mo7mud\LaravelPaymentGateway\DTOs\PaymentStatusRequest;
use Mo7mud\LaravelPaymentGateway\DTOs\RefundPaymentRequest;
use Mo7mud\LaravelPaymentGateway\DTOs\WebhookRequest;
use Mo7mud\LaravelPaymentGateway\Enums\PaymentStatus;
use Mo7mud\LaravelPaymentGateway\Enums\RefundStatus;
use Mo7mud\LaravelPaymentGateway\Enums\WebhookEventKind;
use Mo7mud\LaravelPaymentGateway\Exceptions\WebhookVerificationException;
use Mo7mud\LaravelPaymentGateway\Gateways\Stripe\StripeClient;
use Mo7mud\LaravelPaymentGateway\Gateways\Stripe\StripeGateway;
use Mo7mud\LaravelPaymentGateway\Gateways\Stripe\StripeSignatureVerifier;
use Mo7mud\LaravelPaymentGateway\Tests\Support\FakeStripeClient;
use Mo7mud\LaravelPaymentGateway\ValueObjects\Currency;
use Mo7mud\LaravelPaymentGateway\ValueObjects\Money;
use PHPUnit\Framework\TestCase;

final class StripeGatewayTest extends TestCase
{
    private const SECRET = 'whsec_test';

    private FakeStripeClient $client;

    private StripeGateway $gateway;

    protected function setUp(): void
    {
        $this->client = new FakeStripeClient;
        $this->gateway = new StripeGateway($this->client, new StripeSignatureVerifier(self::SECRET), ['return_url' => 'https://shop.example/return?x=1']);
    }

    public function test_it_opens_a_checkout_session_for_the_exact_amount(): void
    {
        $result = $this->gateway->createPayment(new CreatePaymentRequest(
            paymentReference: 'PAY-1',
            amount: Money::fromMinorUnits(15000, Currency::fromIso('USD')),
            customer: new CustomerData(email: 'buyer@example.com'),
        ));

        $this->assertSame(PaymentStatus::PENDING, $result->status);
        $this->assertSame('cs_test_1', $result->gatewayReference);
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_1', $result->checkoutUrl);
        $this->assertSame('https://shop.example/return?x=1&session_id={CHECKOUT_SESSION_ID}', $this->client->created['success_url'] ?? null);
        $this->assertSame(15000, $this->client->created['line_items'][0]['price_data']['unit_amount'] ?? null);
        $this->assertSame('usd', $this->client->created['line_items'][0]['price_data']['currency'] ?? null);
        $this->assertSame('PAY-1', $this->client->created['client_reference_id'] ?? null);
        $this->assertSame('buyer@example.com', $this->client->created['customer_email'] ?? null);
        $this->assertSame('create-PAY-1', $this->client->createKey);
    }

    public function test_it_maps_the_session_read_back(): void
    {
        $request = new PaymentStatusRequest('PAY-1', 'cs_test_1');

        $this->assertSame(PaymentStatus::PENDING, $this->gateway->getPaymentStatus($request)->status);

        $this->client->session = [...$this->client->session, 'status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => ['id' => 'pi_1', 'latest_charge' => ['amount_refunded' => 0]]];
        $paid = $this->gateway->getPaymentStatus($request);
        $this->assertSame(PaymentStatus::SUCCEEDED, $paid->status);
        $this->assertSame('pi_1', $paid->gatewayTransactionId);
        $this->assertSame(15000, $paid->paidAmount?->minorAmount);
        $this->assertSame('PAY-1', $paid->merchantOrderReference);

        $this->client->session['payment_intent']['latest_charge']['amount_refunded'] = 5000;
        $this->assertSame(PaymentStatus::PARTIALLY_REFUNDED, $this->gateway->getPaymentStatus($request)->status);

        $this->client->session['payment_intent']['latest_charge']['amount_refunded'] = 15000;
        $this->assertSame(PaymentStatus::REFUNDED, $this->gateway->getPaymentStatus($request)->status);

        $this->client->session = ['id' => 'cs_test_1', 'status' => 'expired', 'payment_status' => 'unpaid'];
        $this->assertSame(PaymentStatus::EXPIRED, $this->gateway->getPaymentStatus($request)->status);

        $this->client->session = ['id' => 'cs_test_1', 'status' => 'complete', 'payment_status' => 'unpaid'];
        $this->assertSame(PaymentStatus::PROCESSING, $this->gateway->getPaymentStatus($request)->status);
    }

    public function test_cancelling_closes_an_open_session_and_keeps_a_paid_one(): void
    {
        $request = new PaymentStatusRequest('PAY-1', 'cs_test_1');

        $this->assertNull($this->gateway->cancelPayment($request)->status);
        $this->assertSame(['cs_test_1'], $this->client->expired);

        $this->client->refuseExpire = true;
        $this->client->session = [...$this->client->session, 'status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_1'];
        $this->assertSame(PaymentStatus::SUCCEEDED, $this->gateway->cancelPayment($request)->status);
    }

    public function test_it_refunds_the_payment_intent_with_the_idempotency_key(): void
    {
        $result = $this->gateway->refund(new RefundPaymentRequest(
            paymentReference: 'PAY-1',
            amount: Money::fromMinorUnits(5000, Currency::fromIso('USD')),
            reason: 'Customer asked',
            idempotencyKey: 'refund-uuid',
            metadata: ['gateway_transaction_id' => 'pi_1'],
        ));

        $this->assertSame(RefundStatus::SUCCEEDED, $result->status);
        $this->assertSame('re_1', $result->refundReference);
        $this->assertSame(['payment_intent' => 'pi_1', 'amount' => 5000, 'metadata' => ['payment_reference' => 'PAY-1', 'reason' => 'Customer asked']], $this->client->refunded);
        $this->assertSame('refund-uuid', $this->client->refundKey);
    }

    public function test_the_return_only_names_the_session(): void
    {
        $result = $this->gateway->handleReturn(new PaymentReturnRequest(['session_id' => 'cs_test_1', 'status' => 'paid']));

        $this->assertSame('cs_test_1', $result->gatewayReference);
        $this->assertSame(PaymentStatus::PENDING, $result->observedStatus);
        $this->assertFalse($result->signatureVerified);
        $this->assertSame(['session_id' => 'cs_test_1'], $result->rawQuery);
    }

    public function test_a_signed_webhook_is_read_and_still_confirmed_with_the_api(): void
    {
        $body = (string) json_encode(['id' => 'evt_1', 'type' => 'checkout.session.completed', 'created' => time(), 'data' => ['object' => [
            'id' => 'cs_test_1', 'payment_status' => 'paid', 'amount_total' => 15000, 'currency' => 'usd', 'client_reference_id' => 'PAY-1',
            'metadata' => ['payment_reference' => 'PAY-1'], 'payment_intent' => 'pi_1',
        ]]]);

        $result = $this->gateway->handleWebhook(new WebhookRequest([], ['Stripe-Signature' => [$this->sign($body)]], rawBody: $body));

        $this->assertSame(WebhookEventKind::PAYMENT, $result->kind);
        $this->assertSame(PaymentStatus::SUCCEEDED, $result->status);
        $this->assertSame('PAY-1', $result->paymentReference);
        $this->assertSame('cs_test_1', $result->gatewayReference);
        $this->assertTrue($result->requiresVerification);
        $this->assertSame('stripe:evt_1', $result->eventId);
    }

    public function test_other_events_are_ignored(): void
    {
        $body = (string) json_encode(['id' => 'evt_2', 'type' => 'customer.created', 'created' => time(), 'data' => ['object' => ['id' => 'cus_1']]]);

        $result = $this->gateway->handleWebhook(new WebhookRequest([], ['stripe-signature' => $this->sign($body)], rawBody: $body));

        $this->assertSame(WebhookEventKind::IGNORED, $result->kind);
        $this->assertNull($result->status);
    }

    public function test_a_webhook_with_a_wrong_or_old_signature_is_refused(): void
    {
        $body = (string) json_encode(['id' => 'evt_1', 'type' => 'checkout.session.completed']);

        foreach ([
            ['stripe-signature' => 't='.time().',v1='.hash_hmac('sha256', time().'.'.$body, 'another-secret')],
            ['stripe-signature' => $this->sign($body, time() - 3600)],
            ['stripe-signature' => $this->sign($body.' ')],
            [],
        ] as $headers) {
            try {
                $this->gateway->handleWebhook(new WebhookRequest([], $headers, rawBody: $body));
                $this->fail('The webhook was accepted.');
            } catch (WebhookVerificationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(WebhookVerificationException::class);
        (new StripeGateway($this->client, new StripeSignatureVerifier(''), []))->handleWebhook(new WebhookRequest([], ['stripe-signature' => $this->sign($body)], rawBody: $body));
    }

    public function test_the_client_sends_the_key_form_encoded_with_the_idempotency_key(): void
    {
        $http = new Factory;
        $http->fake(['api.stripe.com/*' => $http->response(['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/x'])]);

        (new StripeClient($http, 'sk_test_1'))->createCheckoutSession(['mode' => 'payment', 'line_items' => [['quantity' => 1]]], 'create-PAY-1');

        $http->assertSent(fn (Request $request): bool => $request->url() === 'https://api.stripe.com/v1/checkout/sessions'
            && $request->hasHeader('Authorization', 'Bearer sk_test_1')
            && $request->hasHeader('Idempotency-Key', 'create-PAY-1')
            && $request->isForm()
            && str_contains(urldecode($request->body()), 'line_items[0][quantity]=1'));
    }

    private function sign(string $body, ?int $at = null): string
    {
        $at ??= time();

        return 't='.$at.',v1='.hash_hmac('sha256', $at.'.'.$body, self::SECRET);
    }
}
