<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests\Support;

use Rasuvaeff\Payments\Money;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;

/**
 * What Stripe expects in `amount`, computed from `fixtures/currencies/stripe-amounts.json`
 * — the ISO 4217 exponents and Stripe's currency page copied as data — and
 * never from the adapter's own tables, so a currency the adapter forgot shows
 * up as a mismatch instead of agreeing with itself.
 */
final class StripeCurrencyOracle
{
    /**
     * @var array{
     *     isoExponents: array<string, int>,
     *     stripePresentment: list<string>,
     *     stripeZeroDecimal: list<string>,
     *     stripeTwoDecimalForCompatibility: list<string>,
     *     stripeThreeDecimal: list<string>
     * }|null
     */
    private static ?array $data = null;

    /**
     * @return array{
     *     isoExponents: array<string, int>,
     *     stripePresentment: list<string>,
     *     stripeZeroDecimal: list<string>,
     *     stripeTwoDecimalForCompatibility: list<string>,
     *     stripeThreeDecimal: list<string>
     * }
     */
    public static function data(): array
    {
        if (self::$data === null) {
            $contents = file_get_contents(__DIR__ . '/../../fixtures/currencies/stripe-amounts.json');
            \assert(is_string($contents));
            /** @var array{isoExponents: array<string, int>, stripePresentment: list<string>, stripeZeroDecimal: list<string>, stripeTwoDecimalForCompatibility: list<string>, stripeThreeDecimal: list<string>} $decoded */
            $decoded = json_decode($contents, associative: true, flags: JSON_THROW_ON_ERROR);
            self::$data = $decoded;
        }

        return self::$data;
    }

    /**
     * Stripe-supported currencies the ISO list knows (ANG and STD are on
     * Stripe's page but no longer in ISO 4217, so they have no exponent to
     * compare against).
     *
     * @return list<string>
     */
    public static function currencies(): array
    {
        $data = self::data();
        $all = array_unique([...$data['stripePresentment'], ...$data['stripeZeroDecimal'], ...$data['stripeThreeDecimal']]);
        $known = array_values(array_filter($all, static fn(string $currency): bool => isset($data['isoExponents'][$currency])));
        sort($known);

        return $known;
    }

    /** Decimal places Stripe's `amount` carries for the currency. */
    public static function wireDecimals(string $currency): int
    {
        $data = self::data();

        return match (true) {
            in_array($currency, $data['stripeTwoDecimalForCompatibility'], strict: true) => 2,
            in_array($currency, $data['stripeZeroDecimal'], strict: true) => 0,
            in_array($currency, $data['stripeThreeDecimal'], strict: true) => 3,
            default => 2,
        };
    }

    public static function isoExponent(string $currency): int
    {
        return self::data()['isoExponents'][$currency] ?? throw new \LogicException('No ISO exponent for ' . $currency);
    }

    /** The `amount` Stripe must receive for this money, or null when it cannot be sent exactly. */
    public static function expectedWire(Money $money): ?int
    {
        $shift = self::wireDecimals(currency: $money->currency) - self::isoExponent(currency: $money->currency);
        $factor = 10 ** abs($shift);

        if ($shift < 0) {
            if ($money->minorUnits % $factor !== 0) {
                return null;
            }
            $wire = intdiv($money->minorUnits, $factor);
        } else {
            $wire = $money->minorUnits * $factor;
        }

        if (in_array($money->currency, self::data()['stripeThreeDecimal'], strict: true) && $wire % 10 !== 0) {
            return null;
        }

        return $wire;
    }

    /**
     * Every Stripe currency, with the ones whose wire form differs from ISO
     * drawn often enough to be reached on every run, and amounts that are
     * both whole and fractional in the larger unit.
     *
     * @return array<string, ArbitraryInterface>
     */
    public static function moneyProperty(): array
    {
        $data = self::data();
        $currency = Gen::frequency([
            [4, Gen::elements(self::currencies())],
            [2, Gen::elements($data['stripeTwoDecimalForCompatibility'])],
            [2, Gen::elements(['MGA'])],
            [2, Gen::elements($data['stripeThreeDecimal'])],
        ]);
        $minorUnits = Gen::frequency([
            [1, Gen::intBetween(0, 1_000_000_000_000)],
            [1, Gen::map(Gen::intBetween(0, 10_000_000_000), static fn(int $whole): int => $whole * 100)],
        ]);

        return [
            'money' => Gen::map(
                Gen::tuple($minorUnits, $currency),
                static function (array $drawn): Money {
                    [$minor, $code] = $drawn;
                    \assert(is_int($minor) && is_string($code));

                    return new Money(minorUnits: $minor, currency: $code);
                },
            ),
        ];
    }

    private function __construct() {}
}
