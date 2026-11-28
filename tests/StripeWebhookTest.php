<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests;

use Rasuvaeff\Payments\InvalidWebhook;
use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\PaymentProvider;
use Rasuvaeff\Payments\PaymentState;
use Rasuvaeff\Payments\ProviderEventType;
use Rasuvaeff\Payments\RefundState;
use Rasuvaeff\Payments\UnsupportedWebhookEventException;
use Rasuvaeff\Payments\ValidWebhook;
use Rasuvaeff\Payments\WebhookInput;
use Rasuvaeff\PaymentsStripe\Internal\StripeResponseMapper;
use Rasuvaeff\PaymentsStripe\Internal\StripeSchema;
use Rasuvaeff\PaymentsStripe\Internal\StripeWebhookPayload;
use Rasuvaeff\PaymentsStripe\StripeWebhookEventRecognizer;
use Rasuvaeff\PaymentsStripe\StripeWebhookEventTypeExtractor;
use Rasuvaeff\PaymentsStripe\StripeWebhookPayloadMapper;
use Rasuvaeff\PaymentsStripe\StripeWebhookSecret;
use Rasuvaeff\PaymentsStripe\StripeWebhookValidator;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(StripeWebhookSecret::class)]
#[Covers(StripeWebhookValidator::class)]
#[Covers(StripeWebhookEventTypeExtractor::class)]
#[Covers(StripeWebhookEventRecognizer::class)]
#[Covers(StripeWebhookPayloadMapper::class)]
#[Covers(StripeResponseMapper::class)]
#[Covers(StripeSchema::class)]
#[Covers(StripeWebhookPayload::class)]
final class StripeWebhookTest
{
    private const int NOW = 1_785_686_500;

    public function validatesExactPayloadWithAnyV1Signature(): void
    {
        $body = Fixture::read(name: 'webhook-payment-intent-succeeded');
        $input = $this->input(
            body: $body,
            signature: 't=' . self::NOW . ',v0=legacy,v1=' . str_repeat('0', 64)
                . ',v1=' . $this->signature(body: $body),
        );
        $result = $this->validator()->validate(input: $input);

        Assert::instanceOf($result, ValidWebhook::class);
        Assert::same($result->providerEventId, 'evt_fixturePaymentSucceeded');
    }

    public function enforcesProviderHeaderAndEventIdGrammars(): void
    {
        $body = Fixture::read(name: 'webhook-payment-intent-succeeded');
        $foreign = new WebhookInput(
            rawBody: $body,
            provider: new PaymentProvider(value: 'other'),
            headers: ['Stripe-Signature' => 't=' . self::NOW . ',v1=' . $this->signature(body: $body)],
        );
        Assert::instanceOf($this->validator()->validate(input: $foreign), InvalidWebhook::class);

        foreach ([
            '',
            'v1=' . $this->signature(body: $body),
            't=' . self::NOW,
            't=x' . self::NOW . ',v1=' . $this->signature(body: $body),
            't=' . self::NOW . ',v1=x' . $this->signature(body: $body),
        ] as $header) {
            Assert::instanceOf(
                $this->validator()->validate(input: $this->input(body: $body, signature: $header)),
                InvalidWebhook::class,
            );
        }

        foreach (['bad_evt_fixture', 'xevt_fixture', 'evt_' . str_repeat('x', 252)] as $eventId) {
            $invalidBody = '{"id":"' . $eventId . '","type":"payment_intent.succeeded"}';
            $result = $this->validator()->validate(input: $this->input(
                body: $invalidBody,
                signature: 't=' . self::NOW . ',v1=' . $this->signature(body: $invalidBody),
            ));
            Assert::instanceOf($result, InvalidWebhook::class);
        }
    }

    public function validatesToleranceBoundariesAndRejectsInvalidJsonAfterHmac(): void
    {
        $body = Fixture::read(name: 'webhook-payment-intent-succeeded');
        $boundaryTimestamp = self::NOW - 300;
        $boundary = $this->validator()->validate(input: $this->input(
            body: $body,
            signature: ' t=' . $boundaryTimestamp . ' , v1=' . $this->signature(
                body: $body,
                timestamp: $boundaryTimestamp,
            ),
        ));
        Assert::instanceOf($boundary, ValidWebhook::class);

        $oneSecond = new StripeWebhookValidator(
            secret: new StripeWebhookSecret(value: 'whsec_fixture'),
            clock: new FixedClock(time: new \DateTimeImmutable('@' . self::NOW)),
            toleranceSeconds: 1,
        );
        Assert::instanceOf($oneSecond->validate(input: $this->input(
            body: $body,
            signature: 't=' . (self::NOW - 1) . ',v1=' . $this->signature(body: $body, timestamp: self::NOW - 1),
        )), ValidWebhook::class);

        // Stripe: "Don't use a tolerance value of 0" (https://docs.stripe.com/webhooks).
        foreach ([-1, 0, 86_401] as $tolerance) {
            try {
                new StripeWebhookValidator(
                    secret: new StripeWebhookSecret(value: 'whsec_fixture'),
                    clock: new FixedClock(time: new \DateTimeImmutable('@' . self::NOW)),
                    toleranceSeconds: $tolerance,
                );
                Assert::fail('Expected invalid webhook tolerance');
            } catch (\InvalidArgumentException) {
            }
        }

        $invalidBody = '{';
        Assert::instanceOf($this->validator()->validate(input: $this->input(
            body: $invalidBody,
            signature: 't=' . self::NOW . ',v1=' . $this->signature(body: $invalidBody),
        )), InvalidWebhook::class);
    }

    #[DataProvider('invalidSignatureProvider')]
    public function rejectsInvalidSignatureConditions(int $timestamp, string $signature): void
    {
        $body = Fixture::read(name: 'webhook-payment-intent-succeeded');
        $header = 't=' . $timestamp . ',v1=' . ($signature === 'valid'
            ? $this->signature(body: $body, timestamp: $timestamp)
            : $signature);
        $result = $this->validator()->validate(input: $this->input(body: $body, signature: $header));

        Assert::instanceOf($result, InvalidWebhook::class);
    }

    /** @return iterable<string, array{int, string}> */
    public static function invalidSignatureProvider(): iterable
    {
        yield 'stale' => [self::NOW - 301, 'valid'];
        yield 'future' => [self::NOW + 301, 'valid'];
        yield 'wrong hmac' => [self::NOW, str_repeat('a', 64)];
        yield 'invalid v1 grammar' => [self::NOW, 'not-hex'];
    }

    #[Property(runs: 150, auto: true)]
    public function changingSignedBodyInvalidatesSignature(string $suffix): void
    {
        $body = Fixture::read(name: 'webhook-payment-intent-succeeded');
        $changed = $body . ($suffix !== '' ? $suffix : 'x');
        Classify::cover($suffix !== '', 'non-empty suffix', 5);
        Classify::when($suffix === '', 'empty suffix (fallback)');
        $result = $this->validator()->validate(input: $this->input(
            body: $changed,
            signature: 't=' . self::NOW . ',v1=' . $this->signature(body: $body),
        ));

        Assert::instanceOf($result, InvalidWebhook::class);
    }

    /** @return iterable<string, array{string}> */
    public static function changingSignedBodyInvalidatesSignatureExamples(): iterable
    {
        yield 'empty suffix' => [''];
        yield 'single whitespace byte' => [" "];
    }

    public function extractsRecognizesAndMapsPaymentEvent(): void
    {
        $input = $this->input(body: Fixture::read(name: 'webhook-payment-intent-succeeded'));
        $extractor = new StripeWebhookEventTypeExtractor();
        $recognizer = new StripeWebhookEventRecognizer();
        $name = $extractor->extract(input: $input);
        $type = $recognizer->recognize(providerEventType: $name ?? '');

        Assert::same($name, 'payment_intent.succeeded');
        Assert::instanceOf($type, ProviderEventType::class);
        $event = (new StripeWebhookPayloadMapper())->map(input: $input, type: $type);
        Assert::same($event->providerEventId, 'evt_fixturePaymentSucceeded');
        Assert::same($event->payment->id, 'pi_fixtureSucceeded');
        Assert::same($event->state, PaymentState::Succeeded);
        Assert::same($event->rawStatus, 'succeeded');
        Assert::same($event->occurredAt->getTimestamp(), 1_785_686_402);
        Assert::same($event->payload, []);
        Assert::null($event->refund);
    }

    public function mapsRefundEvent(): void
    {
        $input = $this->input(body: Fixture::read(name: 'webhook-refund-failed'));
        $type = new ProviderEventType(provider: $this->provider(), name: 'refund.failed');
        $event = (new StripeWebhookPayloadMapper())->map(input: $input, type: $type);

        Assert::same($event->payment->id, 'pi_fixtureSucceeded');
        Assert::same($event->refund?->id, 're_fixtureFailed');
        Assert::same($event->state, RefundState::Failed);
        Assert::same($event->payload, []);
    }

    public function recognizesStripeGrammarAndRejectsOtherStrings(): void
    {
        $recognizer = new StripeWebhookEventRecognizer();

        Assert::instanceOf(
            $recognizer->recognize(providerEventType: 'v1.billing.meter.error_report_triggered'),
            ProviderEventType::class,
        );
        Assert::null($recognizer->recognize(providerEventType: 'payment intent succeeded'));
        Assert::null($recognizer->recognize(providerEventType: str_repeat('a', 256)));
    }

    public function acceptsMaximumTolerance(): void
    {
        $validator = new StripeWebhookValidator(
            secret: new StripeWebhookSecret(value: 'whsec_fixture'),
            clock: new FixedClock(time: new \DateTimeImmutable('@' . self::NOW)),
            toleranceSeconds: 86_400,
        );
        $body = Fixture::read(name: 'webhook-payment-intent-succeeded');

        Assert::instanceOf(
            $validator->validate(input: $this->input(
                body: $body,
                signature: 't=' . (self::NOW - 86_400) . ',v1=' . $this->signature(body: $body, timestamp: self::NOW - 86_400),
            )),
            ValidWebhook::class,
        );
    }

    #[DataProvider('invalidReasonProvider')]
    public function reportsTheExactReasonForEachRejection(string $signature, string $reason): void
    {
        $body = Fixture::read(name: 'webhook-payment-intent-succeeded');
        $header = str_replace('{sig}', $this->signature(body: $body), $signature);
        $result = $this->validator()->validate(input: $this->input(body: $body, signature: $header));

        Assert::instanceOf($result, InvalidWebhook::class);
        Assert::same($result->reason, $reason);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidReasonProvider(): iterable
    {
        $malformed = 'Stripe-Signature header is malformed';

        yield 'timestamp without signature' => ['t=' . self::NOW, $malformed];
        yield 'signature without timestamp' => ['v1={sig}', $malformed];
        yield 'timestamp value with leading space' => ['t= ' . self::NOW . ',v1={sig}', $malformed];
        yield 'timestamp beyond integer range' => ['t=' . str_repeat('9', 30) . ',v1={sig}', $malformed];
        yield 'signature failing the hex grammar' => ['t=' . self::NOW . ',v1=not-hex', $malformed];
        yield 'timestamp carrying a second separator' => ['t=' . self::NOW . '=x,v1={sig}', $malformed];
        yield 'epoch timestamp is parsed, not discarded' => [
            't=0,v1={sig}',
            'Stripe webhook timestamp is outside the allowed tolerance',
        ];
        yield 'wrong hmac' => ['t=' . self::NOW . ',v1=' . str_repeat('a', 64), 'Stripe webhook signature is invalid'];
    }

    public function reportsNonObjectBodyAfterSignatureCheck(): void
    {
        $body = '[]';
        $result = $this->validator()->validate(input: $this->input(
            body: $body,
            signature: 't=' . self::NOW . ',v1=' . $this->signature(body: $body),
        ));

        Assert::instanceOf($result, InvalidWebhook::class);
        Assert::same($result->reason, 'Stripe webhook body is not a JSON object');
    }

    public function acceptsEventIdAtTheLengthBoundary(): void
    {
        $body = '{"id":"evt_' . str_repeat('a', 251) . '","type":"payment_intent.succeeded"}';
        $result = $this->validator()->validate(input: $this->input(
            body: $body,
            signature: 't=' . self::NOW . ',v1=' . $this->signature(body: $body),
        ));

        Assert::instanceOf($result, ValidWebhook::class);
        Assert::same(strlen($result->providerEventId), 255);
    }

    public function recognizesTypeAtTheLengthBoundaryAndRequiresAStartAnchor(): void
    {
        $recognizer = new StripeWebhookEventRecognizer();
        $longest = str_repeat('a', 252) . '.bb';

        Assert::same(strlen($longest), 255);
        Assert::instanceOf($recognizer->recognize(providerEventType: $longest), ProviderEventType::class);
        Assert::null($recognizer->recognize(providerEventType: '9payment_intent.succeeded'));
    }

    #[DataProvider('unusableEventTypeProvider')]
    public function extractsNothingFromAnUnusableTypeField(string $body): void
    {
        Assert::null((new StripeWebhookEventTypeExtractor())->extract(input: $this->input(body: $body)));
    }

    /** @return iterable<string, array{string}> */
    public static function unusableEventTypeProvider(): iterable
    {
        yield 'absent' => ['{"id":"evt_1"}'];
        yield 'not a string' => ['{"id":"evt_1","type":7}'];
        yield 'empty string' => ['{"id":"evt_1","type":""}'];
        // The extractor runs outside the processor's mapping guard: a throw
        // would be answered 503 and redelivered forever (core 0.3 contract).
        yield 'invalid JSON' => ['{"id":'];
        yield 'JSON list' => ['["payment_intent.succeeded"]'];
        yield 'JSON scalar' => ['"payment_intent.succeeded"'];
        yield 'integer keys' => ['{"0":"payment_intent.succeeded"}'];
    }

    /**
     * An oversized status is a malformed payload: terminal, acknowledged,
     * never the bare `InvalidArgumentException` that releases the claim and
     * gets 503.
     */
    public function refusesAnOversizedStatusAsMalformed(): void
    {
        $body = '{"id":"evt_1","created":1785686402,"type":"payment_intent.succeeded",'
            . '"data":{"object":{"id":"pi_1","status":"' . str_repeat('s', 256) . '"}}}';

        Expect::exception(MalformedResponseException::class)
            ->withMessage('Stripe event PaymentIntent is malformed: $.status String length must be at most 255, got 256');
        (new StripeWebhookPayloadMapper())->map(
            input: $this->input(body: $body),
            type: new ProviderEventType(provider: $this->provider(), name: 'payment_intent.succeeded'),
        );
    }

    public function reportsRecognizedButUnsupportedEvents(): void
    {
        $body = '{"id":"evt_fixtureCustomer","created":1785686402,"type":"customer.created","data":{"object":{"id":"cus_fixture"}}}';

        Expect::exception(UnsupportedWebhookEventException::class);
        (new StripeWebhookPayloadMapper())->map(
            input: $this->input(body: $body),
            type: new ProviderEventType(provider: $this->provider(), name: 'customer.created'),
        );
    }

    /**
     * A Connect platform receives its connected accounts' events on the same
     * endpoint, signed with the same secret; only `account` tells them apart.
     * Mapping one would attach a foreign account's payment to this merchant's
     * order, so it is refused — and refused terminally, because redelivery
     * would carry the same field.
     */
    public function refusesEventsBelongingToAConnectedAccount(): void
    {
        $body = '{"id":"evt_connect","created":1785686402,"account":"acct_other","type":"payment_intent.succeeded",'
            . '"data":{"object":{"id":"pi_other","status":"succeeded","amount":2599,"currency":"usd"}}}';

        Expect::exception(UnsupportedWebhookEventException::class)
            ->withMessage('Stripe webhook belongs to a connected account; Stripe Connect is not supported');
        (new StripeWebhookPayloadMapper())->map(
            input: $this->input(body: $body),
            type: new ProviderEventType(provider: $this->provider(), name: 'payment_intent.succeeded'),
        );
    }

    /**
     * An event's shape follows the endpoint's API version. An endpoint on
     * another series than the one this adapter maps is a configuration
     * error: never mapped by guess, and never answered 204 (which would drop
     * the event) — a LogicException leaves the delivery retryable.
     */
    #[DataProvider('eventApiVersionProvider')]
    public function checksTheEventApiVersionSeries(string|int|null $apiVersion, bool $accepted): void
    {
        $body = '{"id":"evt_version","created":1785686402,"api_version":' . json_encode($apiVersion) . ',"type":"payment_intent.succeeded",'
            . '"data":{"object":{"id":"pi_version","status":"succeeded","amount":2599,"currency":"usd"}}}';
        $map = fn(): mixed => (new StripeWebhookPayloadMapper())->map(
            input: $this->input(body: $body),
            type: new ProviderEventType(provider: $this->provider(), name: 'payment_intent.succeeded'),
        );

        if ($accepted) {
            Assert::same($map()->state, PaymentState::Succeeded);

            return;
        }

        Expect::exception(\LogicException::class)->withMessage(
            'Stripe event API version ' . $apiVersion . ' is not of the dahlia series this adapter maps; '
            . 'create the webhook endpoint with a dahlia API version',
        );
        $map();
    }

    /** @return iterable<string, array{string|int|null, bool}> */
    public static function eventApiVersionProvider(): iterable
    {
        yield 'not a string (ignored, as absent)' => [20260729, true];
        yield 'series name without its dot' => ['2026-09-30.notdahlia', false];
        yield 'pinned' => ['2026-07-29.dahlia', true];
        yield 'later dahlia' => ['2026-08-26.dahlia', true];
        yield 'absent (legacy event)' => [null, true];
        yield 'endive' => ['2026-09-30.endive', false];
        yield 'clover' => ['2025-12-15.clover', false];
    }

    public function mapsOwnAccountEventsWhenTheAccountFieldIsAbsent(): void
    {
        $event = (new StripeWebhookPayloadMapper())->map(
            input: $this->input(body: Fixture::read(name: 'webhook-payment-intent-succeeded')),
            type: new ProviderEventType(provider: $this->provider(), name: 'payment_intent.succeeded'),
        );

        Assert::same($event->state, PaymentState::Succeeded);
    }

    public function rejectsMismatchedOrMalformedEvents(): void
    {
        $input = $this->input(body: Fixture::read(name: 'webhook-payment-intent-succeeded'));

        Expect::exception(MalformedResponseException::class)
            ->withMessage('Stripe webhook type does not match the recognized event type');
        (new StripeWebhookPayloadMapper())->map(
            input: $input,
            type: new ProviderEventType(provider: $this->provider(), name: 'payment_intent.failed'),
        );
    }

    public function rejectsMalformedMappedReferences(): void
    {
        $mapper = new StripeWebhookPayloadMapper();
        $cases = [
            [
                '{"id":"xevt_fixture","created":1785686402,"type":"payment_intent.succeeded","data":{"object":{"id":"pi_fixture","status":"succeeded"}}}',
                'payment_intent.succeeded',
            ],
            [
                '{"id":"evt_fixture","created":1785686402,"type":"payment_intent.succeeded","data":{"object":{"id":"xpi_fixture","status":"succeeded"}}}',
                'payment_intent.succeeded',
            ],
            [
                '{"id":"evt_fixture","created":1785686402,"type":"refund.failed","data":{"object":{"id":"xre_fixture","payment_intent":"pi_fixture","status":"failed"}}}',
                'refund.failed',
            ],
            [
                '{"id":"evt_fixture","created":1785686402,"type":"refund.failed","data":{"object":{"id":"re_fixture","payment_intent":"xpi_fixture","status":"failed"}}}',
                'refund.failed',
            ],
        ];

        $rejected = 0;

        foreach ($cases as [$body, $name]) {
            try {
                $mapper->map(
                    input: $this->input(body: $body),
                    type: new ProviderEventType(provider: $this->provider(), name: $name),
                );
                Assert::fail('Expected malformed Stripe webhook reference');
            } catch (MalformedResponseException) {
                ++$rejected;
            }
        }

        Assert::same($rejected, count($cases));
    }

    #[DataProvider('nonPaymentPrefixProvider')]
    public function requiresTheDotSeparatedPrefixNotJustTheWord(string $typeName): void
    {
        $body = '{"id":"evt_1","created":1785686402,"type":"' . $typeName . '","data":{"object":{"id":"pi_1","status":"succeeded"}}}';

        Expect::exception(UnsupportedWebhookEventException::class)
            ->withMessage('Stripe webhook event "' . $typeName . '" is not a payment or refund event');
        (new StripeWebhookPayloadMapper())->map(
            input: $this->input(body: $body),
            type: new ProviderEventType(provider: $this->provider(), name: $typeName),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function nonPaymentPrefixProvider(): iterable
    {
        yield 'payment prefix without separator' => ['payment_intentx.succeeded'];
        yield 'refund prefix without separator' => ['refundx.failed'];
    }

    public function reportsTheExactMalformedReferenceMessage(): void
    {
        $body = '{"id":"evt_1","created":1785686402,"type":"payment_intent.succeeded","data":{"object":{"id":"xpi_1","status":"succeeded"}}}';

        Expect::exception(MalformedResponseException::class)
            ->withMessage('Stripe event PaymentIntent is malformed: $.id String does not match the required pattern');
        (new StripeWebhookPayloadMapper())->map(
            input: $this->input(body: $body),
            type: new ProviderEventType(provider: $this->provider(), name: 'payment_intent.succeeded'),
        );
    }

    public function rejectsNonStringNonObjectPaymentIntentOnRefund(): void
    {
        $body = '{"id":"evt_1","created":1785686402,"type":"refund.failed","data":{"object":{"id":"re_1","payment_intent":7,"status":"failed"}}}';

        Expect::exception(MalformedResponseException::class)
            ->withMessage('Stripe event refund is malformed: $.payment_intent Value does not match any of 2 schemas');
        (new StripeWebhookPayloadMapper())->map(
            input: $this->input(body: $body),
            type: new ProviderEventType(provider: $this->provider(), name: 'refund.failed'),
        );
    }

    public function rejectsListShapedPaymentIntentOnRefund(): void
    {
        $body = '{"id":"evt_1","created":1785686402,"type":"refund.failed","data":{"object":{"id":"re_1","payment_intent":[],"status":"failed"}}}';

        Expect::exception(MalformedResponseException::class)
            ->withMessage('Stripe event refund is malformed: $.payment_intent Value does not match any of 2 schemas');
        (new StripeWebhookPayloadMapper())->map(
            input: $this->input(body: $body),
            type: new ProviderEventType(provider: $this->provider(), name: 'refund.failed'),
        );
    }

    public function acceptsReferenceIdAtTheLengthBoundary(): void
    {
        $paymentId = 'pi_' . str_repeat('a', 252);
        $body = '{"id":"evt_1","created":1785686402,"type":"payment_intent.succeeded","data":{"object":{"id":"'
            . $paymentId . '","status":"succeeded"}}}';
        $event = (new StripeWebhookPayloadMapper())->map(
            input: $this->input(body: $body),
            type: new ProviderEventType(provider: $this->provider(), name: 'payment_intent.succeeded'),
        );

        Assert::same(strlen($event->payment->id), 255);
    }

    /**
     * Over any well-formed event body and any timestamp, a signature is
     * accepted exactly when it covers the untouched bytes and the timestamp
     * lies within the 300 s tolerance on either side; one changed byte or a
     * timestamp one second outside the window is rejected.
     */
    #[Property(runs: 200)]
    public function acceptsExactlyAnUntamperedBodyInsideTheTolerance(int $offset, bool $tamper): void
    {
        $event = Gen::draw(StripeSchema::event()->arbitrary());
        $body = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = self::NOW + $offset;
        $signed = $body;

        if ($tamper) {
            $position = Gen::draw(Gen::intBetween(0, strlen($body) - 1));
            $signed[$position] = $body[$position] === 'a' ? 'b' : 'a';
        }

        $inside = abs($offset) <= 300;
        Classify::cover($inside && !$tamper, 'accepted', 20.0);
        Classify::cover(!$inside, 'outside tolerance', 20.0);
        Classify::cover($tamper, 'tampered', 20.0);

        $result = $this->validator()->validate(input: $this->input(
            body: $signed,
            signature: 't=' . $timestamp . ',v1=' . $this->signature(body: $body, timestamp: $timestamp),
        ));

        Assert::same($result instanceof ValidWebhook, $inside && !$tamper);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function acceptsExactlyAnUntamperedBodyInsideTheToleranceGenerators(): array
    {
        return ['offset' => Gen::intBetween(-600, 600), 'tamper' => Gen::bool()];
    }

    /** @return iterable<string, array{int, bool}> */
    public static function acceptsExactlyAnUntamperedBodyInsideTheToleranceExamples(): iterable
    {
        yield 'upper edge' => [300, false];
        yield 'one past the upper edge' => [301, false];
        yield 'lower edge' => [-300, false];
        yield 'one past the lower edge' => [-301, false];
        yield 'tampered at now' => [0, true];
    }

    private function validator(): StripeWebhookValidator
    {
        return new StripeWebhookValidator(
            secret: new StripeWebhookSecret(value: 'whsec_fixture'),
            clock: new FixedClock(time: new \DateTimeImmutable('@' . self::NOW)),
        );
    }

    private function input(string $body, string $signature = ''): WebhookInput
    {
        return new WebhookInput(
            rawBody: $body,
            provider: $this->provider(),
            headers: $signature !== '' ? ['Stripe-Signature' => $signature] : [],
        );
    }

    private function provider(): PaymentProvider
    {
        return new PaymentProvider(value: 'stripe');
    }

    private function signature(string $body, int $timestamp = self::NOW): string
    {
        return (new StripeWebhookSecret(value: 'whsec_fixture'))->sign(payload: $timestamp . '.' . $body);
    }
}
