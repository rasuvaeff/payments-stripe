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
        return ["\0" . self::class . "\0value" => '[REDACTED]'];
    }

    public function __serialize(): array
    {
        throw new \LogicException('StripeWebhookSecret must not be serialized');
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('StripeWebhookSecret must not be unserialized');
    }

}
