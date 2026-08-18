<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe;

use Rasuvaeff\Payments\Internal\Assert;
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
    public string $clientSecret;

    public function __construct(
        #[\SensitiveParameter]
        string $clientSecret,
    ) {
        Assert::nonEmpty(value: $clientSecret, name: 'Client secret', maximumLength: self::MAXIMUM_LENGTH);

        $this->clientSecret = $clientSecret;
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
     * Keeps the secret out of `var_dump()`, debuggers and error-page dumpers.
     *
     * `#[\SensitiveParameter]` only redacts stack traces; it does nothing for a
     * dump of the object itself, which is how a credential most often reaches a
     * log or an error report.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['clientSecret' => '[REDACTED]'];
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
