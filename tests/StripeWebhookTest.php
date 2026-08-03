<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests;

use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\UnsupportedWebhookEventException;
use Rasuvaeff\Payments\WebhookInput;
use Rasuvaeff\PaymentsContracts\PaymentProvider;
use Rasuvaeff\PaymentsContracts\PaymentState;
use Rasuvaeff\PaymentsContracts\ProviderEventType;
use Rasuvaeff\PaymentsContracts\RefundState;
use Rasuvaeff\PaymentsStripe\StripeWebhookEventRecognizer;
use Rasuvaeff\PaymentsStripe\StripeWebhookEventTypeExtractor;
use Rasuvaeff\PaymentsStripe\StripeWebhookPayloadMapper;
use Rasuvaeff\PaymentsStripe\StripeWebhookSecret;
use Rasuvaeff\PaymentsStripe\StripeWebhookValidator;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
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

        Assert::true($result->valid);
        Assert::same($result->providerEventId, 'evt_fixturePaymentSucceeded');
        Assert::null($result->reason);
    }

    public function enforcesProviderHeaderAndEventIdGrammars(): void
    {
        $body = Fixture::read(name: 'webhook-payment-intent-succeeded');
        $foreign = new WebhookInput(
            rawBody: $body,
            provider: new PaymentProvider(value: 'other'),
            headers: ['Stripe-Signature' => 't=' . self::NOW . ',v1=' . $this->signature(body: $body)],
        );
        Assert::false($this->validator()->validate(input: $foreign)->valid);

        foreach ([
            '',
            'v1=' . $this->signature(body: $body),
            't=' . self::NOW,
            't=x' . self::NOW . ',v1=' . $this->signature(body: $body),
            't=' . self::NOW . ',v1=x' . $this->signature(body: $body),
        ] as $header) {
            Assert::false($this->validator()->validate(input: $this->input(body: $body, signature: $header))->valid);
        }

        foreach (['bad_evt_fixture', 'xevt_fixture', 'evt_' . str_repeat('x', 252)] as $eventId) {
            $invalidBody = '{"id":"' . $eventId . '","type":"payment_intent.succeeded"}';
            $result = $this->validator()->validate(input: $this->input(
                body: $invalidBody,
                signature: 't=' . self::NOW . ',v1=' . $this->signature(body: $invalidBody),
            ));
            Assert::false($result->valid);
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
        Assert::true($boundary->valid);

        $zeroTolerance = new StripeWebhookValidator(
            secret: new StripeWebhookSecret(value: 'whsec_fixture'),
            clock: new FixedClock(time: new \DateTimeImmutable('@' . self::NOW)),
            toleranceSeconds: 0,
        );
        Assert::true($zeroTolerance->validate(input: $this->input(
            body: $body,
            signature: 't=' . self::NOW . ',v1=' . $this->signature(body: $body),
        ))->valid);

        foreach ([-1, 86_401] as $tolerance) {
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
        Assert::false($this->validator()->validate(input: $this->input(
            body: $invalidBody,
            signature: 't=' . self::NOW . ',v1=' . $this->signature(body: $invalidBody),
        ))->valid);
    }

    #[DataProvider('invalidSignatureProvider')]
    public function rejectsInvalidSignatureConditions(int $timestamp, string $signature): void
    {
        $body = Fixture::read(name: 'webhook-payment-intent-succeeded');
        $header = 't=' . $timestamp . ',v1=' . ($signature === 'valid'
            ? $this->signature(body: $body, timestamp: $timestamp)
            : $signature);
        $result = $this->validator()->validate(input: $this->input(body: $body, signature: $header));

        Assert::false($result->valid);
        Assert::null($result->providerEventId);
    }

    /** @return iterable<string, array{int, string}> */
    public static function invalidSignatureProvider(): iterable
    {
        yield 'stale' => [self::NOW - 301, 'valid'];
        yield 'future' => [self::NOW + 301, 'valid'];
        yield 'wrong hmac' => [self::NOW, str_repeat('a', 64)];
        yield 'invalid v1 grammar' => [self::NOW, 'not-hex'];
    }

    #[Property(runs: 150)]
    public function changingSignedBodyInvalidatesSignature(string $suffix): void
    {
        $body = Fixture::read(name: 'webhook-payment-intent-succeeded');
        $changed = $body . ($suffix !== '' ? $suffix : 'x');
        $result = $this->validator()->validate(input: $this->input(
            body: $changed,
            signature: 't=' . self::NOW . ',v1=' . $this->signature(body: $body),
        ));

        Assert::false($result->valid);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function changingSignedBodyInvalidatesSignatureGenerators(): array
    {
        return ['suffix' => Gen::stringAscii()];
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

    public function reportsRecognizedButUnsupportedEvents(): void
    {
        $body = '{"id":"evt_fixtureCustomer","created":1785686402,"type":"customer.created","data":{"object":{"id":"cus_fixture"}}}';

        Expect::exception(UnsupportedWebhookEventException::class);
        (new StripeWebhookPayloadMapper())->map(
            input: $this->input(body: $body),
            type: new ProviderEventType(provider: $this->provider(), name: 'customer.created'),
        );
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
