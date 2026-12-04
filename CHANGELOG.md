# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the package uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.4.0] - 2026-12-04

### Added
- Stripe (hosted Checkout Sessions) and PayPal (Orders API v2) gateways, with
  status reads, reconciliation, cancellation, full and partial refunds, return
  handling and webhooks. A Stripe webhook is accepted only with a valid
  `Stripe-Signature` (signing secret, 5-minute tolerance); a PayPal webhook only
  once PayPal confirms it (`webhook_id`). Both are still confirmed by reading the
  payment back. Credentials per mode (`STRIPE_TEST_*`/`STRIPE_LIVE_*`,
  `PAYPAL_TEST_*`/`PAYPAL_LIVE_*`), and both appear on the settings page.
  See `docs/gateways/stripe.md` and `docs/gateways/paypal.md`.
- `GatewayName::PAYPAL`; `GatewayName::STRIPE` is no longer a reserved name.

## [0.3.0] - 2026-11-29

### Added
- Several owners (tenants) in one application, with nothing to change for a
  single application:
  - `Contracts\PaymentOwnerContext` (default `Ownership\SingleOwner`, no owner):
    the current owner's public key, and `run()` to act as a stored payment's owner.
  - `Contracts\GatewayCredentialsResolver` (default `Ownership\ConfigCredentials`):
    gateway configuration per owner, applied over `config('payment-gateway.<gateway>')`.
    Gateway services are now built per owner and credentials (`bind` instead of
    `singleton`), and `GatewayManager` caches one instance per owner and credentials;
    `GatewayManager::forget()` drops them.
  - `owner_key` on the three package tables (empty without an owner), set on
    every new row and applied to every query; webhook deduplication is unique per
    owner (`owner_key, gateway, event_id`).
  - Owner routes `{prefix}/owners/{owner}/webhooks/{gateway}/{type?}` and
    `{prefix}/owners/{owner}/return/{gateway}` (`payment-gateway.owner.*`), entered
    by the `EnterPaymentOwner` middleware before signature checks.
  - `payments:reconcile`, `payments:redispatch-unfulfilled` and
    `payments:resolve-refund` handle each payment as its owner; `payments:prune-webhooks`
    prunes every owner.
  - `owner` on every package event.
  - `owners.required` (`PAYMENT_GATEWAY_OWNERS_REQUIRED`): fail closed without an
    owner (`MissingPaymentOwnerException`) and accept webhooks only on owner routes.
- `Contracts\GatewaySettingsStore`: where `GatewaySettingsManager` saves
  (`EnvironmentManager`, the .env file, by default). Other stores skip
  `config:clear` and `queue:restart`.
- An application binding of `Contracts\GatewayAvailabilityInterface` now decides
  which gateways accept new payments.

### Upgrade
- Run the new migration (`add_owner_key_to_payment_tables`). Existing rows get
  an empty owner and keep working.
- An application that bound its own instances of the gateway services as
  singletons is unaffected; code that relied on `KashierGateway`,
  `FawaterkGateway` or their clients being container singletons should take
  them from `GatewayManager` instead.

### Fixed
- Kashier: `cancelPayment()` no longer fails when the session abandon call is
  rejected (E-K4: Kashier test answers the documented
  `PATCH /v3/payment/sessions/{id}` with 404 "merchant not found"). The
  failure is logged as `payment.kashier_abandon_failed` (warning), the session
  is still read back, and an open session is cancelled locally; a later
  capture is a late payment, as with gateways without a cancellation API.

### Added
- `docs/usage.md`: settings page section (`GatewaySettingsManager` API,
  save rules, translations, an example for any admin panel).
- Laravel Boost guidelines (`resources/boost/guidelines/core.blade.php`):
  creating payments, the event listener contract with `markFulfilled()`,
  refunds, cancellation and building a settings page with
  `GatewaySettingsManager`.
- Translations (`lang/en`, `lang/ar`) under the `payment-gateway` namespace,
  publishable with `--tag=payment-gateway-translations`. The settings page,
  the 403 message, save warnings and the saved message are translated.
  Config `label`, `display_name` and select options in `admin.packages` are
  now translation keys (`payment-gateway::admin.*`); a value without a
  translation line is shown as written, so published configs keep working.
  `GatewaySettingsManager` returns labels, options and display names already
  translated, and validation errors name fields by their translated label.
- `Admin\GatewaySettingsManager`: UI-agnostic settings API for any admin panel
  (`fields()`, `gateways()`, `values()` with secrets masked, `packages()`,
  `rules()`, `save()` returning `Admin\SettingsSaveResult`, `canAccess()`,
  `authorize()`). The built-in settings controller now delegates to it; its
  routes, view and responses are unchanged.
- Per-mode credentials: `KASHIER_{TEST,LIVE}_{MERCHANT_ID,PAYMENT_API_KEY,SECRET_KEY}`
  and `FAWATERK_{TEST,LIVE}_{CLIENT_ID,CLIENT_SECRET,VENDOR_API_KEY}`.
  `<GATEWAY>_ENVIRONMENT` picks the active set; the other stays saved. The
  unprefixed keys still work as a fallback, and the settings page keeps them
  equal to the active set (emptied when that set has no value).
- `GatewaySettingsManager::gateways()` returns each gateway ready for tabs and
  sections: switch state, `mode`, `credentials.test`, `credentials.live`,
  `settings`, `webhook_url`, `return_url`.
- Settings: submitting the secret placeholder (`__configured__`) keeps the
  stored secret instead of writing the placeholder.
- Settings: keys containing `BASE_URL` are never editable, even when added to
  `admin.packages.*.env`.

### Changed
- Development: PHPStan level 6 passes without a baseline
  (`phpstan-baseline.neon` removed): array value types, model `@property`
  annotations, a typed `TransactionRunnerInterface::run()` template, and
  redundant checks removed. `KashierSignatureVerifier::verifyWebhook()` is
  documented as `array<string, mixed>` (callers already validate each value).
  Runtime behaviour is unchanged, except that an unknown Fawaterk webhook type
  reaching the signature check now throws `WebhookVerificationException`
  instead of `UnhandledMatchError`.
- Code style: the whole codebase is formatted with Pint.
- `admin.packages.*.gateways.*` config: credentials moved from `env` to the new
  `mode` and `credentials` entries. A published config keeps working as
  before (no mode switch). An override of the view in
  `resources/views/vendor/payment-gateway/admin/settings.blade.php` no longer
  shows the credential fields with the new config: render them from the new
  `$gateways` view variable.
- `KashierGateway` takes an optional PSR logger (last constructor argument,
  `logger:`); the service provider passes the package log channel.

## [0.2.0] - 2026-10-22

### Added
- Fulfilment tracking (R1): `fulfilled_at`, `fulfilment_dispatches` and
  `next_fulfilment_dispatch_at` columns on the payments table (new migration;
  existing paid rows are backfilled as fulfilled).
- `PaymentService::markFulfilled(string $reference): bool` — idempotent; throws
  `PaymentNotPaidException` for unpaid payments.
- `PaymentService::redispatchUnfulfilled()` and the
  `payments:redispatch-unfulfilled {--older-than=} {--limit=}` command, scheduled
  every 5 minutes next to `payments:reconcile`. Raises `PaymentSucceeded` again
  for paid, unfulfilled payments with exponential back-off, up to
  `fulfilment.max_dispatches` times.
- `fulfilment` config section (`PAYMENT_GATEWAY_REDISPATCH_UNFULFILLED`).
- `PaymentStatus::awaitsFulfilment()`.
- Return status sync (R3): when the customer returns to a `pending`/`processing`
  payment, `handleReturn()` asks the gateway API once (`getPaymentStatus()`),
  throttled per payment through the cache (`return.sync_status`,
  `return.sync_lock_seconds`). The query string still never changes state.
- Per-payment return redirect (R3): `metadata['return_redirect_url']`, accepted
  only for http(s) URLs on `return.allowed_hosts`
  (`PAYMENT_GATEWAY_RETURN_ALLOWED_HOSTS`); `createPayment()` throws
  `InvalidArgumentException` otherwise. `{status}` and `{gateway}`
  placeholders in redirect templates.
- `MockGateway` handles returns (`payment_reference`, `status` query keys).
- `PaymentService::cancelPayment(string $reference): PaymentStatus` (R16): closes
  a pending, processing or creation_failed payment as `cancelled`. Gateways
  implementing the new `PaymentCancellationInterface` close the checkout first
  and report its status (a payment captured just before stays paid); others
  cancel locally. A later capture is a late payment.
- Kashier: `cancelPayment()` abandons the session
  (`PATCH /v3/payment/sessions/{id}`) through the new optional
  `KashierSessionCancellationInterface` client capability; the `ABANDONED`
  session status maps to `cancelled`.
- `GatewayCapabilities::$cancellation` / `supportsCancellation()`.
- `creation_failed` → `cancelled` is a valid transition.

### Changed
- `PaymentService` takes an optional cache repository (last constructor
  argument, `cache:`); the service provider passes the default cache store.
- A listener exception no longer propagates out of `PaymentService`: the state
  change is already committed, so it is logged as `payment.listener_failed`
  (critical) and the remaining events are still dispatched. Webhooks whose
  listener fails now answer 200 instead of 500.

### Breaking
- `PaymentRepositoryInterface` has a new method, `findUnfulfilledCandidates()`.
  Migration path: custom repository implementations must add it (see
  `EloquentPaymentRepository` for the reference query).
- Applications must call `markFulfilled()` after handling `PaymentSucceeded`;
  otherwise the event is raised again. Migration path: call it from the
  listener, or set `PAYMENT_GATEWAY_REDISPATCH_UNFULFILLED=false`.

[Unreleased]: https://github.com/Mo7mud/laravel-payment-gateways/compare/v0.4.0...HEAD
[0.4.0]: https://github.com/Mo7mud/laravel-payment-gateways/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/Mo7mud/laravel-payment-gateways/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/Mo7mud/laravel-payment-gateways/releases/tag/v0.2.0
