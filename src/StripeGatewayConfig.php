<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe;

/**
 * @api
 */
final readonly class StripeGatewayConfig
{
    private const string API_VERSION_PATTERN = '/^[0-9]{4}-[0-9]{2}-[0-9]{2}\.[a-z]+\z/';

    /** @var non-empty-string */
    public string $apiBaseUri;

    /** @var non-empty-string */
    public string $apiVersion;

    public function __construct(
        string $apiBaseUri = 'https://api.stripe.com',
        string $apiVersion = '2026-07-29.dahlia',
    ) {
        $this->assertBaseUri(value: $apiBaseUri);
        $this->assertApiVersion(value: $apiVersion);

        $this->apiBaseUri = $apiBaseUri;
        $this->apiVersion = $apiVersion;
    }

    /**
     * @psalm-assert non-empty-string $value
     */
    private function assertBaseUri(string $value): void
    {
        $parts = parse_url($value);

        if (
            !is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || !isset($parts['host'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || str_ends_with($value, '/')
        ) {
            throw new \InvalidArgumentException('Stripe API base URI must be an absolute HTTPS URI without a trailing slash');
        }
    }

    /**
     * @psalm-assert non-empty-string $value
     */
    private function assertApiVersion(string $value): void
    {
        if (preg_match(self::API_VERSION_PATTERN, $value) !== 1) {
            throw new \InvalidArgumentException('Invalid Stripe API version');
        }
    }
}
