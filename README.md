# rasuvaeff/payments-stripe

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/payments-stripe/v)](https://packagist.org/packages/rasuvaeff/payments-stripe)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/payments-stripe/downloads)](https://packagist.org/packages/rasuvaeff/payments-stripe)
[![Build](https://github.com/rasuvaeff/payments-stripe/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/payments-stripe/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/payments-stripe/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/payments-stripe/actions/workflows/static-analysis.yml)
[![Psalm level](https://img.shields.io/badge/psalm-level_1-blue.svg)](https://github.com/rasuvaeff/payments-stripe/actions/workflows/static-analysis.yml)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)

Stripe PaymentIntent, capture, cancellation, refund and webhook adapter for
`rasuvaeff/payments`. It uses provider-neutral contracts and PSR interfaces,
without the Stripe SDK or framework dependencies.

> Using an AI coding assistant? [llms.txt](llms.txt) contains a compact API reference.

## Requirements

- PHP 8.3-8.5 with `ext-filter`
- `rasuvaeff/payments`
- PSR-17 request/stream factories, a `TransportInterface`, and a PSR-20 clock

The adapter pins Stripe API version `2026-07-29.dahlia` by default.

## Installation

```bash
composer require rasuvaeff/payments-stripe
```

## Usage

Build the gateway with the form request builder. Stripe API credentials are
passed in memory and must come from application secret storage:

```php
use Rasuvaeff\Payments\FormRequestBuilder;
use Rasuvaeff\Payments\ResponseDecoderInterface;
use Rasuvaeff\PaymentsStripe\StripeCredentials;
use Rasuvaeff\PaymentsStripe\StripeGateway;

$gateway = new StripeGateway(
    credentials: new StripeCredentials(secretKey: $_ENV['STRIPE_SECRET_KEY']),
    transport: $transport,
    requestBuilder: new FormRequestBuilder(
        requestFactory: $requestFactory,
        streamFactory: $streamFactory,
    ),
    responseDecoder: $responseDecoder,
    clock: $clock,
);
```

`$transport` implements `Rasuvaeff\Payments\TransportInterface`; use
`Psr18Transport` to adapt a PSR-18 client. `$responseDecoder` implements
`Rasuvaeff\Payments\ResponseDecoderInterface` — usually
`JsonResponseDecoder`, but the interface keeps a decorating decoder (logging,
metrics) possible. `$clock` implements `Psr\Clock\ClockInterface`.

Or take the default composition from PSR implementations in one call:

```php
use Rasuvaeff\PaymentsStripe\StripeGatewayFactory;

$gateway = StripeGatewayFactory::create(
    credentials: new StripeCredentials(secretKey: $_ENV['STRIPE_SECRET_KEY']),
    client: $psr18Client,
    requestFactory: $psr17Factory,   // implements both request and stream factories
    clock: $clock,
);
```

Create a PaymentIntent using integer minor units and Stripe references:

```php
use Rasuvaeff\Payments\CreatePaymentRequest;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\Payments\OperationId;
use Rasuvaeff\Payments\PaymentMethodReference;

$attempt = $gateway->createPayment(request: new CreatePaymentRequest(
    operationId: new OperationId(value: 'checkout-2026-0001'),
    amount: new Money(minorUnits: 2599, currency: 'USD'),
    paymentMethod: new PaymentMethodReference(id: 'pm_123', kind: 'payment_method'),
    idempotencyKey: 'stripe-checkout-2026-0001-attempt-1',
));
```

The gateway implements `PaymentGatewayInterface`, `CaptureGatewayInterface`,
`CancelGatewayInterface`, and `RefundGatewayInterface`. It does not implement
confirmation: confirmation mode is selected when creating the PaymentIntent.

Stripe takes a partial capture (`amount_to_capture`) and a partial refund
(`amount`) in the PaymentIntent's currency and has no currency field for
either. So when `CapturePaymentRequest::$amount` or `CreateRefundRequest::$amount`
is set, the gateway first reads the intent (`GET /v1/payment_intents/{id}`) and
throws `InvalidArgumentException` **before** posting anything if the currency
differs — a 1000 JPY refund on a USD payment would otherwise refund $10.00.
A full capture or refund (no amount) makes no extra call. A refund Stripe
answers in a currency other than the requested one raises
`MalformedResponseException` naming the refund id.

### Client-side confirmation

When a PaymentIntent still needs the customer (`Pending`,
`RequiresPaymentMethod` or `RequiresAction`, with no more specific provider
action), the attempt carries a `ConfirmOnClient` next action with the intent's
`client_secret`. Stripe
designed this value for the customer's browser: `stripe.js`/Elements needs it
to confirm the payment. Hand it to the frontend, never to logs, persistence
or webhook payloads:

```php
use Rasuvaeff\PaymentsStripe\ConfirmOnClient;

if ($attempt->nextAction instanceof ConfirmOnClient) {
    echo json_encode(['client_secret' => $attempt->nextAction->clientSecret]);
}
```

A more specific action (`RedirectToUrl`, `UseSdk`) always wins over
`ConfirmOnClient`; terminal states (`Succeeded`, `Failed`, `Canceled`) never
expose one.

| Stripe status | Payment state |
|---|---|
| `succeeded` | `Succeeded` |
| `processing` | `Processing` |
| `requires_action` | `RequiresAction` |
| `requires_capture` | `RequiresCapture` |
| `requires_payment_method` | `RequiresPaymentMethod` |
| `canceled` | `Canceled` |
| Any other status | `Pending` |

`requires_payment_method` is **not** `Failed`. Stripe returns a declined intent
to that status, the customer supplies another card and the same intent reaches
`succeeded` — and `PaymentState::Failed` is terminal, so mapping it there would
make a consumer gating updates on `canTransitionTo()` discard the later
success. The decline itself travels in `$attempt->failure`.

### Deferred intents

Omit `paymentMethod` from `CreatePaymentRequest` and the gateway creates the
intent with `automatic_payment_methods` enabled and no method attached, leaving
it unconfirmed in `requires_payment_method`. The attempt comes back with
`ConfirmOnClient`, and the Payment Element collects a method client-side
against that client secret:

```php
$attempt = $gateway->createPayment(new CreatePaymentRequest(
    operationId: new OperationId('order-42-charge-1'),
    amount: Money::minorUnits(2_599, 'USD'),
    // no paymentMethod — the customer picks one in the browser
));
```

Pass a `pm_` reference instead when the method already exists — collected
client-side beforehand, or stored on file.

### Stripe Connect is not supported

A Connect platform receives its connected accounts' events on the same endpoint
under the same signing secret; only the event's `account` field separates them.
This package models a single merchant account, so the webhook mapper **refuses**
any event carrying `account`, reporting it as an unsupported event (HTTP 204,
never retried). Mapping it would attach a connected account's payment to this
merchant's order. If you enable Connect, you need account-aware routing this
package does not provide.

### Webhooks

Use the exact request body bytes. Do not decode and re-encode JSON before
validation:

```php
use Rasuvaeff\Payments\WebhookInput;
use Rasuvaeff\PaymentsStripe\StripeWebhookEventRecognizer;
use Rasuvaeff\PaymentsStripe\StripeWebhookEventTypeExtractor;
use Rasuvaeff\PaymentsStripe\StripeWebhookPayloadMapper;
use Rasuvaeff\PaymentsStripe\StripeWebhookSecret;
use Rasuvaeff\PaymentsStripe\StripeWebhookValidator;

$input = new WebhookInput(
    rawBody: $rawRequestBody,
    provider: $gateway->provider(),
    headers: ['Stripe-Signature' => $stripeSignatureHeader],
);

$validator = new StripeWebhookValidator(
    secret: new StripeWebhookSecret(value: $_ENV['STRIPE_WEBHOOK_SECRET']),
    clock: $clock,
);
$extractor = new StripeWebhookEventTypeExtractor();
$recognizer = new StripeWebhookEventRecognizer();
$mapper = new StripeWebhookPayloadMapper();
```

Pass these components to `Rasuvaeff\Payments\WebhookProcessor`. The validator
uses HMAC-SHA256, constant-time comparison, and a 300-second default timestamp
tolerance. Supported mappings are `payment_intent.*` and `refund.*`. Other
syntactically valid Stripe event names are recognized and reported as
unsupported, so they can be acknowledged deliberately by the application.

Or assemble the same pipeline in one call, providing only the durable
boundary (event store and acceptance mode), which stays application-owned:

```php
use Rasuvaeff\Payments\QueuedWebhookEventAcceptance;
use Rasuvaeff\PaymentsStripe\StripeWebhookProcessorFactory;

$processor = StripeWebhookProcessorFactory::create(
    secret: new StripeWebhookSecret(value: $_ENV['STRIPE_WEBHOOK_SECRET']),
    clock: $clock,
    eventStore: $eventStore,
    eventAcceptance: new QueuedWebhookEventAcceptance(queue: $queue),
);
```

## Security

- Load `sk_*` and `whsec_*` values from secret storage; never log or serialize
  them. `StripeCredentials`, `StripeWebhookSecret` and `ConfirmOnClient` help:
  each hides its value from `__debugInfo()` and refuses `__serialize()`, because
  `#[\SensitiveParameter]` redacts stack traces only — not a `var_dump()`, an
  error-page dumper or a container dump.
- Webhook events belonging to a connected account are refused rather than
  mapped; see *Stripe Connect is not supported* above.
- The PaymentIntent `client_secret` is safe for the customer's browser and
  nowhere else: pass it to the frontend through `ConfirmOnClient`, but keep it
  out of logs, persistence and webhook payloads.
- Verify the exact raw webhook body before parsing or persistence.
- Enforce HTTP body-size limits before constructing `WebhookInput`.
- Use a stable, unique idempotency key for every provider-side operation.
- Treat webhook observations as hints and retrieve authoritative Stripe state
  before changing business state.
- The webhook mapper discards raw payloads and secrets. Versioned fixtures are
  redacted compatibility samples, not production data.

## Examples

See [examples/](examples/) for runnable scripts. Provider response and webhook
shapes are versioned under [fixtures/v1/](fixtures/v1/).

## Development

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
make mutation
make release-check
```

## License

BSD-3-Clause
