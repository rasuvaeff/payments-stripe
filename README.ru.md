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

- PHP 8.3-8.5 с `ext-filter` (и `ext-mbstring`, его требует `rasuvaeff/schema`)
- `rasuvaeff/payments` `^0.5`
- `rasuvaeff/schema` — разбирает ответы Stripe и тела вебхуков; он приносит
  `rasuvaeff/property-testing-core` в рантайм-зависимости.
- PSR-17 фабрики запросов/потоков, `TransportInterface` и часы PSR-20

**PHP 8.6 пока нет.** `rasuvaeff/schema` поддерживает PHP 8.3-8.5; адаптер
добавит 8.6, когда его поддержат зависимости, а адаптер PayPal уже на нём
работает.

По умолчанию адаптер фиксирует Stripe API `2026-07-29.dahlia`.
`StripeGatewayConfig` принимает другой `apiVersion` только из той же серии
`dahlia` (например `2026-08-26.dahlia`) и бросает `InvalidArgumentException`
для любой другой серии: формы ответов и событий следуют серии, и другой серии
Stripe API нужна другая версия этого адаптера.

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
`CancelGatewayInterface`, `ConfirmGatewayInterface` и
`RefundGatewayInterface`.

`PaymentAttempt::$amount` — сумма, на которую интент создан (авторизован);
`PaymentAttempt::$capturedAmount` — `amount_received` Stripe: ноль до capture,
меньше `amount` после частичного, `null`, если ответ поля не содержит. Это
захваченная сумма брутто: рефанды её не уменьшают (`amount_received` у Stripe
тоже не падает). Сверяйте собранное с `capturedAmount`, а возвраты — с
`RefundAttempt`.

Частичный capture (`amount_to_capture`) и частичный refund (`amount`) Stripe
принимает в валюте PaymentIntent: у capture поля валюты нет, а необязательный
`currency` у refund относится только к рефандам без PaymentIntent (на баланс
клиента), не к тем, что создаёт этот адаптер. Поэтому если задан
`CapturePaymentRequest::$amount` или `CreateRefundRequest::$amount`, gateway
сначала читает интент (`GET /v1/payment_intents/{id}`) и бросает
`InvalidArgumentException` **до** отправки чего-либо, если валюта не совпадает:
иначе refund 1000 JPY на USD-платёж вернул бы $10.00. Полный capture или refund
(без суммы) лишнего вызова не делает. Refund, на который Stripe ответил в
валюте, отличной от запрошенной, даёт `MalformedResponseException` с id рефанда.

### Валюты и суммы

`Money::$minorUnits` — минорная единица ISO 4217 (контракт ядра). Для
нескольких валют Stripe отступает от неё
([Stripe: zero-decimal currencies and special cases](https://docs.stripe.com/currencies#zero-decimal)),
и адаптер конвертирует:

| Валюта | Экспонента ISO | `amount` у Stripe | Адаптер |
|---|---|---|---|
| ISK, UGX | 0 | двузначная (`500` = 5 ISK) | умножает на 100 при отправке и делит при чтении; сумма в ответе, не кратная 100, — `MalformedResponseException` |
| MGA | 2 | без дробной части (`100` = 100 MGA) | сумму, не кратную 100, отвергает `InvalidArgumentException` до любого запроса; делит на 100 при отправке и умножает при чтении |
| BHD, JOD, KWD, OMR, TND | 3 | трёхзначная, последняя цифра `0` | сумму, не кратную 10, отвергает `InvalidArgumentException` до любого запроса |
| HUF, TWD | 2 | двузначная для платежей (правило кратности 100 — для выплат) | без изменений |
| остальные | как ISO | как ISO | без изменений |

Список — полная разность экспонент ISO 4217 и списка zero-decimal Stripe с
особыми случаями; её закрепляет тест по обоим источникам, скопированным в
`fixtures/currencies/stripe-amounts.json`. Две строки держатся не на живой
проверке:

- UGX стоит и в списке zero-decimal Stripe, *и* среди особых случаев («to
  charge 5 UGX, provide 500»). Адаптер следует особому случаю, как для ISK;
  перед боевыми платежами в UGX проверьте одним платежом в test mode.
- Страница валют Stripe больше не описывает трёхзначные валюты; правило
  «последняя цифра 0» взято из её прежнего раздела three-decimal. Отказ здесь —
  безопасная сторона.

Нулевую или слишком маленькую сумму отвергает Stripe; такой отказ приходит как
`PaymentException`.

### Ручное подтверждение

`ConfirmationMethod::Manual` с методом `pm_` создаёт интент неподтверждённым.
Подтвердить такой интент Stripe разрешает только секретным ключом, поэтому
`ConfirmOnClient` в попытке нет; подтверждайте на сервере:

```php
use Rasuvaeff\Payments\PaymentOperationRequest;

$confirmed = $gateway->confirmPayment(new PaymentOperationRequest(
    operationId: new OperationId(value: 'checkout-2026-0001-confirm'),
    payment: $attempt->payment,
    idempotencyKey: 'stripe-checkout-2026-0001-confirm-1',
));
```

`Manual` без метода оплаты (отложенный поток) отвергается
`InvalidArgumentException` до запроса: Stripe.js его не подтвердит, а на
сервере подтверждать нечем.

### Адрес возврата при серверном подтверждении

Подтверждению на сервере — одношаговому потоку (метод `pm_`, `Automatic`,
подтверждение при создании) или `confirmPayment()` — может понадобиться
покупатель: 3-D Secure или метод с редиректом. Передайте в запросе `returnUrl`,
и шлюз отправит его в Stripe как `return_url`:

```php
$attempt = $gateway->createPayment(request: new CreatePaymentRequest(
    operationId: new OperationId(value: 'checkout-2026-0001'),
    amount: new Money(minorUnits: 2599, currency: 'USD'),
    paymentMethod: new PaymentMethodReference(id: 'pm_123'),
    returnUrl: 'https://shop.example/orders/2026-0001/return',
));

if ($attempt->nextAction instanceof RedirectToUrl) {
    // отправьте покупателя на $attempt->nextAction->url
}
```

Когда покупатель вернулся, прочитайте платёж через `retrievePayment()` и
действуйте по его состоянию; строка запроса, которую Stripe дописывает к адресу
возврата, ничего не доказывает.

Без `returnUrl` Stripe некуда вернуть покупателя. На подтверждение, которому он
нужен, придёт `UseSdk`, а client secret, без которого Stripe.js его не завершит,
пакет не выдаёт: адаптер отдаёт секрет только через `ConfirmOnClient`, но не
рядом с `UseSdk` и не для интента с ручным подтверждением. Поэтому
передавайте `returnUrl` везде, где серверное подтверждение может встретить
3-D Secure, либо используйте отложенный поток, где подтверждает браузер.

`return_url` отправляется только в вызове, который подтверждает интент: на
неподтверждённом создании Stripe его отвергает. Поэтому отложенный поток и
создание с `Manual` его не передают (браузер отдаёт Stripe.js свой адрес, а
`confirmPayment()` отправляет адрес из своего запроса). У `cancelUrl` аналога в
Stripe нет, он игнорируется.

### Идемпотентность, таймауты и ретраи

- `CreatePaymentRequest` без `idempotencyKey` получает UUID от ядра, и адаптер
  шлёт его в `Idempotency-Key`. Ретрай — повторная отправка того же объекта
  запроса (или сохраните `$request->idempotencyKey`).
- Capture, confirm, cancel и refund шлют `Idempotency-Key`, только если ключ
  задан. Без него ретрай после таймаута может списать или вернуть деньги
  дважды: передавайте стабильный ключ в каждый вызов, который может
  повториться. Stripe хранит ключи 24 часа.
- Адаптер не задаёт таймаутов и ничего не повторяет. Настройте таймаут
  PSR-18-клиента, повторяйте только вызовы с ключом (например, `rasuvaeff/retry`
  вокруг транспорта) и учитывайте `$attempt->requestInfo->retryAfterSeconds` /
  `RateLimitedException`.
- Отказ карты при подтверждающем create приходит как HTTP 402, а интент уже
  создан: `ProviderDeclinedException` несёт его id в `details['payment_intent']`
  и `decline_code`. Подвяжите к этому интенту новый метод оплаты вместо
  создания второго.
- Stripe сохраняет первый ответ на ключ, как только эндпоинт начал
  выполняться, включая ошибки (отказ карты, отклонённый возврат), и отвечает
  им на ретрай с тем же ключом: запросу, исправленному после такого отказа,
  нужен новый ключ. Запрос, не прошедший валидацию параметров или
  столкнувшийся с параллельным запросом с тем же ключом, ничего не сохраняет —
  его можно повторить с тем же ключом. Ключ, повторённый с другими
  параметрами, даёт `IdempotencyConflictException` (`providerType`
  `idempotency_error`) — ошибка вызывающего кода, не повторять. То же
  исключение с `providerCode` `idempotency_key_in_use` (HTTP 409) значит, что
  первый запрос с этим ключом ещё выполняется: повторить позже с тем же ключом.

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
    echo json_encode(['client_secret' => $attempt->nextAction->clientSecret()]);
}
```

Более конкретное действие (`RedirectToUrl`, `UseSdk`) всегда побеждает
`ConfirmOnClient`; терминальные состояния (`Succeeded`, `Failed`, `Canceled`) и
интенты с `confirmation_method=manual` его никогда не показывают. Секрет
доступен через `clientSecret()`, поэтому `json_encode()` попытки его не
содержит.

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

### Чего этот адаптер не покрывает

Адаптер отображает провайдер-нейтральный контракт: разовые PaymentIntent,
capture, отмену, возвраты и их вебхуки. Остальной Stripe в него не входит:

| Не покрыто | Примечания |
|---|---|
| Сохранённые методы оплаты, списания без покупателя, SetupIntents | `setup_future_usage`, `off_session` и данные мандата не отправляются |
| Customers | готовый id `cus_…` передаётся как есть; создание и изменение — нет |
| Checkout Sessions, Payment Links, подписки, инвойсы | их события (`checkout.session.*`, `invoice.*`) получают ответ «не поддерживается» |
| Споры и чарджбэки | `charge.dispute.*` не наблюдаются; следите за ними в Dashboard или через SDK |
| Connect | см. выше |
| `payment_method_types`, `payment_method_options`, `receipt_email`, `shipping`, statement descriptor | не отправляются; доступны методы, включённые в Dashboard |
| Изменение суммы интента, списки, поиск, `expand` | недоступны |
| Комиссии и нетто-суммы, бренд и последние четыре цифры карты, ссылка на чек | из ответа не читаются |

Официальный SDK `stripe/stripe-php` можно поставить рядом с пакетом для любого
из этих пунктов: сам платёж ведите через адаптер, а объекты вокруг него —
через SDK.

Юнит-тесты работают на записанных фикстурах. Со Stripe разговаривает только
sandbox-сьют (`composer test:integration`, см. «Разработка»), и ему нужен ваш
тестовый ключ: прогоните его и одну тестовую карту с 3-D Secure через свой
чекаут до выхода в прод.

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
секунд (от 1 до 86400 секунд; 0 Stripe использовать не советует). Маппинг поддерживает `payment_intent.*` и `refund.*`. Другие
синтаксически корректные события Stripe распознаются и возвращаются как
unsupported, чтобы приложение могло осознанно подтвердить их получение.

Подпишите endpoint на события, по которым идёт сверка, — обычно
`payment_intent.succeeded`, `payment_intent.payment_failed`,
`payment_intent.canceled`, `payment_intent.amount_capturable_updated`,
`refund.created`, `refund.updated` и `refund.failed`. Диспуты
(`charge.dispute.*`) и `charge.refunded` не маппятся: чарджбэки вне рамок
адаптера, а возврат из Dashboard виден через `refund.*`. Форма события
следует версии API endpoint'а, а не версии, зафиксированной адаптером, поэтому
создавайте endpoint с версией серии `dahlia` (`2026-07-29.dahlia`). Событие,
чей `api_version` другой серии, бросает `LogicException` с этой версией: оно
выходит из пайплайна ядра, доставка получает 5xx, и Stripe повторяет её (до
трёх дней), пока endpoint не переведут на версию `dahlia`, — ответ 204 навсегда
потерял бы все платёжные события неверно настроенного endpoint'а.
Пейлоад, который
адаптер не может прочитать, — `MalformedResponseException` с JSON-путём; ядро
превращает его в терминальный `RejectedWebhookEvent`.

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
  контейнера. `var_dump()`, `print_r()` и Symfony VarDumper (`dump()`/`dd()`,
  проверено на 8.2) показывают `[REDACTED]`; `var_export()`, приведение
  `(array)` и дампер, который не смотрит на `__debugInfo()`, читают приватное
  свойство напрямую — к этим объектам их не применять.
- События, принадлежащие подключённому аккаунту, отвергаются, а не маппятся —
  см. «Stripe Connect не поддерживается» выше.
- `client_secret` PaymentIntent безопасен только для браузера покупателя и
  нигде больше: передавайте его на фронтенд через `ConfirmOnClient`, но не
  пускайте в логи, персистенцию и вебхук-пейлоады.
- Проверяйте точное сырое тело вебхука до разбора и сохранения.
- Ограничивайте размер HTTP body до создания `WebhookInput`.
- Используйте стабильный уникальный idempotency key для каждой операции
  провайдера; см. «Идемпотентность, таймауты и ретраи».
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

Sandbox-сьют (`composer test:integration`) запускается только с ключом
тестового режима (`STRIPE_SECRET_KEY=sk_test_…` или `rk_test_…`) и иначе
пропускается; к боевому Stripe он не обращается.

## Лицензия

BSD-3-Clause
