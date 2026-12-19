# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 0.4.0 — 2026-12-19

- Enh #15: Add PHP 8.6 support.

## 0.3.0 — 2026-12-05

- **Added:** the gateway sends Stripe's `return_url` (#10). `CreatePaymentRequest::$returnUrl` goes out on a create that confirms the intent (a `pm_` method with `Automatic` confirmation), and `PaymentOperationRequest::$returnUrl` on `confirmPayment()`. The adapter never sent one, so a server-side confirmation that needed the customer — 3-D Secure — had nowhere to send them back to and was answered with a `UseSdk` action the application could not complete: no client secret is exposed for it. Stripe refuses `return_url` on a create that does not confirm, so the deferred flow and a `Manual` create leave it out, as does `cancelPayment()`; `cancelUrl` has no Stripe counterpart and is ignored. Not yet run against live Stripe: the unit tests pin the request body only.
- **Dependencies:** `rasuvaeff/payments` ^0.4 → ^0.5 (the optional return and cancel URLs on the requests) and `rasuvaeff/payments-testing` ^0.3 → ^0.4 in development.
- **Docs:** the README section on the one-step flow said card payments need no `return_url`; that claim was never checked against Stripe and is replaced by a "Return URL for server-side confirmation" section. A new "What this adapter does not cover" section lists what is outside the adapter (saved methods and off-session charges, Customers, Checkout Sessions, subscriptions, disputes, Connect, per-payment method options, fees and card details), says that `stripe/stripe-php` can be used beside it, and that only the sandbox suite talks to Stripe.

## 0.2.0 — 2026-12-04

- **Dependencies:** `rasuvaeff/payments` ^0.3 → ^0.4 (and `rasuvaeff/payments-testing` ^0.2 → ^0.3 in development). payments 0.4.0 answers a webhook event another attempt is still processing with 503 instead of a replay 204 (rasuvaeff/payments#22); an application's `WebhookEventStoreInterface` must now return `WebhookClaimState::Completed` or `WebhookClaimState::InFlight` from `claim()` instead of `null`. No adapter code changes.

## 0.1.2 — 2026-11-29

- **Fixed:** a `next_action.type` carrying a single trailing newline is refused with `MalformedResponseException` (#5). It was accepted into the `UseSdk` payload, and `redirect_to_url` followed by a newline skipped the redirect URL check. The 0.1.1 note naming the redirect URL as the one value left unrechecked was incomplete.

## 0.1.1 — 2026-11-29

Review 2026-11-28 pass 3 fixes (#2).

- **Fixed:** a `redirect_to_url.url` carrying a single trailing newline is refused with `MalformedResponseException`. The schema pattern ends in `$`, which in PCRE also matches before such a newline; the mappers already re-check every id and event type with a `\z` anchor for exactly this reason, and the redirect URL was the one value left unrechecked — `Assert::httpsUrl` reads a byte-agnostic parse_url result and would have carried it into `RedirectToUrl`. The re-check mirrors the schema shape (one shared `URL_SHAPE` constant), so the two cannot drift; schema generation parity is untouched.
- **Fixed:** `StripeResponseMapper::requestInfo()` maps a refusal of the core `ProviderRequestInfo` (an over-long `Request-Id`) to `MalformedResponseException` instead of leaking the raw `InvalidArgumentException` (adapter contract: VO errors in a mapper become the terminal malformed exception).

## 0.1.0 — 2026-11-28

Initial release. Requires PHP 8.3-8.5, `rasuvaeff/payments` `^0.3` and
`rasuvaeff/schema` `^1.1.2`; the contract suite comes from
`rasuvaeff/payments-testing` `^0.2` (dev). PHP 8.6 follows once
`rasuvaeff/schema` supports it.

### Added

- `StripeGateway`: PaymentIntent create, retrieve, capture (full and partial),
  cancel and confirm (`ConfirmGatewayInterface`); full and partial refunds and
  refund retrieval. Pins Stripe API version `2026-07-29.dahlia`;
  `StripeGatewayConfig` accepts only versions of the `dahlia` series, and a
  webhook event of another series throws a `LogicException`, so the delivery
  stays retryable instead of being acknowledged and lost: a different Stripe
  API series needs a different adapter version.
- Deferred PaymentIntent creation: omit `paymentMethod` and the gateway enables
  `automatic_payment_methods`, leaves the intent unconfirmed and returns
  `ConfirmOnClient` with the client secret the Payment Element needs. A more
  specific next action (`RedirectToUrl`, `UseSdk`) wins; terminal states and
  `confirmation_method=manual` intents never expose one.
- `ConfirmationMethod::Manual` with a `pm_` method creates the intent
  unconfirmed and `confirmPayment()` confirms it server-side; `Manual` in the
  deferred flow is refused before any request.
- `PaymentAttempt::$capturedAmount` from `amount_received`: the gross captured
  amount, which refunds do not reduce.
- Exact-body webhook validation (`StripeWebhookValidator`: HMAC-SHA256 over
  `timestamp.rawBody`, constant-time comparison, PSR-20 clock, tolerance
  1-86400 seconds, default 300) and sanitized
  `payment_intent.*` / `refund.*` mapping.
- `StripeGatewayFactory::create()` and `StripeWebhookProcessorFactory::create()`:
  the default gateway and webhook pipeline from PSR implementations; the event
  store and acceptance mode stay application-owned.
- Responses and webhook bodies are parsed with `rasuvaeff/schema`
  (`Internal\StripeSchema`); malformed-response messages name the JSON path.
  The same schemas generate the payloads of the mapper property tests.
- Versioned redacted fixtures (`fixtures/v1/`), an OpenAPI response contract
  test, the `payments-testing` contract assertions and a sandbox suite that
  runs only with a test-mode key.

### Behaviour worth knowing

- `Money` is ISO 4217 minor units (core contract). ISK and UGX are sent x100
  and read back /100 (`Money(5, 'ISK')` is `amount=500`); MGA, two-decimal in
  ISO and zero-decimal at Stripe, is sent /100 and read back x100, and an
  amount with a fraction of an ariary is refused before any request; BHD, JOD,
  KWD, OMR and TND amounts not divisible by 10 are refused before any request.
- A partial capture or refund reads the PaymentIntent first and refuses an
  amount in another currency before any money moves; a refund answered in a
  different currency raises `MalformedResponseException` naming the refund.
- `requires_payment_method` maps to `RequiresPaymentMethod`, not the terminal
  `Failed`: a declined intent can still be paid with another card.
- A 402 decline during create carries the intent id in
  `details['payment_intent']` and the `decline_code`.
- A value a core value object refuses is `MalformedResponseException`, so the
  webhook pipeline rejects it terminally instead of answering 503; the
  event-type extractor returns `null` for an unreadable body.
- `rk_test_` and `sk_test_` keys report `SandboxCapability`.

### Security

- Webhook events of a connected account (`account` present) are refused:
  this package models a single merchant, and mapping one would attach a
  foreign account's payment to this merchant's order.
- `StripeCredentials`, `StripeWebhookSecret` and `ConfirmOnClient` hide their
  secret from `__debugInfo()` and refuse serialization. `__debugInfo()` returns
  the private property under its mangled name, so Symfony VarDumper
  (`dump()`/`dd()`, which overlays it on an `(array)` cast) shows the redacted
  value in place of the real one instead of beside it (checked with
  var-dumper 8.2); the client secret sits
  behind `ConfirmOnClient::clientSecret()`, so `json_encode()` of an attempt
  does not carry it.
