<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests\Support;

use Rasuvaeff\PaymentsStripe\Internal\StripeSchema;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;

/**
 * Well-formed Stripe objects drawn from the same schema that parses real
 * responses, with the statuses biased towards the documented ones so every
 * row of the status table is reached.
 */
final class StripeGenerators
{
    public const array PAYMENT_STATUSES = [
        'canceled', 'processing', 'requires_action', 'requires_capture',
        'requires_confirmation', 'requires_payment_method', 'succeeded',
    ];

    public const array REFUND_STATUSES = ['canceled', 'failed', 'pending', 'requires_action', 'succeeded'];

    /** @return ArbitraryInterface<array<string, mixed>> */
    public static function paymentIntent(): ArbitraryInterface
    {
        return Gen::map(Gen::tuple(
            StripeSchema::paymentIntent()->arbitrary(),
            self::status(known: self::PAYMENT_STATUSES),
            Gen::elements(['usd', 'jpy', 'isk', 'kwd']),
        ), static function (array $drawn): array {
            [$intent, $status, $currency] = $drawn;
            \assert(is_array($intent) && is_string($status) && is_string($currency));
            $intent['status'] = $status;
            $intent['currency'] = $currency;

            // ISK/UGX amounts are two-decimal at Stripe: whole krónur only.
            foreach (['amount', 'amount_received'] as $key) {
                if ($currency === 'isk' && isset($intent[$key]) && is_int($intent[$key])) {
                    $intent[$key] -= $intent[$key] % 100;
                }
            }

            return $intent;
        });
    }

    /** @return ArbitraryInterface<array<string, mixed>> */
    public static function refund(): ArbitraryInterface
    {
        return Gen::map(Gen::tuple(
            StripeSchema::refund()->arbitrary(),
            self::status(known: self::REFUND_STATUSES),
        ), static function (array $drawn): array {
            [$refund, $status] = $drawn;
            \assert(is_array($refund) && is_string($status));
            $refund['status'] = $status;
            $refund['currency'] = 'usd';
            $refund['payment_intent'] = 'pi_generated';

            return $refund;
        });
    }

    /** @return array<string, ArbitraryInterface> */
    public static function paymentIntentProperty(): array
    {
        return ['intent' => self::paymentIntent()];
    }

    /** @return array<string, ArbitraryInterface> */
    public static function refundProperty(): array
    {
        return ['refund' => self::refund()];
    }

    /**
     * A well-formed intent with one required field removed or retyped, and
     * the name of the field that was broken.
     *
     * @return array<string, ArbitraryInterface>
     */
    public static function brokenPaymentIntent(): array
    {
        $broken = Gen::map(Gen::tuple(
            self::paymentIntent(),
            Gen::elements(['id', 'amount', 'currency', 'created', 'status']),
            Gen::elements(['remove', 'null', 'wrong type', 'negative']),
        ), static function (array $drawn): array {
            [$intent, $field, $how] = $drawn;
            \assert(is_array($intent) && is_string($field) && is_string($how));
            $intent[$field] = match ($how) {
                'null' => null,
                'wrong type' => ['nested' => true],
                'negative' => -1,
                default => null,
            };

            if ($how === 'remove') {
                unset($intent[$field]);
            }

            return [$intent, $field . ': ' . $how];
        });

        return ['case' => $broken];
    }

    /**
     * @param list<string> $known
     * @return ArbitraryInterface<string>
     */
    private static function status(array $known): ArbitraryInterface
    {
        return Gen::frequency([
            [4, Gen::elements($known)],
            [1, Gen::stringFrom('abcdefghijklmnopqrstuvwxyz_', 1, 40)],
        ]);
    }

    private function __construct() {}
}
