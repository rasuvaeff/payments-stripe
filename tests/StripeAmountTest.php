<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests;

use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\PaymentsStripe\Internal\StripeAmount;
use Rasuvaeff\PaymentsStripe\Tests\Support\StripeCurrencyOracle;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

/**
 * `Money::$minorUnits` is the ISO 4217 minor unit (core 0.3 contract); Stripe
 * deviates for ISK/UGX, MGA and the three-decimal currencies
 * (https://docs.stripe.com/currencies).
 */
#[Test]
#[Covers(StripeAmount::class)]
final class StripeAmountTest
{
    private const array THREE_DECIMAL = ['BHD', 'JOD', 'KWD', 'OMR', 'TND'];

    #[DataProvider('wireProvider')]
    public function convertsToStripesAmount(Money $money, int $wire): void
    {
        Assert::same(StripeAmount::toWire(money: $money), $wire);
        Assert::true(StripeAmount::fromWire(amount: $wire, currency: $money->currency)->equals($money));
    }

    /** @return iterable<string, array{Money, int}> */
    public static function wireProvider(): iterable
    {
        yield '5 ISK is 500 at Stripe' => [new Money(minorUnits: 5, currency: 'ISK'), 500];
        yield '5000 ISK' => [new Money(minorUnits: 5000, currency: 'ISK'), 500000];
        yield 'UGX' => [new Money(minorUnits: 7, currency: 'UGX'), 700];
        yield 'zero ISK' => [new Money(minorUnits: 0, currency: 'ISK'), 0];
        yield 'USD passes through' => [new Money(minorUnits: 1099, currency: 'USD'), 1099];
        yield 'JPY passes through' => [new Money(minorUnits: 500, currency: 'JPY'), 500];
        yield 'HUF is two-decimal for charges' => [new Money(minorUnits: 1045, currency: 'HUF'), 1045];
        yield 'TWD is two-decimal for charges' => [new Money(minorUnits: 80045, currency: 'TWD'), 80045];
        yield 'KWD with last digit zero' => [new Money(minorUnits: 5120, currency: 'KWD'), 5120];
        yield '100.00 MGA is 100 at Stripe' => [new Money(minorUnits: 10000, currency: 'MGA'), 100];
        yield 'zero MGA' => [new Money(minorUnits: 0, currency: 'MGA'), 0];
    }

    #[DataProvider('threeDecimalProvider')]
    public function refusesAThreeDecimalAmountWithANonZeroLastDigit(string $currency): void
    {
        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('Stripe accepts ' . $currency . ' amounts only in multiples of 10 minor units');
        StripeAmount::toWire(money: new Money(minorUnits: 5124, currency: $currency));
    }

    /** @return iterable<string, array{string}> */
    public static function threeDecimalProvider(): iterable
    {
        foreach (self::THREE_DECIMAL as $currency) {
            yield $currency => [$currency];
        }
    }

    public function refusesAnIskAmountThatOverflowsOnTheWire(): void
    {
        $largest = intdiv(PHP_INT_MAX, 100);

        Assert::same(StripeAmount::toWire(money: new Money(minorUnits: $largest, currency: 'ISK')), $largest * 100);
        Expect::exception(\InvalidArgumentException::class)->withMessage('Stripe ISK amount is too large');
        StripeAmount::toWire(money: new Money(minorUnits: $largest + 1, currency: 'ISK'));
    }

    public function refusesAnMgaAmountWithAFractionOfAnAriary(): void
    {
        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('Stripe charges MGA in whole units: minor units must be a multiple of 100');
        StripeAmount::toWire(money: new Money(minorUnits: 10050, currency: 'MGA'));
    }

    public function refusesAnMgaAmountFromStripeThatOverflows(): void
    {
        $largest = intdiv(PHP_INT_MAX, 100);

        Assert::same(StripeAmount::fromWire(amount: $largest, currency: 'MGA')->minorUnits, $largest * 100);
        Expect::exception(MalformedResponseException::class)->withMessage('Stripe MGA amount is outside the supported integer range');
        StripeAmount::fromWire(amount: $largest + 1, currency: 'MGA');
    }

    public function refusesAFractionalIskAmountFromStripe(): void
    {
        Expect::exception(MalformedResponseException::class)->withMessage('Stripe ISK amount must be a multiple of 100');
        StripeAmount::fromWire(amount: 501, currency: 'ISK');
    }

    public function wrapsAnInvalidCurrencyFromStripe(): void
    {
        Expect::exception(MalformedResponseException::class)->withMessage('Stripe response contains invalid money');
        StripeAmount::fromWire(amount: 1, currency: 'usd');
    }

    public function wrapsANegativeAmountFromStripe(): void
    {
        Expect::exception(MalformedResponseException::class)->withMessage('Stripe response contains invalid money');
        StripeAmount::fromWire(amount: -1, currency: 'USD');
    }

    /**
     * Any amount either reaches Stripe as exactly the amount Stripe's own
     * currency rules call for, or is refused before a request: never a
     * different amount on the wire. The expectation comes from
     * `fixtures/currencies/stripe-amounts.json` (ISO 4217 exponents and
     * Stripe's currency page), not from the adapter's tables.
     */
    #[Property(runs: 400, generators: [StripeCurrencyOracle::class, 'moneyProperty'])]
    public function sendsWhatStripesCurrencyRulesCallFor(Money $money): void
    {
        $expected = StripeCurrencyOracle::expectedWire(money: $money);
        $shift = StripeCurrencyOracle::wireDecimals(currency: $money->currency) - StripeCurrencyOracle::isoExponent(currency: $money->currency);

        Classify::cover($shift > 0, 'scaled up (ISK, UGX)', 5.0);
        Classify::cover($shift < 0 && $expected !== null, 'scaled down (MGA)', 3.0);
        Classify::cover($expected === null, 'refused before the request', 5.0);
        Classify::cover($shift === 0 && $expected !== null, 'passes through', 20.0);

        try {
            $wire = StripeAmount::toWire(money: $money);
        } catch (\InvalidArgumentException) {
            Assert::null($expected);

            return;
        }

        Assert::same($wire, $expected);
        Assert::true(StripeAmount::fromWire(amount: $wire, currency: $money->currency)->equals($money));
    }

    /** @return iterable<string, array{Money}> */
    public static function sendsWhatStripesCurrencyRulesCallForExamples(): iterable
    {
        yield 'ISK' => [new Money(minorUnits: 5, currency: 'ISK')];
        yield 'UGX' => [new Money(minorUnits: 1, currency: 'UGX')];
        yield 'MGA whole ariary' => [new Money(minorUnits: 10000, currency: 'MGA')];
        yield 'MGA with iraimbilanja' => [new Money(minorUnits: 10050, currency: 'MGA')];
        yield 'JPY' => [new Money(minorUnits: 500, currency: 'JPY')];
        yield 'KWD refused' => [new Money(minorUnits: 5124, currency: 'KWD')];
        yield 'BHD accepted' => [new Money(minorUnits: 5120, currency: 'BHD')];
        yield 'HUF' => [new Money(minorUnits: 1045, currency: 'HUF')];
    }

    /**
     * Pins the currencies whose Stripe `amount` differs from the ISO minor
     * unit, computed from the copied sources. A change on Stripe's page or in
     * ISO 4217 that adds one fails here before it reaches the adapter.
     */
    public function knowsEveryCurrencyWhoseStripeAmountDiffersFromIso(): void
    {
        $differing = array_values(array_filter(
            StripeCurrencyOracle::currencies(),
            static fn(string $currency): bool => StripeCurrencyOracle::wireDecimals(currency: $currency) !== StripeCurrencyOracle::isoExponent(currency: $currency),
        ));

        Assert::same($differing, ['ISK', 'MGA', 'UGX']);
    }
}
