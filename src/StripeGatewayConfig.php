<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe;

/**
 * @api
 */
final readonly class StripeGatewayConfig
{
    public function __construct(
        public string $apiBaseUri = 'https://api.stripe.com',
        public string $apiVersion = '2026-07-29.dahlia',
    ) {
        $parts = parse_url($apiBaseUri);

        if (
            !is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || !isset($parts['host'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || str_ends_with($apiBaseUri, '/')
        ) {
            throw new \InvalidArgumentException('Stripe API base URI must be an absolute HTTPS URI without a trailing slash');
        }

        if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}\.[a-z]+\z/', $apiVersion) !== 1) {
            throw new \InvalidArgumentException('Invalid Stripe API version');
        }
    }
}
