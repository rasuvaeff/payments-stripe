<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Internal;

use Rasuvaeff\PaymentsContracts\PaymentProvider;

/**
 * @internal
 */
final class StripeProvider
{
    public static function get(): PaymentProvider
    {
        return new PaymentProvider(value: 'stripe');
    }

    private function __construct() {}
}
