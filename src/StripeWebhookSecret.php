<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe;

/**
 * @api
 */
final readonly class StripeWebhookSecret
{
    private const string PREFIX = 'whsec_';
    private const int MAXIMUM_LENGTH = 512;
    private const string FORBIDDEN_BYTES_PATTERN = '/[\x00-\x20\x7F]/';

    /** @var non-empty-string */
    private string $value;

    public function __construct(
        #[\SensitiveParameter]
        string $value,
    ) {
        $this->assertToken(value: $value);

        $this->value = $value;
    }

    /** @return non-empty-string */
    public function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, $this->value);
    }

    /**
     * @psalm-assert non-empty-string $value
     */
    private function assertToken(#[\SensitiveParameter] string $value): void
    {
        if (
            !str_starts_with($value, self::PREFIX)
            || strlen($value) > self::MAXIMUM_LENGTH
            || preg_match(self::FORBIDDEN_BYTES_PATTERN, $value) === 1
        ) {
            throw new \InvalidArgumentException('Stripe webhook secret must be a whsec_ token of at most 512 bytes');
        }
    }
}
