<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests;

use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\PaymentsStripe\Internal\StripeSchema;
use Rasuvaeff\Schema\SchemaInterface;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

/**
 * The schema bounds are the byte caps of the core value objects the values
 * end up in; each is pinned at its exact edge, in bytes, not code points.
 */
#[Test]
#[Covers(StripeSchema::class)]
final class StripeSchemaTest
{
    /**
     * @param \Closure(string): array<string, mixed> $payload
     */
    #[DataProvider('boundaryProvider')]
    public function acceptsTheCapAndRefusesOneByteMore(string $what, \Closure $payload, int $maximum, string $error): void
    {
        $schema = $this->schema(what: $what);

        Assert::true(is_array(StripeSchema::parse(schema: $schema, payload: $payload(str_repeat('a', $maximum)), what: $what)));

        foreach ([str_repeat('a', $maximum + 1), str_repeat('é', intdiv($maximum, 2) + 1)] as $tooLong) {
            try {
                StripeSchema::parse(schema: $schema, payload: $payload($tooLong), what: $what);
                Assert::fail('Expected ' . $error . ' to be refused at ' . strlen($tooLong) . ' bytes');
            } catch (MalformedResponseException $exception) {
                Assert::string($exception->getMessage())->contains($error);
            }
        }
    }

    /** @return iterable<string, array{string, \Closure(string): array<string, mixed>, int, string}> */
    public static function boundaryProvider(): iterable
    {
        $intent = static fn(array $extra): array => $extra + ['id' => 'pi_1', 'amount' => 1, 'currency' => 'usd', 'created' => 1, 'status' => 'succeeded'];
        $error = static fn(string $field): \Closure => static fn(string $value): array => $intent(['last_payment_error' => [$field => $value]]);

        yield 'status' => ['PaymentIntent', static fn(string $value): array => $intent(['status' => $value]), 255, '$.status'];
        yield 'client secret' => ['PaymentIntent', static fn(string $value): array => $intent(['client_secret' => $value]), 512, '$.client_secret'];
        yield 'error code' => ['PaymentIntent', $error('code'), 128, '$.last_payment_error.code'];
        yield 'decline code' => ['PaymentIntent', $error('decline_code'), 128, '$.last_payment_error.decline_code'];
        yield 'error type' => ['PaymentIntent', $error('type'), 128, '$.last_payment_error.type'];
        yield 'error message' => ['PaymentIntent', $error('message'), 1024, '$.last_payment_error.message'];
        yield 'error param' => ['PaymentIntent', $error('param'), 1024, '$.last_payment_error.param'];
        yield 'refund failure reason' => ['refund', static fn(string $value): array => [
            'id' => 're_1', 'amount' => 1, 'currency' => 'usd', 'created' => 1, 'failure_reason' => $value,
        ], 128, '$.failure_reason'];
    }

    public function refusesWithTheByteCapInTheMessage(): void
    {
        Expect::exception(MalformedResponseException::class)
            ->withMessage('Stripe PaymentIntent is malformed: $.status String must be at most 255 bytes');
        StripeSchema::parse(
            schema: StripeSchema::paymentIntent(),
            payload: ['id' => 'pi_1', 'amount' => 1, 'currency' => 'usd', 'created' => 1, 'status' => str_repeat('é', 128)],
            what: 'PaymentIntent',
        );
    }

    #[DataProvider('codePointBoundaryProvider')]
    public function boundsTheOtherFieldsInCodePoints(string $field, int $maximum, \Closure $payload): void
    {
        Assert::true(is_array(StripeSchema::parse(schema: StripeSchema::paymentIntent(), payload: $payload($maximum), what: 'PaymentIntent')));

        Expect::exception(MalformedResponseException::class);
        StripeSchema::parse(schema: StripeSchema::paymentIntent(), payload: $payload($maximum + 1), what: 'PaymentIntent');
    }

    /** @return iterable<string, array{string, int, \Closure(int): array<string, mixed>}> */
    public static function codePointBoundaryProvider(): iterable
    {
        $intent = static fn(array $extra): array => $extra + ['id' => 'pi_1', 'amount' => 1, 'currency' => 'usd', 'created' => 1, 'status' => 'succeeded'];

        yield 'confirmation method' => ['confirmation_method', 255, static fn(int $length): array => $intent(['confirmation_method' => str_repeat('m', $length)])];
        yield 'id' => ['id', 255, static fn(int $length): array => $intent(['id' => 'pi_' . str_repeat('A', $length - 3)])];
        yield 'redirect url' => ['url', 2048, static fn(int $length): array => $intent(['next_action' => [
            'type' => 'redirect_to_url',
            'redirect_to_url' => ['url' => 'https://a.test/' . str_repeat('p', $length - 15)],
        ]])];
        yield 'next action type' => ['type', 63, static fn(int $length): array => $intent(['next_action' => ['type' => str_repeat('t', $length)]])];
    }

    public function anchorsIdentifiersAtTheStart(): void
    {
        Expect::exception(MalformedResponseException::class);
        StripeSchema::parse(
            schema: StripeSchema::paymentIntent(),
            payload: ['id' => 'xpi_1', 'amount' => 1, 'currency' => 'usd', 'created' => 1, 'status' => 'succeeded'],
            what: 'PaymentIntent',
        );
    }

    public function summarizesAtMostThreeErrors(): void
    {
        try {
            StripeSchema::parse(schema: StripeSchema::paymentIntent(), payload: [], what: 'PaymentIntent');
            Assert::fail('Expected an empty payload to be refused');
        } catch (MalformedResponseException $exception) {
            Assert::string($exception->getMessage())->startsWith('Stripe PaymentIntent is malformed: $.id ');
            Assert::string($exception->getMessage())->endsWith('; (+2 more)');
            Assert::same(substr_count($exception->getMessage(), 'is missing'), 3);
        }

    }

    public function readsNestedDecodedObjects(): void
    {
        $next = new \stdClass();
        $next->type = 'redirect_to_url';
        $next->redirect_to_url = (object) ['url' => 'https://a.test/x'];
        $error = (object) ['code' => 'card_declined'];

        $parsed = StripeSchema::parse(
            schema: StripeSchema::paymentIntent(),
            payload: ['id' => 'pi_1', 'amount' => 1, 'currency' => 'usd', 'created' => 1, 'status' => 'requires_action', 'next_action' => $next, 'last_payment_error' => $error],
            what: 'PaymentIntent',
        );

        Assert::same($parsed['next_action'], ['type' => 'redirect_to_url', 'redirect_to_url' => ['url' => 'https://a.test/x']]);
        Assert::same($parsed['last_payment_error'], ['code' => 'card_declined']);
        Assert::same(StripeSchema::normalize(value: [$error, 'x']), [['code' => 'card_declined'], 'x']);
    }

    public function refusesANonObjectPayload(): void
    {
        Expect::exception(MalformedResponseException::class);
        StripeSchema::parse(schema: StripeSchema::eventPaymentIntent(), payload: 'pi_1', what: 'event PaymentIntent');
    }

    public function readsEveryRefundLinkShape(): void
    {
        $refund = ['id' => 're_1', 'amount' => 1, 'currency' => 'usd', 'created' => 1];

        foreach (['pi_1', ['id' => 'pi_1'], null] as $link) {
            Assert::same(StripeSchema::parse(schema: StripeSchema::refund(), payload: $refund + ['payment_intent' => $link], what: 'refund')['payment_intent'], $link);
        }

        Assert::same(StripeSchema::parse(schema: StripeSchema::eventRefund(), payload: ['id' => 're_1', 'payment_intent' => ['id' => 'pi_1']], what: 'event refund')['payment_intent'], ['id' => 'pi_1']);
    }

    private function schema(string $what): SchemaInterface
    {
        return $what === 'refund' ? StripeSchema::refund() : StripeSchema::paymentIntent();
    }
}
