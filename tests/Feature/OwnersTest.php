<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Tests\Feature;

use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Mo7mud\LaravelPaymentGateway\Contracts\GatewayCredentialsResolver;
use Mo7mud\LaravelPaymentGateway\Contracts\PaymentOwnerContext;
use Mo7mud\LaravelPaymentGateway\DTOs\CreatePaymentRequest;
use Mo7mud\LaravelPaymentGateway\DTOs\PaymentStatusRequest;
use Mo7mud\LaravelPaymentGateway\DTOs\PaymentStatusResult;
use Mo7mud\LaravelPaymentGateway\DTOs\WebhookRequest;
use Mo7mud\LaravelPaymentGateway\Enums\PaymentStatus;
use Mo7mud\LaravelPaymentGateway\Enums\WebhookEventStatus;
use Mo7mud\LaravelPaymentGateway\Events\PaymentSucceeded;
use Mo7mud\LaravelPaymentGateway\Exceptions\MissingPaymentOwnerException;
use Mo7mud\LaravelPaymentGateway\Exceptions\PaymentNotFoundException;
use Mo7mud\LaravelPaymentGateway\Exceptions\UnknownPaymentOwnerException;
use Mo7mud\LaravelPaymentGateway\Models\Payment;
use Mo7mud\LaravelPaymentGateway\Models\WebhookEvent;
use Mo7mud\LaravelPaymentGateway\Ownership\PaymentOwnership;
use Mo7mud\LaravelPaymentGateway\PaymentServiceProvider;
use Mo7mud\LaravelPaymentGateway\Repositories\WebhookEventRepositoryInterface;
use Mo7mud\LaravelPaymentGateway\Services\GatewayManager;
use Mo7mud\LaravelPaymentGateway\Services\PaymentReconciliationService;
use Mo7mud\LaravelPaymentGateway\Services\PaymentService;
use Mo7mud\LaravelPaymentGateway\Testing\MockGateway;
use Mo7mud\LaravelPaymentGateway\Tests\Support\KashierPayloads;
use Mo7mud\LaravelPaymentGateway\ValueObjects\Currency;
use Mo7mud\LaravelPaymentGateway\ValueObjects\Money;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\TestCase;

/** Several owners (tenants) in one application: rows, queries, keys and webhooks stay apart. */
final class OwnersTest extends TestCase
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [PaymentServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('cache.default', 'array');
        $app['config']->set('payment-gateway.reconciliation.schedule', false);
        $app['config']->set('payment-gateway.gateways.mock', OwnerRecordingGateway::class);
        $app['config']->set('payment-gateway.kashier.payment_api_key', 'config-key');

        $app->singleton(PaymentOwnerContext::class, static fn (): PaymentOwnerContext => new TwoOwners);
        $app->singleton(GatewayCredentialsResolver::class, static fn (): GatewayCredentialsResolver => new class implements GatewayCredentialsResolver
        {
            public function resolve(string $gateway, ?string $owner): array
            {
                return $owner === null ? [] : ['payment_api_key' => $owner.'-key'];
            }
        });
    }

    protected function requireOwners($app): void
    {
        $app['config']->set('payment-gateway.owners.required', true);
    }

    public function test_a_payment_belongs_to_its_owner_and_is_hidden_from_the_others(): void
    {
        $this->as('acme', fn () => $this->create('ACME-1'));

        self::assertSame('acme', PaymentOwnership::acrossOwners(static fn () => Payment::query()->sole()->owner_key));

        $this->expectException(PaymentNotFoundException::class);
        $this->as('nile', fn () => $this->payments()->getPaymentStatus(new PaymentStatusRequest('ACME-1')));
    }

    public function test_a_single_application_without_owners_works_as_before(): void
    {
        $this->create('SOLO-1');

        self::assertSame('', Payment::query()->sole()->owner_key);
        self::assertSame(PaymentStatus::PENDING, $this->payments()->getPaymentStatus(new PaymentStatusRequest('SOLO-1'))->status);
    }

    #[DefineEnvironment('requireOwners')]
    public function test_a_required_owner_fails_closed(): void
    {
        $this->as('acme', fn () => $this->create('ACME-2'));

        $this->expectException(MissingPaymentOwnerException::class);
        Payment::query()->count();
    }

    #[DefineEnvironment('requireOwners')]
    public function test_webhooks_need_a_known_owner_in_their_url_when_owners_are_required(): void
    {
        $this->postJson('/payment-gateway/webhooks/kashier', [])->assertNotFound();
        $this->postJson('/payment-gateway/owners/ghost/webhooks/kashier', [])->assertNotFound();
    }

    public function test_a_webhook_is_verified_with_the_key_of_the_owner_in_its_url(): void
    {
        $signed = KashierPayloads::webhook('pay', 'SUCCESS', 'TX-1', 'ORD-404', key: 'acme-key');
        $headers = ['X-Kashier-Signature' => $signed->headers['x-kashier-signature']];

        // Valid for acme (no such payment there: acknowledged), forged for nile and for the config key.
        $this->postJson('/payment-gateway/owners/acme/webhooks/kashier', $signed->payload, $headers)->assertOk();
        $this->postJson('/payment-gateway/owners/nile/webhooks/kashier', $signed->payload, $headers)->assertStatus(401);
        $this->postJson('/payment-gateway/webhooks/kashier', $signed->payload, $headers)->assertStatus(401);
    }

    public function test_each_owner_gets_a_gateway_built_with_its_own_credentials(): void
    {
        $manager = $this->app->make(GatewayManager::class);

        $acme = $this->as('acme', static fn () => $manager->gateway('kashier'));
        $nile = $this->as('nile', static fn () => $manager->gateway('kashier'));

        self::assertNotSame($acme, $nile);
        self::assertSame($acme, $this->as('acme', static fn () => $manager->gateway('kashier')));
    }

    public function test_reconciliation_handles_each_payment_as_its_owner(): void
    {
        $this->as('acme', fn () => $this->create('ACME-3'));
        $this->as('nile', fn () => $this->create('NILE-3'));
        Payment::query()->withoutGlobalScopes()->update(['updated_at' => now()->subHour()]);
        OwnerRecordingGateway::$seen = [];

        $result = $this->app->make(PaymentReconciliationService::class)->reconcileStale();

        self::assertSame(2, $result->examined);
        self::assertSame(['ACME-3' => 'acme', 'NILE-3' => 'nile'], OwnerRecordingGateway::$seen);
    }

    public function test_package_events_carry_the_owner_of_their_payment(): void
    {
        Event::fake([PaymentSucceeded::class]);
        $this->as('acme', fn () => $this->create('ACME-4'));

        $this->as('acme', fn () => $this->payments()->handleWebhook(new WebhookRequest(
            ['payment_reference' => 'ACME-4', 'status' => PaymentStatus::SUCCEEDED->value, 'event_id' => 'evt-acme-4'],
            [],
        ), 'mock'));

        Event::assertDispatched(PaymentSucceeded::class, static fn (PaymentSucceeded $event): bool => $event->owner === 'acme');
    }

    public function test_the_same_webhook_event_is_stored_once_per_owner(): void
    {
        $events = $this->app->make(WebhookEventRepositoryInterface::class);
        $store = static fn (): bool => $events->storeIfAbsent('kashier', 'evt-1', 'pay', 'ORD-1', str_repeat('a', 64), [], WebhookEventStatus::RECEIVED);

        self::assertTrue($this->as('acme', $store));
        self::assertFalse($this->as('acme', $store));
        self::assertTrue($this->as('nile', $store));
        self::assertSame(['acme', 'nile'], WebhookEvent::query()->orderBy('owner_key')->pluck('owner_key')->all());
    }

    private function create(string $reference): void
    {
        $this->payments()->createPayment('mock', new CreatePaymentRequest($reference, Money::fromMinor(10000, Currency::egp())));
    }

    private function payments(): PaymentService
    {
        return $this->app->make(PaymentService::class);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function as(string $owner, Closure $callback): mixed
    {
        return $this->app->make(PaymentOwnerContext::class)->run($owner, $callback);
    }
}

/** An application's owner context with two tenants. */
final class TwoOwners implements PaymentOwnerContext
{
    private ?string $current = null;

    public function current(): ?string
    {
        return $this->current;
    }

    public function run(?string $owner, Closure $callback): mixed
    {
        if ($owner !== null && ! in_array($owner, ['acme', 'nile'], true)) {
            throw UnknownPaymentOwnerException::for($owner);
        }

        $previous = $this->current;
        $this->current = $owner;

        try {
            return $callback();
        } finally {
            $this->current = $previous;
        }
    }
}

/** Records the owner in context when the gateway is asked about a payment. */
final class OwnerRecordingGateway extends MockGateway
{
    /** @var array<string, string|null> */
    public static array $seen = [];

    public function getPaymentStatus(PaymentStatusRequest $request): PaymentStatusResult
    {
        self::$seen[$request->paymentReference] = PaymentOwnership::current();

        return parent::getPaymentStatus($request);
    }
}
