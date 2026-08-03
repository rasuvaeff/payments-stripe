<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe;

use Rasuvaeff\Payments\AuthContext;

/**
 * @api
 */
final readonly class StripeCredentials
{
    /** @var non-empty-string */
    private string $secretKey;

    public function __construct(
        #[\SensitiveParameter]
        string $secretKey,
    ) {
        if ($secretKey === '' || strlen($secretKey) > 512 || preg_match('/[\x00-\x20\x7F]/', $secretKey) === 1) {
            throw new \InvalidArgumentException('Stripe secret key must be a non-empty token of at most 512 bytes');
        }

        $this->secretKey = $secretKey;
    }

    public function authentication(string $apiVersion, ?string $idempotencyKey = null): AuthContext
    {
        $headers = [
            'Authorization' => 'Bearer ' . $this->secretKey,
            'Stripe-Version' => $apiVersion,
        ];

        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        return AuthContext::fromHeaders(headers: $headers);
    }

    public function isTestMode(): bool
    {
        return str_starts_with($this->secretKey, 'sk_test_');
    }
}
