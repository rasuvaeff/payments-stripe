<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests;

use Nyholm\Psr7\Response;
use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\Payments\OperationId;
use Rasuvaeff\Payments\PaymentState;
use Rasuvaeff\Payments\ProviderRequestInfo;
use Rasuvaeff\Payments\RefundState;
use Rasuvaeff\PaymentsStripe\Internal\StripeResponseMapper;
use Rasuvaeff\PaymentsStripe\Internal\StripeSchema;
use Rasuvaeff\PaymentsStripe\Tests\Support\StripeGenerators;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(StripeResponseMapper::class)]
#[Covers(StripeSchema::class)]
final class StripeMappingTest
{
    #[DataProvider('paymentStateProvider')]
    public function mapsPaymentStates(string $status, PaymentState $expected): void
    {
        Assert::same(StripeResponseMapper::paymentState(status: $status), $expected);
    }

    /** @return iterable<string, array{string, PaymentState}> */
    public static function paymentStateProvider(): iterable
    {
        yield 'canceled' => ['canceled', PaymentState::Canceled];
        yield 'processing' => ['processing', PaymentState::Processing];
        yield 'action' => ['requires_action', PaymentState::RequiresAction];
        yield 'capture' => ['requires_capture', PaymentState::RequiresCapture];
        yield 'method' => ['requires_payment_method', PaymentState::RequiresPaymentMethod];
        yield 'success' => ['succeeded', PaymentState::Succeeded];
        yield 'confirmation' => ['requires_confirmation', PaymentState::Pending];
        yield 'unknown' => ['new_future_status', PaymentState::Pending];
    }

    /**
     * The request currency was checked against the intent before the call,
     * so a refund answered in another currency means Stripe and the adapter
     * disagree about the payment. That is a malformed answer naming the
     * refund — never the core's `InvalidArgumentException`, which reads as
     * "nothing happened" after money has moved, and never a pending refund
     * that silently records the requested currency.
     */
    #[DataProvider('refundStatusProvider')]
    public function refusesARefundAnsweredInAnotherCurrency(string $status): void
    {
        Expect::exception(MalformedResponseException::class)
            ->withMessage('Stripe refund re_1 is in USD, not the requested JPY');
        (new StripeResponseMapper())->refundAttempt(
            payload: [
                'id' => 're_1',
                'status' => $status,
                'amount' => 1000,
                'currency' => 'usd',
                'payment_intent' => 'pi_1',
                'created' => 1780000000,
            ],
            operationId: new OperationId(value: 'op_refund'),
            requestInfo: new ProviderRequestInfo(receivedAt: new \DateTimeImmutable('@1780000000')),
            requestedAmount: new Money(minorUnits: 1000, currency: 'JPY'),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function refundStatusProvider(): iterable
    {
        yield 'succeeded' => ['succeeded'];
        yield 'pending' => ['pending'];
    }

    public function keepsTheRequestedAmountOfAPendingRefundInTheSameCurrency(): void
    {
        $attempt = (new StripeResponseMapper())->refundAttempt(
            payload: [
                'id' => 're_1',
                'status' => 'pending',
                'amount' => 1000,
                'currency' => 'usd',
                'payment_intent' => 'pi_1',
                'created' => 1780000000,
            ],
            operationId: new OperationId(value: 'op_refund'),
            requestInfo: new ProviderRequestInfo(receivedAt: new \DateTimeImmutable('@1780000000')),
            requestedAmount: new Money(minorUnits: 900, currency: 'USD'),
        );

        Assert::same($attempt->requestedAmount->minorUnits, 900);
        Assert::same($attempt->requestedAmount->currency, 'USD');
        Assert::null($attempt->actualAmount);
    }

    #[DataProvider('refundStateProvider')]
    public function mapsRefundStates(string $status, RefundState $expected): void
    {
        Assert::same(StripeResponseMapper::refundState(status: $status), $expected);
    }

    /** @return iterable<string, array{string, RefundState}> */
    public static function refundStateProvider(): iterable
    {
        yield 'success' => ['succeeded', RefundState::Succeeded];
        yield 'failed' => ['failed', RefundState::Failed];
        yield 'canceled' => ['canceled', RefundState::Canceled];
        yield 'pending' => ['pending', RefundState::Pending];
        yield 'future' => ['requires_action', RefundState::Pending];
    }

    #[Property(runs: 200, auto: true)]
    public function unknownStatusesAlwaysMapToPending(string $noise): void
    {
        $status = 'unknown_' . $noise;

        Classify::when($noise === '', 'empty noise');

        Assert::same(StripeResponseMapper::paymentState(status: $status), PaymentState::Pending);
        Assert::same(StripeResponseMapper::refundState(status: $status), RefundState::Pending);
    }

    /** @return iterable<string, array{string}> */
    public static function unknownStatusesAlwaysMapToPendingExamples(): iterable
    {
        yield 'empty noise' => [''];
        yield 'near-known payment status' => ['succeeded_'];
        yield 'numeric noise' => ['123'];
    }

    /**
     * A redirect that is not HTTPS — which RedirectToUrl would refuse — is a
     * malformed answer already at the schema, not a bare
     * `InvalidArgumentException` (core 0.3 contract).
     */
    public function refusesANonHttpsRedirectAsMalformed(): void
    {
        Expect::exception(MalformedResponseException::class)
            ->withMessage('Stripe PaymentIntent is malformed: $.next_action Value does not match any of 2 schemas');
        (new StripeResponseMapper())->paymentAttempt(
            payload: [
                'id' => 'pi_1',
                'amount' => 100,
                'currency' => 'usd',
                'created' => 1785686400,
                'status' => 'requires_action',
                'next_action' => ['type' => 'redirect_to_url', 'redirect_to_url' => ['url' => 'http://insecure.test']],
            ],
            operationId: new OperationId(value: 'op_vo'),
            requestInfo: new ProviderRequestInfo(receivedAt: new \DateTimeImmutable('@1785686500')),
        );
    }

    /**
     * A schema pattern's `$` also matches before a single trailing newline
     * (see StripeSchema), and the mapper re-checks the wire URL with the same
     * shape anchored by `\z`: a URL carrying one must not reach `RedirectToUrl`,
     * whose own httpsUrl check reads a byte-agnostic parse_url result.
     */
    public function refusesATrailingNewlineRedirectAsMalformed(): void
    {
        Expect::exception(MalformedResponseException::class)
            ->withMessage('Stripe redirect URL has invalid format');
        (new StripeResponseMapper())->paymentAttempt(
            payload: [
                'id' => 'pi_1',
                'amount' => 100,
                'currency' => 'usd',
                'created' => 1785686400,
                'status' => 'requires_action',
                'next_action' => ['type' => 'redirect_to_url', 'redirect_to_url' => ['url' => "https://ok.host/a\n"]],
            ],
            operationId: new OperationId(value: 'op_vo'),
            requestInfo: new ProviderRequestInfo(receivedAt: new \DateTimeImmutable('@1785686500')),
        );
    }

    /**
     * The action type is anchored the same way: `$` lets one trailing newline
     * through, and `redirect_to_url` followed by it would skip the redirect
     * branch and its URL check.
     */
    #[DataProvider('trailingNewlineActionTypeProvider')]
    public function refusesATrailingNewlineActionTypeAsMalformed(string $type): void
    {
        Expect::exception(MalformedResponseException::class)
            ->withMessage('Stripe next action type has invalid format');
        (new StripeResponseMapper())->paymentAttempt(
            payload: [
                'id' => 'pi_1',
                'amount' => 100,
                'currency' => 'usd',
                'created' => 1785686400,
                'status' => 'requires_action',
                'next_action' => ['type' => $type, 'redirect_to_url' => ['url' => 'http://not.https/a']],
            ],
            operationId: new OperationId(value: 'op_vo'),
            requestInfo: new ProviderRequestInfo(receivedAt: new \DateTimeImmutable('@1785686500')),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function trailingNewlineActionTypeProvider(): iterable
    {
        yield 'sdk action' => ["use_stripe_sdk\n"];
        yield 'redirect disguised as an sdk action' => ["redirect_to_url\n"];
    }

    /**
     * The provider request id is untrusted header data like any response
     * field: the VO refusal surfaces as the terminal MalformedResponseException
     * (adapter contract), not as a raw InvalidArgumentException.
     */
    public function mapsAnOversizedRequestIdToAMalformedResponse(): void
    {
        Expect::exception(MalformedResponseException::class)->withMessage(
            'Stripe response contains a value the payment contract rejects: Provider request id must not exceed 255 bytes',
        );
        (new StripeResponseMapper())->requestInfo(
            response: new Response(status: 200, headers: ['Request-Id' => str_repeat('r', 256)]),
            receivedAt: new \DateTimeImmutable('@1785686500'),
        );
    }

    /**
     * The schema caps a status at the value object's 255 bytes, so an
     * oversized one is refused while parsing.
     */
    public function refusesAnOversizedRefundStatusWhileParsing(): void
    {
        Expect::exception(MalformedResponseException::class)
            ->withMessage('Stripe refund is malformed: $.status String length must be at most 255, got 256');
        (new StripeResponseMapper())->refundAttempt(
            payload: [
                'id' => 're_1',
                'amount' => 100,
                'currency' => 'usd',
                'created' => 1785686400,
                'status' => str_repeat('s', 256),
                'payment_intent' => 'pi_1',
            ],
            operationId: new OperationId(value: 'op_vo'),
            requestInfo: new ProviderRequestInfo(receivedAt: new \DateTimeImmutable('@1785686500')),
        );
    }

    /**
     * Adapter property: any PaymentIntent the schema accepts maps, and its
     * state is exactly the documented table's (unknown statuses → Pending,
     * never Succeeded). The captured amount is present exactly when Stripe
     * reported `amount_received`.
     *
     * @param array<string, mixed> $intent
     */
    #[Property(runs: 300, generators: [StripeGenerators::class, 'paymentIntentProperty'])]
    public function anyWellFormedPaymentIntentMapsPerTheStatusTable(array $intent): void
    {
        $status = $intent['status'];
        \assert(is_string($status));
        $known = in_array($status, StripeGenerators::PAYMENT_STATUSES, strict: true);
        Classify::cover($known, 'documented status', 36.0);
        Classify::cover(!$known, 'unknown status', 5.0);
        Classify::cover(isset($intent['next_action']), 'next action', 5.0);
        Classify::cover(isset($intent['amount_received']), 'amount received', 5.0);

        $attempt = (new StripeResponseMapper())->paymentAttempt(
            payload: $intent,
            operationId: new OperationId(value: 'op_property'),
            requestInfo: new ProviderRequestInfo(receivedAt: new \DateTimeImmutable('@1785686500')),
        );

        Assert::same($attempt->state, StripeResponseMapper::paymentState(status: $status));
        Assert::same($attempt->rawStatus, $status);
        Assert::true($known || $attempt->state === PaymentState::Pending);
        Assert::same(!$attempt->capturedAmount instanceof \Rasuvaeff\Payments\Money, !isset($intent['amount_received']));
        Assert::same($attempt->amount->currency, strtoupper((string) $intent['currency']));
    }

    /**
     * Removing a field the adapter needs, or breaking its type, is refused
     * as malformed — never mapped, never a bare `InvalidArgumentException`.
     *
     * @param array{array<string, mixed>, string} $case
     */
    #[Property(runs: 200, generators: [StripeGenerators::class, 'brokenPaymentIntent'])]
    public function aBrokenPaymentIntentIsRefusedAsMalformed(array $case): void
    {
        [$intent, $field] = $case;
        Classify::label($field);

        Expect::exception(MalformedResponseException::class);
        (new StripeResponseMapper())->paymentAttempt(
            payload: $intent,
            operationId: new OperationId(value: 'op_property'),
            requestInfo: new ProviderRequestInfo(receivedAt: new \DateTimeImmutable('@1785686500')),
        );
    }

    /**
     * @param array<string, mixed> $refund
     */
    #[Property(runs: 300, generators: [StripeGenerators::class, 'refundProperty'])]
    public function anyWellFormedRefundMapsPerTheStatusTable(array $refund): void
    {
        $status = $refund['status'] ?? null;
        \assert(is_string($status));
        $state = StripeResponseMapper::refundState(status: $status);
        Classify::cover($state === RefundState::Succeeded, 'succeeded', 5.0);
        Classify::cover($state === RefundState::Failed, 'failed', 5.0);
        Classify::cover($state === RefundState::Pending, 'pending', 10.0);

        $attempt = (new StripeResponseMapper())->refundAttempt(
            payload: $refund,
            operationId: new OperationId(value: 'op_property'),
            requestInfo: new ProviderRequestInfo(receivedAt: new \DateTimeImmutable('@1785686500')),
        );

        Assert::same($attempt->state, $state);
        Assert::same($attempt->actualAmount instanceof \Rasuvaeff\Payments\Money, $state === RefundState::Succeeded);
        Assert::same($attempt->failure instanceof \Rasuvaeff\Payments\PaymentFailure, $status === 'failed');
        Assert::same($attempt->payment->id, 'pi_generated');
    }

    public function convertsAValueObjectRefusalIntoMalformed(): void
    {
        $exception = StripeResponseMapper::malformed(exception: new \InvalidArgumentException('Payment reference id must not be empty'));

        Assert::same($exception->getMessage(), 'Stripe response contains a value the payment contract rejects: Payment reference id must not be empty');
        Assert::instanceOf($exception->getPrevious(), \InvalidArgumentException::class);
    }
}
