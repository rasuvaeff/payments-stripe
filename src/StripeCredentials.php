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
        return str_starts_with($this->secretKey, 'sk_test_') || str_starts_with($this->secretKey, 'rk_test_');
    }

    /**
     * Keeps the secret out of `var_dump()`, `print_r()`, Symfony VarDumper
     * (`dump()`, `dd()`) and other error-page dumpers.
     *
     * `#[\SensitiveParameter]` only redacts stack traces; it does nothing for a
     * dump of the object itself, which is how a credential most often reaches a
     * log or an error report. A private property's key is its mangled name
     * (`"\0" . class . "\0" . property`), the one an `(array)` cast produces:
     * VarDumper reads the object through that cast and overlays
     * `__debugInfo()` on it, so a matching key replaces the value, while a
     * plain key would be shown beside the unredacted one.
     *
     * @return array<non-empty-string, string>
     */
    public function __debugInfo(): array
    {
        return ["\0" . self::class . "\0secretKey" => '[REDACTED]'];
    }

    public function __serialize(): array
    {
        throw new \LogicException('StripeCredentials must not be serialized');
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('StripeCredentials must not be unserialized');
    }

}
