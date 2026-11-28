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
- `rasuvaeff/payments`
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

`$transport` реализует `Rasuvaeff\Payments\TransportInterface`; PSR-18 клиент
подключается через `Psr18Transport`. `$responseDecoder` реализует
`Rasuvaeff\Payments\ResponseDecoderInterface` — обычно `JsonResponseDecoder`,
но интерфейс оставляет возможность декоратора (логирование, метрики).
`$clock` реализует `Psr\Clock\ClockInterface`.

Или возьмите композицию по умолчанию из PSR-реализаций одним вызовом:

```php
use Rasuvaeff\PaymentsStripe\StripeGatewayFactory;

$gateway = StripeGatewayFactory::create(
    credentials: new StripeCredentials(secretKey: $_ENV['STRIPE_SECRET_KEY']),
    client: $psr18Client,
    requestFactory: $psr17Factory,   // реализует обе фабрики — request и stream
    clock: $clock,
);
```

Создание PaymentIntent с целым количеством minor units и Stripe references:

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

Gateway реализует `PaymentGatewayInterface`, `CaptureGatewayInterface`,
`CancelGatewayInterface` и `RefundGatewayInterface`. Отдельный confirm-интерфейс
не реализован: режим подтверждения выбирается при создании PaymentIntent.

Частичный capture (`amount_to_capture`) и частичный refund (`amount`) Stripe
принимает в валюте PaymentIntent, и поля валюты у них нет. Поэтому если задан
`CapturePaymentRequest::$amount` или `CreateRefundRequest::$amount`, gateway
сначала читает интент (`GET /v1/payment_intents/{id}`) и бросает
`InvalidArgumentException` **до** отправки чего-либо, если валюта не совпадает:
иначе refund 1000 JPY на USD-платёж вернул бы $10.00. Полный capture или refund
(без суммы) лишнего вызова не делает. Refund, на который Stripe ответил в
валюте, отличной от запрошенной, даёт `MalformedResponseException` с id рефанда.

### Подтверждение на клиенте

Если PaymentIntent ещё ждёт покупателя (`Pending`, `RequiresPaymentMethod` или
`RequiresAction` — без более конкретного действия провайдера), попытка несёт
next action `ConfirmOnClient` с `client_secret` интента. Stripe спроектировал это значение для браузера
покупателя: `stripe.js`/Elements нужен он, чтобы подтвердить платёж.
Передавайте его фронтенду — но никогда в логи, персистенцию или
вебхук-пейлоады:

```php
use Rasuvaeff\PaymentsStripe\ConfirmOnClient;

if ($attempt->nextAction instanceof ConfirmOnClient) {
    echo json_encode(['client_secret' => $attempt->nextAction->clientSecret]);
}
```

Более конкретное действие (`RedirectToUrl`, `UseSdk`) всегда побеждает
`ConfirmOnClient`; терминальные состояния (`Succeeded`, `Failed`, `Canceled`)
его никогда не показывают.

| Статус Stripe | Состояние платежа |
|---|---|
| `succeeded` | `Succeeded` |
| `processing` | `Processing` |
| `requires_action` | `RequiresAction` |
| `requires_capture` | `RequiresCapture` |
| `requires_payment_method` | `RequiresPaymentMethod` |
| `canceled` | `Canceled` |
| Любой другой статус | `Pending` |

`requires_payment_method` — **не** `Failed`. Stripe возвращает отклонённый
интент в этот статус, покупатель вводит другую карту, и тот же интент доходит
до `succeeded`; а `PaymentState::Failed` терминален, так что маппинг туда
заставил бы потребителя, использующего `canTransitionTo()` как гейт, отбросить
последующий успех. Сам отказ едет в `$attempt->failure`.

### Отложенные интенты

Опустите `paymentMethod` в `CreatePaymentRequest` — и шлюз создаст интент с
включённым `automatic_payment_methods`, без привязанного метода, не подтверждая
его: он останется в `requires_payment_method`. Попытка вернётся с
`ConfirmOnClient`, а Payment Element соберёт метод на клиенте по этому
client secret:

```php
$attempt = $gateway->createPayment(new CreatePaymentRequest(
    operationId: new OperationId('order-42-charge-1'),
    amount: Money::minorUnits(2_599, 'USD'),
    // без paymentMethod — покупатель выберет его в браузере
));
```

Передавайте `pm_`-ссылку, когда метод уже существует: собран на клиенте заранее
или сохранён у провайдера.

### Stripe Connect не поддерживается

Платформа Connect получает события подключённых аккаунтов на тот же эндпоинт и
с тем же секретом подписи; отличает их только поле `account` в событии. Этот
пакет моделирует один аккаунт мерчанта, поэтому webhook-маппер **отвергает**
любое событие с `account`, сообщая о нём как о неподдерживаемом (HTTP 204, без
ретраев). Иначе платёж чужого аккаунта был бы привязан к заказу этого мерчанта.
Если вы включаете Connect, вам нужна маршрутизация по аккаунтам, которой в этом
пакете нет.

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

Или соберите тот же пайплайн одним вызовом, передав только durable-границу
(event store и режим подтверждения), которая остаётся на стороне приложения:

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

## Безопасность

- Получайте `sk_*` и `whsec_*` из хранилища секретов; не логируйте и не
  сериализуйте их. `StripeCredentials`, `StripeWebhookSecret` и
  `ConfirmOnClient` помогают: каждый скрывает значение из `__debugInfo()` и
  запрещает `__serialize()`, потому что `#[\SensitiveParameter]` редактирует
  только stack trace — но не `var_dump()`, не дампер страницы ошибки и не дамп
  контейнера.
- События, принадлежащие подключённому аккаунту, отвергаются, а не маппятся —
  см. «Stripe Connect не поддерживается» выше.
- `client_secret` PaymentIntent безопасен только для браузера покупателя и
  нигде больше: передавайте его на фронтенд через `ConfirmOnClient`, но не
  пускайте в логи, персистенцию и вебхук-пейлоады.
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
