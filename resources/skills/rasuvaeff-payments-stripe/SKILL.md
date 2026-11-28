---
name: rasuvaeff-payments-stripe
description: >-
  Stripe PaymentIntents adapter for rasuvaeff/payments — StripeGatewayFactory,
  StripeGateway (create/retrieve/confirm/capture/cancel, refunds),
  StripeCredentials, StripeGatewayConfig (pinned API series), webhooks
  (StripeWebhookProcessorFactory, StripeWebhookValidator, signature tolerance),
  currency conversion (ISK/UGX/MGA, three-decimal currencies), idempotency keys
  and capturedAmount. Use when writing, reviewing or debugging Stripe payment
  code in a project that has this package installed.
---

# rasuvaeff/payments-stripe

Stripe adapter for the framework-free `rasuvaeff/payments` core, namespace
`Rasuvaeff\PaymentsStripe\`. The full API reference is the package's
`llms.txt`; this skill is the set of rules that keep money right.

## Safety rules — verify these on every change

1. **Money is ISO 4217 minor units, always.** Never pass Stripe's wire amount
   into `Money`. The adapter converts: ISK/UGX ×100 on send, MGA ÷100 (an
   amount not divisible by 100 throws before any request), BHD/JOD/KWD/OMR/TND
   must be divisible by 10. A refund or capture with an explicit amount in
   another currency than the intent's throws `InvalidArgumentException` before
   money moves.
2. **One API series per adapter version.** `StripeGatewayConfig` accepts only
   `*.dahlia` (default `2026-07-29.dahlia`). The webhook endpoint in the Stripe
   dashboard must use the same series; an event of another series escapes as
   `LogicException` (5xx, Stripe retries) — never acknowledge it silently.
3. **Idempotency.** A create always carries a key (the core generates a UUID
   when none is given): retry by resending the SAME request object or the same
   key, never by rebuilding the request inside a retry loop. Stripe stores the
   first response per key, errors included; `IdempotencyConflictException`
   with `idempotency_key_in_use` (409) means "still running, retry later with
   the same key", with `idempotency_error` means a key reused with other
   parameters.
4. **`capturedAmount` is gross** (`amount_received`): refunds never reduce it;
   `amount` stays the authorized amount. Reconcile orders on `capturedAmount`,
   and treat `null` as "unknown, re-fetch".
5. **`requires_payment_method` is not `Failed`.** It maps to
   `RequiresPaymentMethod`; the same intent can still succeed. Read the decline
   from `$attempt->failure`.
6. **Webhooks:** validate the exact raw bytes (`StripeWebhookValidator`,
   tolerance 1–86400 s, default 300); never persist raw webhook data or client
   secrets; re-fetch the intent before acting on an observation. Stripe Connect
   events (`account` present) are unsupported by design.
7. **Secrets stay in memory.** `StripeCredentials`, `StripeWebhookSecret` and
   `ConfirmOnClient` redact `__debugInfo()` and refuse serialization; the
   client secret goes only to the customer's browser.

## Typical wiring

```php
$gateway = StripeGatewayFactory::create(
    credentials: new StripeCredentials(secretKey: $_ENV['STRIPE_SECRET_KEY']),
    client: $psr18Client,
    requestFactory: $psr17Factory,
    clock: $clock,
);
```

Tests: use `rasuvaeff/payments-testing` fakes and contract assertions; the
sandbox suite runs only with `STRIPE_SECRET_KEY` set to a test key.
