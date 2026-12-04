<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Gateways\Stripe;

use DateTimeImmutable;
use Mo7mud\LaravelPaymentGateway\Contracts\DeclaresReservedMetadataKeys;
use Mo7mud\LaravelPaymentGateway\Contracts\PaymentCancellationInterface;
use Mo7mud\LaravelPaymentGateway\Contracts\PaymentCreatorInterface;
use Mo7mud\LaravelPaymentGateway\Contracts\PaymentGatewayInterface;
use Mo7mud\LaravelPaymentGateway\Contracts\PaymentReconciliationInterface;
use Mo7mud\LaravelPaymentGateway\Contracts\PaymentRefundInterface;
use Mo7mud\LaravelPaymentGateway\Contracts\PaymentReturnHandlerInterface;
use Mo7mud\LaravelPaymentGateway\Contracts\PaymentStatusProviderInterface;
use Mo7mud\LaravelPaymentGateway\Contracts\WebhookHandlerInterface;
use Mo7mud\LaravelPaymentGateway\DTOs\CreatePaymentRequest;
use Mo7mud\LaravelPaymentGateway\DTOs\PaymentCreationResult;
use Mo7mud\LaravelPaymentGateway\DTOs\PaymentReturnRequest;
use Mo7mud\LaravelPaymentGateway\DTOs\PaymentReturnResult;
use Mo7mud\LaravelPaymentGateway\DTOs\PaymentStatusRequest;
use Mo7mud\LaravelPaymentGateway\DTOs\PaymentStatusResult;
use Mo7mud\LaravelPaymentGateway\DTOs\RefundPaymentRequest;
use Mo7mud\LaravelPaymentGateway\DTOs\RefundResult;
use Mo7mud\LaravelPaymentGateway\DTOs\WebhookRequest;
use Mo7mud\LaravelPaymentGateway\DTOs\WebhookResult;
use Mo7mud\LaravelPaymentGateway\Enums\GatewayName;
use Mo7mud\LaravelPaymentGateway\Enums\PaymentStatus;
use Mo7mud\LaravelPaymentGateway\Enums\RefundStatus;
use Mo7mud\LaravelPaymentGateway\Enums\WebhookEventKind;
use Mo7mud\LaravelPaymentGateway\Gateways\Stripe\Exceptions\StripeApiException;
use Mo7mud\LaravelPaymentGateway\Gateways\Stripe\Exceptions\StripeConfigurationException;
use Mo7mud\LaravelPaymentGateway\ValueObjects\Currency;
use Mo7mud\LaravelPaymentGateway\ValueObjects\GatewayCapabilities;
use Mo7mud\LaravelPaymentGateway\ValueObjects\Money;

/**
 * Stripe's hosted Checkout (docs/gateways/stripe.md): one Checkout Session
 * per payment. The return carries only the session id and is never trusted;
 * a webhook is accepted only with a valid signature, and its claim is still
 * confirmed by reading the session back. Amounts are in minor units, as
 * Stripe takes them.
 */
final class StripeGateway implements DeclaresReservedMetadataKeys, PaymentCancellationInterface, PaymentCreatorInterface, PaymentGatewayInterface, PaymentReconciliationInterface, PaymentRefundInterface, PaymentReturnHandlerInterface, PaymentStatusProviderInterface, WebhookHandlerInterface
{
    /** The events that move a payment; any other is recorded and ignored. */
    private const PAYMENT_EVENTS = [
        'checkout.session.completed',
        'checkout.session.async_payment_succeeded',
        'checkout.session.async_payment_failed',
        'checkout.session.expired',
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly StripeClientInterface $client,
        private readonly StripeSignatureVerifier $signatures,
        private readonly array $config = [],
    ) {}

    public function name(): GatewayName
    {
        return GatewayName::STRIPE;
    }

    public function capabilities(): GatewayCapabilities
    {
        return new GatewayCapabilities(
            hostedCheckout: true,
            statusQuery: true,
            reconciliation: true,
            webhooks: true,
            refunds: true,
            partialRefunds: true,
            returnHandling: true,
            cancellation: true,
        );
    }

    public function reservedMetadataKeys(): array
    {
        return ['stripe_session_id', 'stripe_payment_intent_id'];
    }

    public function createPayment(CreatePaymentRequest $request): PaymentCreationResult
    {
        $returnUrl = $request->returnUrl ?? $this->string('return_url');

        if ($returnUrl === '') {
            throw new StripeConfigurationException('Stripe needs a return URL (the request\'s or stripe.return_url).');
        }

        // Stripe puts the session id in place of the template when it sends the payer back.
        $successUrl = $returnUrl.(str_contains($returnUrl, '?') ? '&' : '?').'session_id={CHECKOUT_SESSION_ID}';
        $order = $request->merchantOrderReference();
        $description = $this->string('description') !== '' ? $this->string('description') : 'Payment '.$request->paymentReference;

        $session = $this->client->createCheckoutSession(array_filter([
            'mode' => 'payment',
            'success_url' => $successUrl,
            'cancel_url' => $request->cancelUrl ?? $successUrl,
            'client_reference_id' => $order,
            'customer_email' => $request->customer?->email,
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => strtolower($request->amount->currency->code),
                    'unit_amount' => $request->amount->minorAmount,
                    'product_data' => ['name' => mb_substr($description, 0, 250)],
                ],
            ]],
            'metadata' => ['payment_reference' => $request->paymentReference],
            'payment_intent_data' => ['metadata' => ['payment_reference' => $request->paymentReference]],
        ], static fn (mixed $value): bool => $value !== null && $value !== ''), 'create-'.$order);

        $id = $this->nullable($session['id'] ?? null);
        $url = $this->nullable($session['url'] ?? null);

        if ($id === null || $url === null) {
            throw new StripeApiException('Stripe returned no checkout page.', 0, $session);
        }

        return new PaymentCreationResult(
            paymentReference: $request->paymentReference,
            status: PaymentStatus::PENDING,
            checkoutUrl: $url,
            gatewayReference: $id,
            gatewayStatus: $this->nullable($session['status'] ?? null),
            expiresAt: $this->date($session['expires_at'] ?? null),
            amount: $request->amount,
            metadata: ['stripe_session_id' => $id],
        );
    }

    public function getPaymentStatus(PaymentStatusRequest $request): PaymentStatusResult
    {
        return $this->resultFrom($request, $this->client->getCheckoutSession($this->sessionId($request)));
    }

    public function reconcilePayment(PaymentStatusRequest $request): PaymentStatusResult
    {
        return $this->getPaymentStatus($request);
    }

    /**
     * Closes an open session, so it can no longer be paid. A session already
     * paid reports its payment; otherwise no status is given and the package
     * cancels the payment itself.
     */
    public function cancelPayment(PaymentStatusRequest $request): PaymentStatusResult
    {
        $sessionId = $this->sessionId($request);

        try {
            $this->client->expireCheckoutSession($sessionId);
        } catch (StripeApiException $e) {
            // Stripe refuses to expire a session that is no longer open; read it below.
            if ($e->isTransient()) {
                throw $e;
            }
        }

        $result = $this->resultFrom($request, $this->client->getCheckoutSession($sessionId));

        return $result->status !== null && $result->status->isPaid() ? $result : new PaymentStatusResult(
            paymentReference: $request->paymentReference,
            status: null,
            gatewayReference: $sessionId,
            gatewayStatus: $result->gatewayStatus,
            merchantOrderReference: $result->merchantOrderReference,
        );
    }

    public function refund(RefundPaymentRequest $request): RefundResult
    {
        $intent = $this->nullable($request->metadata['stripe_payment_intent_id'] ?? null)
            ?? $this->nullable($request->metadata['gateway_transaction_id'] ?? null);

        if ($intent === null) {
            $session = $this->nullable($request->metadata['gateway_reference'] ?? null);

            if ($session !== null) {
                $intent = $this->intentId($this->client->getCheckoutSession($session));
            }
        }

        if ($intent === null) {
            throw new StripeConfigurationException('Stripe payment intent is required to refund a payment.');
        }

        $refund = $this->client->createRefund(array_filter([
            'payment_intent' => $intent,
            'amount' => $request->amount?->minorAmount,
            'metadata' => array_filter([
                'payment_reference' => $request->paymentReference,
                'reason' => $request->reason !== null ? mb_substr($request->reason, 0, 450) : null,
            ]),
        ], static fn (mixed $value): bool => $value !== null && $value !== []), $request->idempotencyKey);

        $gatewayStatus = (string) ($refund['status'] ?? '');
        $currency = Currency::fromIso((string) ($refund['currency'] ?? $request->amount?->currency->code ?? 'USD'));

        return new RefundResult(
            paymentReference: $request->paymentReference,
            status: match ($gatewayStatus) {
                'succeeded' => RefundStatus::SUCCEEDED,
                'pending', 'requires_action' => RefundStatus::PENDING,
                default => RefundStatus::FAILED,
            },
            amount: is_int($refund['amount'] ?? null) ? Money::fromMinorUnits($refund['amount'], $currency) : $request->amount,
            refundReference: $this->nullable($refund['id'] ?? null),
            gatewayStatus: $gatewayStatus !== '' ? $gatewayStatus : null,
            occurredAt: $this->date($refund['created'] ?? null),
            metadata: ['stripe_payment_intent_id' => $intent],
        );
    }

    /**
     * The payer's way back carries the session id only, unsigned: it locates
     * the payment, and the package then asks Stripe for its state.
     */
    public function handleReturn(PaymentReturnRequest $request): PaymentReturnResult
    {
        $session = $this->nullable($request->query['session_id'] ?? null);

        return new PaymentReturnResult(
            paymentReference: '',
            observedStatus: PaymentStatus::PENDING,
            gatewayReference: $session !== null && str_starts_with($session, 'cs_') ? $session : null,
            metadata: ['return_only' => true],
            rawQuery: array_intersect_key($request->query, ['session_id' => true]),
            signatureVerified: false,
        );
    }

    public function handleWebhook(WebhookRequest $request): WebhookResult
    {
        $event = $this->signatures->verify($request->rawBody, $request->headers);
        $type = (string) ($event['type'] ?? '');
        $object = is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [];
        $session = $this->nullable($object['id'] ?? null);
        $isPayment = in_array($type, self::PAYMENT_EVENTS, true) && $session !== null && str_starts_with($session, 'cs_');
        $reference = $this->nullable($object['metadata']['payment_reference'] ?? null) ?? (string) ($object['client_reference_id'] ?? '');
        $currency = Currency::fromIso((string) ($object['currency'] ?? 'USD'));

        return new WebhookResult(
            eventId: 'stripe:'.((string) ($event['id'] ?? hash('sha256', $request->rawBody))),
            eventType: $type !== '' ? $type : 'unknown',
            paymentReference: $isPayment ? $reference : '',
            status: $isPayment ? $this->claimedStatus($type, $object) : null,
            amount: $isPayment && is_int($object['amount_total'] ?? null) ? Money::fromMinorUnits($object['amount_total'], $currency) : null,
            gatewayReference: $isPayment ? $session : null,
            gatewayTransactionId: $isPayment ? $this->intentId($object) : null,
            gatewayStatus: $isPayment ? $this->nullable($object['payment_status'] ?? null) : null,
            occurredAt: $this->date($event['created'] ?? null),
            metadata: [],
            rawPayload: $event,
            kind: $isPayment ? WebhookEventKind::PAYMENT : WebhookEventKind::IGNORED,
            requiresVerification: $isPayment,
            referenceTrusted: true,
            ignoreReason: $isPayment ? null : 'stripe event '.($type !== '' ? $type : 'unknown').' is not acted upon',
        );
    }

    /**
     * @param  array<mixed>  $object
     */
    private function claimedStatus(string $type, array $object): ?PaymentStatus
    {
        return match ($type) {
            'checkout.session.completed' => ($object['payment_status'] ?? null) === 'paid' ? PaymentStatus::SUCCEEDED : PaymentStatus::PROCESSING,
            'checkout.session.async_payment_succeeded' => PaymentStatus::SUCCEEDED,
            'checkout.session.async_payment_failed' => PaymentStatus::FAILED,
            'checkout.session.expired' => PaymentStatus::EXPIRED,
            default => null,
        };
    }

    /**
     * @param  array<mixed>  $session
     */
    private function resultFrom(PaymentStatusRequest $request, array $session): PaymentStatusResult
    {
        $status = (string) ($session['status'] ?? '');
        $paymentStatus = (string) ($session['payment_status'] ?? '');
        $currency = Currency::fromIso((string) ($session['currency'] ?? $request->expectedAmount?->currency->code ?? 'USD'));
        $amount = is_int($session['amount_total'] ?? null) ? Money::fromMinorUnits($session['amount_total'], $currency) : null;
        $charge = is_array($session['payment_intent']['latest_charge'] ?? null) ? $session['payment_intent']['latest_charge'] : [];
        $refunded = is_int($charge['amount_refunded'] ?? null) && $charge['amount_refunded'] > 0 ? Money::fromMinorUnits($charge['amount_refunded'], $currency) : null;

        $mapped = match (true) {
            $paymentStatus === 'paid' && $refunded !== null && $amount !== null && $refunded->minorAmount >= $amount->minorAmount => PaymentStatus::REFUNDED,
            $paymentStatus === 'paid' && $refunded !== null => PaymentStatus::PARTIALLY_REFUNDED,
            $paymentStatus === 'paid' => PaymentStatus::SUCCEEDED,
            $status === 'expired' => PaymentStatus::EXPIRED,
            $status === 'complete' => PaymentStatus::PROCESSING,
            $status === 'open' => PaymentStatus::PENDING,
            default => null,
        };

        $intent = $this->intentId($session);

        return new PaymentStatusResult(
            paymentReference: $request->paymentReference,
            status: $mapped,
            amount: $amount,
            paidAmount: $mapped !== null && $mapped->isPaid() ? $amount : null,
            refundedAmount: $refunded,
            gatewayReference: $this->nullable($session['id'] ?? null),
            gatewayTransactionId: $intent,
            gatewayStatus: $status !== '' ? $status.'/'.$paymentStatus : null,
            metadata: array_filter([
                'stripe_session_id' => $this->nullable($session['id'] ?? null),
                'stripe_payment_intent_id' => $intent,
            ]),
            merchantOrderReference: $this->nullable($session['client_reference_id'] ?? null),
        );
    }

    private function sessionId(PaymentStatusRequest $request): string
    {
        $session = $request->gatewayReference;

        if ($session === null || $session === '') {
            throw new StripeConfigurationException('Stripe checkout session id is required to read a payment.');
        }

        return $session;
    }

    /**
     * The payment intent's id, whether Stripe sent it as an id or expanded.
     *
     * @param  array<mixed>  $session
     */
    private function intentId(array $session): ?string
    {
        $intent = $session['payment_intent'] ?? null;

        return $this->nullable(is_array($intent) ? ($intent['id'] ?? null) : $intent);
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        return is_int($value) && $value > 0 ? (new DateTimeImmutable)->setTimestamp($value) : null;
    }

    private function nullable(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    private function string(string $key): string
    {
        $value = $this->config[$key] ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
