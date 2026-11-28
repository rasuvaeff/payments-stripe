<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Payments\InvalidWebhook;
use Rasuvaeff\Payments\PaymentProvider;
use Rasuvaeff\Payments\ValidWebhook;
use Rasuvaeff\Payments\WebhookInput;
use Rasuvaeff\Payments\WebhookValidatorInterface;
use Rasuvaeff\PaymentsStripe\Internal\StripeProvider;
use Rasuvaeff\PaymentsStripe\Internal\StripeVocabulary;
use Rasuvaeff\PaymentsStripe\Internal\StripeWebhookPayload;

/**
 * Validates Stripe's timestamped HMAC-SHA256 signature over the exact body.
 *
 * @api
 */
final readonly class StripeWebhookValidator implements WebhookValidatorInterface
{
    private const int DEFAULT_TOLERANCE_SECONDS = 300;
    private const int MAXIMUM_TOLERANCE_SECONDS = 86_400;
    private const int EVENT_ID_MAXIMUM_LENGTH = 255;
    private const string SIGNATURE_PATTERN = '/^[a-f0-9]{64}\z/';

    /** @var int<1, 86400> */
    private int $toleranceSeconds;

    public function __construct(
        private StripeWebhookSecret $secret,
        private ClockInterface $clock,
        int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
    ) {
        // Stripe: "Don't use a tolerance value of 0" (https://docs.stripe.com/webhooks);
        // with clock skew it refuses nearly every delivery.
        if ($toleranceSeconds < 1 || $toleranceSeconds > self::MAXIMUM_TOLERANCE_SECONDS) {
            throw new \InvalidArgumentException('Stripe webhook tolerance must be between 1 and 86400 seconds');
        }

        $this->toleranceSeconds = $toleranceSeconds;
    }

    #[\Override]
    public function provider(): PaymentProvider
    {
        return StripeProvider::get();
    }

    #[\Override]
    public function validate(WebhookInput $input): ValidWebhook|InvalidWebhook
    {
        if ($input->provider->value !== StripeProvider::get()->value) {
            return new InvalidWebhook(reason: 'Webhook provider is not Stripe');
        }

        [$timestamp, $signatures] = $this->signatureParts(input: $input);

        if ($timestamp === null || $signatures === []) {
            return new InvalidWebhook(reason: 'Stripe-Signature header is malformed');
        }

        $currentTimestamp = $this->clock->now()->getTimestamp();

        if (abs($currentTimestamp - $timestamp) > $this->toleranceSeconds) {
            return new InvalidWebhook(reason: 'Stripe webhook timestamp is outside the allowed tolerance');
        }

        $expected = $this->secret->sign(payload: $timestamp . '.' . $input->rawBody);
        $matches = false;

        foreach ($signatures as $signature) {
            $matches = hash_equals($expected, $signature) || $matches;
        }

        if (!$matches) {
            return new InvalidWebhook(reason: 'Stripe webhook signature is invalid');
        }

        try {
            $payload = StripeWebhookPayload::decode(input: $input);
        } catch (\Throwable) {
            return new InvalidWebhook(reason: 'Stripe webhook body is not a JSON object');
        }

        $eventId = $payload['id'] ?? null;

        if (
            !is_string($eventId)
            || preg_match('/^' . preg_quote(StripeVocabulary::EVENT_ID_PREFIX, '/') . '[A-Za-z0-9]+\z/', $eventId) !== 1
            || strlen($eventId) > self::EVENT_ID_MAXIMUM_LENGTH
        ) {
            return new InvalidWebhook(reason: 'Stripe webhook event id is invalid');
        }

        return new ValidWebhook(providerEventId: $eventId);
    }

    /**
     * @return array{int<0, max>|null, list<non-empty-string>}
     */
    private function signatureParts(WebhookInput $input): array
    {
        $timestamp = null;
        $signatures = [];

        foreach ($input->header(name: 'Stripe-Signature') as $header) {
            foreach (explode(',', $header) as $part) {
                $pair = explode('=', trim($part), 2);
                $key = $pair[0];
                $value = $pair[1] ?? null;

                if ($key === 't' && is_string($value) && preg_match('/^[0-9]+\z/', $value) === 1) {
                    $parsed = filter_var($value, FILTER_VALIDATE_INT);
                    $timestamp = is_int($parsed) && $parsed >= 0 ? $parsed : null;
                }

                if ($key === 'v1' && $this->isSignature(value: $value)) {
                    $signatures[] = $value;
                }
            }
        }

        return [$timestamp, $signatures];
    }

    /**
     * @psalm-assert-if-true non-empty-string $value
     */
    private function isSignature(mixed $value): bool
    {
        return is_string($value) && preg_match(self::SIGNATURE_PATTERN, $value) === 1;
    }
}
