<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe;

/**
 * @api
 */
final readonly class StripeWebhookSecret
{
    /** @var non-empty-string */
    private string $value;

    public function __construct(
        #[\SensitiveParameter]
        string $value,
    ) {
        if ($value === '') {
            throw new \InvalidArgumentException('Stripe webhook secret must be a whsec_ token of at most 512 bytes');
        }

        if (
            !str_starts_with($value, 'whsec_')
            || strlen($value) > 512
            || preg_match('/[\x00-\x20\x7F]/', $value) === 1
        ) {
            throw new \InvalidArgumentException('Stripe webhook secret must be a whsec_ token of at most 512 bytes');
        }

        $this->value = $value;
    }

    /** @return non-empty-string */
    public function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, $this->value);
    }
}
