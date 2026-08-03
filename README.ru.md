# rasuvaeff/payments-stripe

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/payments-stripe/v)](https://packagist.org/packages/rasuvaeff/payments-stripe)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/payments-stripe/downloads)](https://packagist.org/packages/rasuvaeff/payments-stripe)
[![Build](https://github.com/rasuvaeff/payments-stripe/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/payments-stripe/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/payments-stripe/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/payments-stripe/actions/workflows/static-analysis.yml)
[![Psalm level](https://img.shields.io/badge/psalm-level_1-blue.svg)](https://github.com/rasuvaeff/payments-stripe/actions/workflows/static-analysis.yml)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)

Адаптер Stripe PaymentIntent, capture, отмены, возвратов и вебхуков для
`rasuvaeff/payments`. Он использует нейтральные контракты и PSR-интерфейсы, без
Stripe SDK и зависимостей от фреймворка.

> Используете AI-ассистента? В [llms.txt](llms.txt) находится компактный справочник API.

## Требования

- PHP 8.3-8.5 с `ext-filter`
- `rasuvaeff/payments` и `rasuvaeff/payments-contracts`
- PSR-17 фабрики запросов/потоков, `TransportInterface` и часы PSR-20

По умолчанию адаптер фиксирует Stripe API `2026-07-29.dahlia`.

## Установка

```bash
composer require rasuvaeff/payments-stripe
```

## Использование

Gateway собирается с form request builder. Stripe API credentials передаются
только в памяти и должны поступать из хранилища секретов приложения:

```php
use Rasuvaeff\Payments\FormRequestBuilder;
use Rasuvaeff\Payments\JsonResponseDecoder;
use Rasuvaeff\PaymentsStripe\StripeCredentials;
use Rasuvaeff\PaymentsStripe\StripeGateway;

$gateway = new StripeGateway(
    credentials: new StripeCredentials(secretKey: $_ENV['STRIPE_SECRET_KEY']),
    transport: $transport,
    requestBuilder: new FormRequestBuilder(
        requestFactory: $requestFactory,
        streamFactory: $streamFactory,
    ),
    responseDecoder: new JsonResponseDecoder(),
    clock: $clock,
);
```

`$transport` реализует `Rasuvaeff\Payments\TransportInterface`; PSR-18 клиент
подключается через `Psr18Transport`. `$clock` реализует
`Psr\Clock\ClockInterface`.

Создание PaymentIntent с целым количеством minor units и Stripe references:

```php
use Rasuvaeff\PaymentsContracts\CreatePaymentRequest;
use Rasuvaeff\PaymentsContracts\Money;
use Rasuvaeff\PaymentsContracts\OperationId;
use Rasuvaeff\PaymentsContracts\PaymentMethodReference;

$attempt = $gateway->createPayment(request: new CreatePaymentRequest(
    operationId: new OperationId(value: 'checkout-2026-0001'),
    amount: new Money(minorUnits: 2599, currency: 'USD'),
    paymentMethod: new PaymentMethodReference(id: 'pm_123', kind: 'payment_method'),
    idempotencyKey: 'stripe-checkout-2026-0001-attempt-1',
));
```

Gateway реализует `PaymentGatewayInterface`, `CaptureGatewayInterface`,
`CancelGatewayInterface` и `RefundGatewayInterface`. Отдельный confirm-интерфейс
не реализован: режим подтверждения выбирается при создании PaymentIntent.

| Статус Stripe | Состояние платежа |
|---|---|
| `succeeded` | `Succeeded` |
| `processing` | `Processing` |
| `requires_action` | `RequiresAction` |
| `requires_capture` | `RequiresCapture` |
| `requires_payment_method` | `Failed` |
| `canceled` | `Canceled` |
| Любой другой статус | `Pending` |

### Вебхуки

Используйте точные байты тела запроса. Нельзя декодировать и заново кодировать
JSON до валидации:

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

Передайте эти компоненты в `Rasuvaeff\Payments\WebhookProcessor`. Валидатор
использует HMAC-SHA256, constant-time сравнение и стандартный допуск времени 300
секунд. Маппинг поддерживает `payment_intent.*` и `refund.*`. Другие
синтаксически корректные события Stripe распознаются и возвращаются как
unsupported, чтобы приложение могло осознанно подтвердить их получение.

## Безопасность

- Получайте `sk_*` и `whsec_*` из хранилища секретов; не логируйте и не сериализуйте их.
- Проверяйте точное сырое тело вебхука до разбора и сохранения.
- Ограничивайте размер HTTP body до создания `WebhookInput`.
- Используйте стабильный уникальный idempotency key для каждой операции провайдера.
- Считайте вебхук наблюдением и запрашивайте авторитетное состояние Stripe до
  изменения бизнес-состояния.
- Mapper вебхуков отбрасывает raw payload и секреты. Версионированные фикстуры
  обезличены и служат примерами совместимости, а не production-данными.

## Примеры

Исполняемые скрипты находятся в [examples/](examples/). Формы ответов и
вебхуков провайдера версионированы в [fixtures/v1/](fixtures/v1/).

## Разработка

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
make mutation
make release-check
```

## Лицензия

BSD-3-Clause
