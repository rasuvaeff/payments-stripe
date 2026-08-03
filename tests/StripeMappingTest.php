<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests;

use Rasuvaeff\PaymentsContracts\PaymentState;
use Rasuvaeff\PaymentsContracts\RefundState;
use Rasuvaeff\PaymentsStripe\Internal\StripeResponseMapper;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(StripeResponseMapper::class)]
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
        yield 'method' => ['requires_payment_method', PaymentState::Failed];
        yield 'success' => ['succeeded', PaymentState::Succeeded];
        yield 'confirmation' => ['requires_confirmation', PaymentState::Pending];
        yield 'unknown' => ['new_future_status', PaymentState::Pending];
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

    #[Property(runs: 200)]
    public function unknownStatusesAlwaysMapToPending(string $noise): void
    {
        $status = 'unknown_' . $noise;

        Assert::same(StripeResponseMapper::paymentState(status: $status), PaymentState::Pending);
        Assert::same(StripeResponseMapper::refundState(status: $status), RefundState::Pending);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function unknownStatusesAlwaysMapToPendingGenerators(): array
    {
        return ['noise' => Gen::stringAscii()];
    }
}
