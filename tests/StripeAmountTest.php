<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests;

use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\PaymentsStripe\Internal\StripeAmount;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

/**
 * `Money::$minorUnits` is the ISO 4217 minor unit (core 0.3 contract); Stripe
 * deviates for ISK/UGX and the three-decimal currencies
 * (https://docs.stripe.com/currencies#special-cases).
 */
#[Test]
#[Covers(StripeAmount::class)]
final class StripeAmountTest
{
    private const array TWO_DECIMAL_ON_THE_WIRE = ['ISK', 'UGX'];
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
     * Any amount either round-trips exactly through Stripe's representation
     * or is refused before a request: never a different amount on the wire.
     */
    #[Property(runs: 300)]
    public function roundTripsOrRefusesBeforeTheRequest(Money $money): void
    {
        $twoDecimal = in_array($money->currency, self::TWO_DECIMAL_ON_THE_WIRE, strict: true);
        $threeDecimal = in_array($money->currency, self::THREE_DECIMAL, strict: true);
        $refused = $threeDecimal && $money->minorUnits % 10 !== 0;

        Classify::cover($twoDecimal, 'ISK/UGX scaled by 100', 10.0);
        Classify::cover($threeDecimal && !$refused, 'three-decimal accepted', 1.0);
        Classify::cover($refused, 'three-decimal refused', 10.0);
        Classify::cover(!$twoDecimal && !$threeDecimal, 'passes through', 20.0);

        try {
            $wire = StripeAmount::toWire(money: $money);
        } catch (\InvalidArgumentException) {
            Assert::true($refused);

            return;
        }

        Assert::false($refused);
        Assert::same($wire, $twoDecimal ? $money->minorUnits * 100 : $money->minorUnits);
        Assert::true(StripeAmount::fromWire(amount: $wire, currency: $money->currency)->equals($money));
    }

    /** @return array<string, ArbitraryInterface> */
    public static function roundTripsOrRefusesBeforeTheRequestGenerators(): array
    {
        return [
            'money' => Gen::forClass(Money::class, overrides: [
                'minorUnits' => Gen::intBetween(0, 1_000_000_000_000),
                'currency' => Gen::elements(['USD', 'EUR', 'JPY', 'HUF', 'TWD', 'ISK', 'UGX', 'BHD', 'JOD', 'KWD', 'OMR', 'TND']),
            ]),
        ];
    }

    /** @return iterable<string, array{Money}> */
    public static function roundTripsOrRefusesBeforeTheRequestExamples(): iterable
    {
        yield 'ISK' => [new Money(minorUnits: 5, currency: 'ISK')];
        yield 'UGX' => [new Money(minorUnits: 1, currency: 'UGX')];
        yield 'JPY' => [new Money(minorUnits: 500, currency: 'JPY')];
        yield 'KWD refused' => [new Money(minorUnits: 5124, currency: 'KWD')];
        yield 'BHD accepted' => [new Money(minorUnits: 5120, currency: 'BHD')];
        yield 'HUF' => [new Money(minorUnits: 1045, currency: 'HUF')];
    }
}
