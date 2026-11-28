<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe;

use Rasuvaeff\Payments\NextAction;

/**
 * The PaymentIntent carries a `client_secret` that the customer's browser
 * needs to confirm the payment through Stripe.js/Elements. Stripe designed
 * this value for client-side exposure: unlike API keys it is scoped to one
 * PaymentIntent, so handing it to the frontend is the intended flow.
 *
 * The value is still a credential: do not log it or persist it beyond the
 * checkout session, and never mix it into webhook payloads or observations.
 *
 * @api
 */
final readonly class ConfirmOnClient implements NextAction
{
    private const int MAXIMUM_LENGTH = 512;

    /** @var non-empty-string */
    private string $clientSecret;

    public function __construct(
        #[\SensitiveParameter]
        string $clientSecret,
    ) {
        if ($clientSecret === '') {
            throw new \InvalidArgumentException('Client secret must not be empty');
        }

        if (strlen($clientSecret) > self::MAXIMUM_LENGTH) {
            throw new \InvalidArgumentException('Client secret must not exceed ' . self::MAXIMUM_LENGTH . ' bytes');
        }

        $this->clientSecret = $clientSecret;
    }

    /**
     * The value for Stripe.js. A private property keeps it out of
     * `json_encode()`, `var_export()` and `(array)` dumps of an attempt.
     *
     * @return non-empty-string
     */
    public function clientSecret(): string
    {
        return $this->clientSecret;
    }

    /**
     * @return 'confirm_on_client'
     */
    #[\Override]
    public function type(): string
    {
        return 'confirm_on_client';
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
        return ["\0" . self::class . "\0clientSecret" => '[REDACTED]'];
    }

    public function __serialize(): array
    {
        throw new \LogicException('ConfirmOnClient must not be serialized');
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('ConfirmOnClient must not be unserialized');
    }

}
