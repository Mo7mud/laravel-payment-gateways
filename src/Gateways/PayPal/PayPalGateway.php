<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Gateways\PayPal;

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
use Mo7mud\LaravelPaymentGateway\Exceptions\WebhookVerificationException;
use Mo7mud\LaravelPaymentGateway\Gateways\PayPal\Exceptions\PayPalApiException;
use Mo7mud\LaravelPaymentGateway\Gateways\PayPal\Exceptions\PayPalConfigurationException;
use Mo7mud\LaravelPaymentGateway\ValueObjects\Currency;
use Mo7mud\LaravelPaymentGateway\ValueObjects\GatewayCapabilities;
use Mo7mud\LaravelPaymentGateway\ValueObjects\Money;
use Throwable;

/**
 * PayPal Checkout with the Orders API v2 (docs/gateways/paypal.md): an order
 * per payment, approved by the payer on PayPal's page, then captured when
 * the package reads it back approved. The return carries the order id only
 * and is never trusted; a webhook is accepted only once PayPal confirms its
 * signature, and its claim is still confirmed by reading the order. Amounts
 * go to PayPal as decimals in the currency's scale.
 */
final class PayPalGateway implements DeclaresReservedMetadataKeys, PaymentCancellationInterface, PaymentCreatorInterface, PaymentGatewayInterface, PaymentReconciliationInterface, PaymentRefundInterface, PaymentReturnHandlerInterface, PaymentStatusProviderInterface, WebhookHandlerInterface
{
    /** Event type => the payment state it claims; any other event is recorded and ignored. */
    private const PAYMENT_EVENTS = [
        'CHECKOUT.ORDER.APPROVED' => PaymentStatus::PROCESSING,
        'CHECKOUT.ORDER.COMPLETED' => PaymentStatus::SUCCEEDED,
        'PAYMENT.CAPTURE.COMPLETED' => PaymentStatus::SUCCEEDED,
        'PAYMENT.CAPTURE.PENDING' => PaymentStatus::PROCESSING,
        'PAYMENT.CAPTURE.DENIED' => PaymentStatus::FAILED,
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly PayPalClientInterface $client,
        private readonly array $config = [],
    ) {}

    public function name(): GatewayName
    {
        return GatewayName::PAYPAL;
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
        return ['paypal_order_id', 'paypal_capture_id'];
    }

    public function createPayment(CreatePaymentRequest $request): PaymentCreationResult
    {
        $returnUrl = $request->returnUrl ?? $this->string('return_url');

        if ($returnUrl === '') {
            throw new PayPalConfigurationException('PayPal needs a return URL (the request\'s or paypal.return_url).');
        }

        $order = $request->merchantOrderReference();
        $description = $this->string('description') !== '' ? $this->string('description') : 'Payment '.$request->paymentReference;

        $created = $this->client->createOrder([
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'reference_id' => $order,
                'custom_id' => $request->paymentReference,
                'description' => mb_substr($description, 0, 127),
                'amount' => $this->amount($request->amount),
            ]],
            'payment_source' => ['paypal' => ['experience_context' => array_filter([
                'return_url' => $returnUrl,
                'cancel_url' => $request->cancelUrl ?? $returnUrl,
                'user_action' => 'PAY_NOW',
                'shipping_preference' => 'NO_SHIPPING',
                'locale' => $this->string('locale') !== '' ? $this->string('locale') : null,
            ])]],
        ], 'create-'.$order);

        $id = $this->nullable($created['id'] ?? null);
        $url = null;

        foreach (is_array($created['links'] ?? null) ? $created['links'] : [] as $link) {
            if (is_array($link) && ($link['rel'] ?? null) === 'payer-action') {
                $url = $this->nullable($link['href'] ?? null);
            }
        }

        if ($id === null || $url === null) {
            throw new PayPalApiException('PayPal returned no checkout page.', 0, $created);
        }

        return new PaymentCreationResult(
            paymentReference: $request->paymentReference,
            status: PaymentStatus::PENDING,
            checkoutUrl: $url,
            gatewayReference: $id,
            gatewayStatus: $this->nullable($created['status'] ?? null),
            amount: $request->amount,
            metadata: ['paypal_order_id' => $id],
        );
    }

    /**
     * Reads the order; one the payer approved is captured now, once (the
     * request id makes a repeat return the same capture).
     */
    public function getPaymentStatus(PaymentStatusRequest $request): PaymentStatusResult
    {
        $orderId = $this->orderId($request);
        $order = $this->client->getOrder($orderId);

        if (($order['status'] ?? null) === 'APPROVED') {
            $order = $this->client->captureOrder($orderId, 'capture-'.$orderId);
        }

        return $this->resultFrom($request, $order);
    }

    public function reconcilePayment(PaymentStatusRequest $request): PaymentStatusResult
    {
        return $this->getPaymentStatus($request);
    }

    /**
     * PayPal has no call to close an order: one already paid reports its
     * payment, otherwise no status is given and the package cancels the
     * payment itself (a later capture is handled as a late payment).
     */
    public function cancelPayment(PaymentStatusRequest $request): PaymentStatusResult
    {
        $result = $this->resultFrom($request, $this->client->getOrder($this->orderId($request)));

        return $result->status !== null && $result->status->isPaid() ? $result : new PaymentStatusResult(
            paymentReference: $request->paymentReference,
            status: null,
            gatewayReference: $result->gatewayReference,
            gatewayStatus: $result->gatewayStatus,
            merchantOrderReference: $result->merchantOrderReference,
        );
    }

    public function refund(RefundPaymentRequest $request): RefundResult
    {
        $capture = $this->nullable($request->metadata['paypal_capture_id'] ?? null)
            ?? $this->nullable($request->metadata['gateway_transaction_id'] ?? null);

        if ($capture === null) {
            throw new PayPalConfigurationException('PayPal capture id is required to refund a payment.');
        }

        $refund = $this->client->refundCapture($capture, array_filter([
            'amount' => $request->amount !== null ? $this->amount($request->amount) : null,
            'note_to_payer' => $request->reason !== null && $request->reason !== '' ? mb_substr($request->reason, 0, 255) : null,
        ]), $request->idempotencyKey ?? 'refund-'.$capture.'-'.($request->amount !== null ? (string) $request->amount->minorAmount : 'full'));

        $gatewayStatus = (string) ($refund['status'] ?? '');

        return new RefundResult(
            paymentReference: $request->paymentReference,
            status: match ($gatewayStatus) {
                'COMPLETED' => RefundStatus::SUCCEEDED,
                'PENDING' => RefundStatus::PENDING,
                default => RefundStatus::FAILED,
            },
            amount: $this->money($refund['amount'] ?? null) ?? $request->amount,
            refundReference: $this->nullable($refund['id'] ?? null),
            gatewayStatus: $gatewayStatus !== '' ? $gatewayStatus : null,
            occurredAt: $this->date($refund['create_time'] ?? null),
            metadata: ['paypal_capture_id' => $capture],
        );
    }

    /**
     * PayPal sends the payer back with the order id as "token", unsigned: it
     * locates the payment, and the package then asks PayPal for its state.
     */
    public function handleReturn(PaymentReturnRequest $request): PaymentReturnResult
    {
        return new PaymentReturnResult(
            paymentReference: '',
            observedStatus: PaymentStatus::PENDING,
            gatewayReference: $this->nullable($request->query['token'] ?? null),
            metadata: ['return_only' => true],
            rawQuery: array_intersect_key($request->query, ['token' => true, 'PayerID' => true]),
            signatureVerified: false,
        );
    }

    public function handleWebhook(WebhookRequest $request): WebhookResult
    {
        $webhookId = $this->string('webhook_id');

        if ($webhookId === '') {
            throw new WebhookVerificationException('PayPal webhook id is not configured.');
        }

        $transmission = [
            'auth_algo' => $this->header($request->headers, 'paypal-auth-algo'),
            'cert_url' => $this->header($request->headers, 'paypal-cert-url'),
            'transmission_id' => $this->header($request->headers, 'paypal-transmission-id'),
            'transmission_sig' => $this->header($request->headers, 'paypal-transmission-sig'),
            'transmission_time' => $this->header($request->headers, 'paypal-transmission-time'),
        ];
        $event = json_decode($request->rawBody, true);

        if (in_array('', $transmission, true) || ! is_array($event)) {
            throw new WebhookVerificationException('PayPal webhook headers or body are missing.');
        }

        try {
            $genuine = $this->client->verifyWebhookSignature($transmission, $webhookId, $request->rawBody);
        } catch (Throwable $e) {
            throw new WebhookVerificationException('PayPal could not confirm the webhook: '.$e->getMessage());
        }

        if (! $genuine) {
            throw new WebhookVerificationException('PayPal did not confirm the webhook signature.');
        }

        $type = (string) ($event['event_type'] ?? '');
        $resource = is_array($event['resource'] ?? null) ? $event['resource'] : [];
        $claim = self::PAYMENT_EVENTS[$type] ?? null;
        $isOrder = str_starts_with($type, 'CHECKOUT.ORDER.');
        $orderId = $this->nullable($isOrder ? ($resource['id'] ?? null) : ($resource['supplementary_data']['related_ids']['order_id'] ?? null));
        $reference = $this->nullable($isOrder ? ($resource['purchase_units'][0]['custom_id'] ?? null) : ($resource['custom_id'] ?? null));
        $isPayment = $claim !== null && $orderId !== null;

        return new WebhookResult(
            eventId: 'paypal:'.((string) ($event['id'] ?? hash('sha256', $request->rawBody))),
            eventType: $type !== '' ? $type : 'unknown',
            paymentReference: $isPayment ? (string) $reference : '',
            status: $isPayment ? $claim : null,
            amount: $isPayment ? $this->money($isOrder ? ($resource['purchase_units'][0]['amount'] ?? null) : ($resource['amount'] ?? null)) : null,
            gatewayReference: $isPayment ? $orderId : null,
            gatewayTransactionId: $isPayment && ! $isOrder ? $this->nullable($resource['id'] ?? null) : null,
            gatewayStatus: $isPayment ? $this->nullable($resource['status'] ?? null) : null,
            occurredAt: $this->date($event['create_time'] ?? null),
            metadata: [],
            rawPayload: $event,
            kind: $isPayment ? WebhookEventKind::PAYMENT : WebhookEventKind::IGNORED,
            requiresVerification: $isPayment,
            referenceTrusted: true,
            ignoreReason: $isPayment ? null : 'paypal event '.($type !== '' ? $type : 'unknown').' is not acted upon',
        );
    }

    /**
     * @param  array<mixed>  $order
     */
    private function resultFrom(PaymentStatusRequest $request, array $order): PaymentStatusResult
    {
        $unit = is_array($order['purchase_units'][0] ?? null) ? $order['purchase_units'][0] : [];
        $capture = is_array($unit['payments']['captures'][0] ?? null) ? $unit['payments']['captures'][0] : [];
        $orderStatus = (string) ($order['status'] ?? '');
        $captureStatus = (string) ($capture['status'] ?? '');
        $amount = $this->money($capture['amount'] ?? null) ?? $this->money($unit['amount'] ?? null);
        $refunded = $this->refunded($unit, $amount?->currency);

        $mapped = match (true) {
            $captureStatus === 'REFUNDED' => PaymentStatus::REFUNDED,
            $captureStatus === 'PARTIALLY_REFUNDED' => PaymentStatus::PARTIALLY_REFUNDED,
            $captureStatus === 'COMPLETED' => PaymentStatus::SUCCEEDED,
            $captureStatus === 'PENDING' => PaymentStatus::PROCESSING,
            in_array($captureStatus, ['DECLINED', 'FAILED'], true) => PaymentStatus::FAILED,
            $orderStatus === 'VOIDED' => PaymentStatus::FAILED,
            $orderStatus === 'APPROVED' => PaymentStatus::PROCESSING,
            in_array($orderStatus, ['CREATED', 'SAVED', 'PAYER_ACTION_REQUIRED'], true) => PaymentStatus::PENDING,
            default => null,
        };

        $captureId = $this->nullable($capture['id'] ?? null);

        return new PaymentStatusResult(
            paymentReference: $request->paymentReference,
            status: $mapped,
            amount: $amount,
            paidAmount: $mapped !== null && $mapped->isPaid() ? $amount : null,
            refundedAmount: $refunded,
            gatewayReference: $this->nullable($order['id'] ?? null),
            gatewayTransactionId: $captureId,
            gatewayStatus: $orderStatus !== '' ? trim($orderStatus.'/'.$captureStatus, '/') : null,
            occurredAt: $this->date($capture['update_time'] ?? $order['update_time'] ?? null),
            metadata: array_filter([
                'paypal_order_id' => $this->nullable($order['id'] ?? null),
                'paypal_capture_id' => $captureId,
            ]),
            merchantOrderReference: $this->nullable($unit['reference_id'] ?? null),
        );
    }

    /**
     * The completed refunds of the purchase unit, added up.
     *
     * @param  array<mixed>  $unit
     */
    private function refunded(array $unit, ?Currency $currency): ?Money
    {
        $total = null;

        foreach (is_array($unit['payments']['refunds'] ?? null) ? $unit['payments']['refunds'] : [] as $refund) {
            $money = is_array($refund) && ($refund['status'] ?? null) === 'COMPLETED' ? $this->money($refund['amount'] ?? null) : null;

            if ($money !== null && ($currency === null || $money->currency->equals($currency))) {
                $total = $total === null ? $money : $total->plus($money);
            }
        }

        return $total;
    }

    private function orderId(PaymentStatusRequest $request): string
    {
        $order = $request->gatewayReference;

        if ($order === null || $order === '') {
            throw new PayPalConfigurationException('PayPal order id is required to read a payment.');
        }

        return $order;
    }

    /**
     * @return array{currency_code: string, value: string}
     */
    private function amount(Money $money): array
    {
        return ['currency_code' => $money->currency->code, 'value' => $money->toDecimal()];
    }

    private function money(mixed $amount): ?Money
    {
        if (! is_array($amount) || ! is_string($amount['currency_code'] ?? null) || ! is_scalar($amount['value'] ?? null)) {
            return null;
        }

        try {
            return Money::fromGatewayAmount((string) $amount['value'], Currency::fromIso($amount['currency_code']));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<mixed>  $headers
     */
    private function header(array $headers, string $name): string
    {
        foreach ($headers as $key => $value) {
            if (is_string($key) && strtolower($key) === $name) {
                $value = is_array($value) ? reset($value) : $value;

                return is_scalar($value) ? trim((string) $value) : '';
            }
        }

        return '';
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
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
