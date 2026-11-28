<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe;

/**
 * @api
 */
final readonly class StripeGatewayConfig
{
    private const string API_VERSION_PATTERN = '/^[0-9]{4}-[0-9]{2}-[0-9]{2}\.[a-z]+\z/';

    /**
     * Response and webhook shapes follow the API version's series; the
     * schemas, fixtures and status tables of this adapter version are those
     * of `dahlia`. A dated `dahlia` release is accepted, another series needs
     * the adapter version written for it.
     */
    public const string API_SERIES = 'dahlia';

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

        if (!str_ends_with($value, '.' . self::API_SERIES)) {
            throw new \InvalidArgumentException(
                'Stripe API version ' . $value . ' is not of the ' . self::API_SERIES . ' series this adapter maps; '
                . 'a different Stripe API series needs a different version of rasuvaeff/payments-stripe',
            );
        }
    }
}
