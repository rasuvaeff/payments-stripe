<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Internal;

use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\Money;

/**
 * Converts between the core's ISO 4217 minor units and Stripe's `amount`.
 *
 * Stripe takes most currencies in their ISO minor unit, with two documented
 * exceptions (https://docs.stripe.com/currencies#special-cases and
 * https://docs.stripe.com/currencies#three-decimal):
 *
 * - ISK and UGX have ISO exponent 0, but Stripe keeps them two-decimal for
 *   backwards compatibility: 5 ISK is `amount=500`. Sent unconverted,
 *   `Money(5000, 'ISK')` would charge 50 ISK.
 * - BHD, JOD, KWD, OMR and TND are three-decimal in both, but Stripe accepts
 *   only an amount whose last digit is 0.
 *
 * HUF and TWD are two-decimal for charges at Stripe (the divisible-by-100
 * rule on that page is for payouts), so they pass through unchanged.
 *
 * @internal
 */
final class StripeAmount
{
    private const array TWO_DECIMAL_ON_THE_WIRE = ['ISK', 'UGX'];
    private const array LAST_DIGIT_ZERO = ['BHD', 'JOD', 'KWD', 'OMR', 'TND'];
    private const int WIRE_FACTOR = 100;
    private const int THREE_DECIMAL_STEP = 10;

    /**
     * @throws \InvalidArgumentException when Stripe cannot represent the amount exactly
     */
    public static function toWire(Money $money): int
    {
        if (in_array($money->currency, self::TWO_DECIMAL_ON_THE_WIRE, strict: true)) {
            if ($money->minorUnits > intdiv(PHP_INT_MAX, self::WIRE_FACTOR)) {
                throw new \InvalidArgumentException('Stripe ' . $money->currency . ' amount is too large');
            }

            return $money->minorUnits * self::WIRE_FACTOR;
        }

        if (
            in_array($money->currency, self::LAST_DIGIT_ZERO, strict: true)
            && $money->minorUnits % self::THREE_DECIMAL_STEP !== 0
        ) {
            throw new \InvalidArgumentException(
                'Stripe accepts ' . $money->currency . ' amounts only in multiples of 10 minor units',
            );
        }

        return $money->minorUnits;
    }

    /**
     * @throws MalformedResponseException when the amount is not a valid Money in that currency
     */
    public static function fromWire(int $amount, string $currency): Money
    {
        if (in_array($currency, self::TWO_DECIMAL_ON_THE_WIRE, strict: true)) {
            if ($amount % self::WIRE_FACTOR !== 0) {
                throw new MalformedResponseException(
                    'Stripe ' . $currency . ' amount must be a multiple of 100',
                );
            }

            $amount = intdiv($amount, self::WIRE_FACTOR);
        }

        try {
            return new Money(minorUnits: $amount, currency: $currency);
        } catch (\InvalidArgumentException $exception) {
            throw new MalformedResponseException('Stripe response contains invalid money', previous: $exception);
        }
    }

    private function __construct() {}
}
