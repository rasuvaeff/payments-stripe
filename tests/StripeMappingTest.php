<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests;

use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\Payments\OperationId;
use Rasuvaeff\Payments\PaymentState;
use Rasuvaeff\Payments\ProviderRequestInfo;
use Rasuvaeff\Payments\RefundState;
use Rasuvaeff\PaymentsStripe\Internal\StripePayload;
use Rasuvaeff\PaymentsStripe\Internal\StripeResponseMapper;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(StripeResponseMapper::class)]
#[Covers(StripePayload::class)]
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
     * A value a core value object refuses — here a redirect that is not
     * HTTPS — is a malformed answer, not a bare `InvalidArgumentException`
     * (core 0.3 contract: mappers convert value-object errors).
     */
    public function wrapsValueObjectErrorsAsMalformed(): void
    {
        Expect::exception(MalformedResponseException::class)
            ->withMessage('Stripe response contains a value the payment contract rejects: Redirect URL must be an absolute HTTPS URL');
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

    public function wrapsRefundValueObjectErrorsAsMalformed(): void
    {
        Expect::exception(MalformedResponseException::class)
            ->withMessage('Stripe response contains a value the payment contract rejects: Raw refund status must not exceed 255 bytes');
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
}
