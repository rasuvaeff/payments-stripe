# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## Unreleased

### Security

- Webhook events belonging to a connected account (`account` present) are
  refused. A Connect platform receives them on the same endpoint under the same
  signature, and mapping one would attach a foreign account's payment to this
  merchant's order.
- `StripeCredentials`, `StripeWebhookSecret` and `ConfirmOnClient` hide their
  secret from `__debugInfo()` and refuse serialization.
  `#[\SensitiveParameter]` covers stack traces only.
- `requires_payment_method` maps to `PaymentState::RequiresPaymentMethod`
  instead of the terminal `Failed`. A declined intent can still be paid with
  another card, and a consumer gating updates on `canTransitionTo()` would have
  discarded the subsequent success.

### Added

- Deferred PaymentIntent creation: omit `paymentMethod` and the gateway enables
  `automatic_payment_methods`, leaves the intent unconfirmed and returns
  `ConfirmOnClient` with the client secret the Payment Element needs.
- `ConfirmOnClient` next action: exposes the PaymentIntent `client_secret`
  (the value Stripe designed for the customer's browser) when the intent still
  needs the customer and no more specific provider action applies. More
  specific actions (`RedirectToUrl`, `UseSdk`) win; terminal states never
  expose one. Fixture `payment-intent-requires-confirmation.json`.
- `StripeGatewayFactory::create()` — the default gateway composition (PSR-18
  transport, form request builder, JSON decoder) from PSR implementations.
- `StripeWebhookProcessorFactory::create()` — the Stripe webhook pipeline in
  one call; the event store and acceptance mode stay application-owned.

### Changed

- **Breaking:** requires `rasuvaeff/payments` `^0.2` (was `^0.1`, which resolved only to 0.1.0) and `rasuvaeff/payments-testing` `^0.1.2`. Core 0.2 fences webhook claims: `WebhookEventStoreInterface::claim()` returns `?WebhookClaimToken` and `complete()`/`release()` take the token, so a worker whose lease was taken over can no longer release the new owner's live claim. The adapter's own code is unchanged; an application must implement its event store against the 0.2 interface (see the core README), and it can now install this adapter next to the current core.
- `StripeGateway` accepts any `ResponseDecoderInterface` instead of the
  concrete `JsonResponseDecoder`, so decorating decoders are possible.
- Provider comparisons now compare `PaymentProvider::value` strings instead of
  relying on PHP's loose object `!=`, which a strict-comparison rector rule
  would silently turn into an instance check.
- `StripeWebhookValidator::validate()` returns `ValidWebhook`/`InvalidWebhook`
  instead of the removed `WebhookValidationResult` factories.
- Mutation gate raised to `minMsi: 100`. Newly covered: exact rejection reasons
  for every webhook validation failure, the timestamp and event-id length
  boundaries, the start anchor of the event-type grammar, reference kind and
  foreign-provider branches for both payment and refund references, and the
  unsupported refund reason message. Six provably equivalent `preg_quote`
  mutants are ignored with a documented reason.
- `StripeGatewayConfig::$apiBaseUri` and `$apiVersion` export
  `non-empty-string`; the validated tolerance is `int<0, 86400>` and parsed
  signatures are a `list<non-empty-string>`.
- Property tests migrated from the frozen `rasuvaeff/property-testing` 2.x to
  `rasuvaeff/property-testing-testo` and now use signature-derived generators
  (`auto`), named example tuples and `Classify::cover()` distribution gates;
  `rasuvaeff/rector-named-literals` gates named-literal arguments.

### Fixed

- A partial capture or refund in a currency other than the payment's is refused before any money moves. Stripe takes `amount_to_capture` and a refund `amount` in the PaymentIntent's currency (https://docs.stripe.com/api/payment_intents/capture, https://docs.stripe.com/api/refunds/create); the currency of the request `Money` was neither sent nor checked, so `Money(1000, 'JPY')` refunded $10.00 on a USD payment and then the core threw `InvalidArgumentException` (or, for a pending refund, recorded 1000 JPY). With an explicit amount the gateway now reads the intent first and throws `InvalidArgumentException` before posting on a mismatch; a refund answered in another currency than requested raises `MalformedResponseException` naming the refund. **Behaviour change:** a capture or refund with an amount makes one extra `GET /v1/payment_intents/{id}` call.

## 0.1.0 — 2026-08-03

- Added Stripe PaymentIntent create, retrieve, capture and cancel operations.
- Added full and partial refund operations with provider-neutral mappings.
- Added exact-body Stripe webhook validation and sanitized event mapping.
- Added versioned redacted Stripe fixtures and contract/property tests.
