<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Payments\WebhookInput;
use Rasuvaeff\Payments\WebhookValidationResult;
use Rasuvaeff\Payments\WebhookValidatorInterface;
use Rasuvaeff\PaymentsContracts\PaymentProvider;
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
    public function __construct(
        private StripeWebhookSecret $secret,
        private ClockInterface $clock,
        private int $toleranceSeconds = 300,
    ) {
        if ($toleranceSeconds < 0 || $toleranceSeconds > 86_400) {
            throw new \InvalidArgumentException('Stripe webhook tolerance must be between 0 and 86400 seconds');
        }
    }

    #[\Override]
    public function provider(): PaymentProvider
    {
        return StripeProvider::get();
    }

    #[\Override]
    public function validate(WebhookInput $input): WebhookValidationResult
    {
        if ($input->provider != StripeProvider::get()) {
            return WebhookValidationResult::invalid(reason: 'Webhook provider is not Stripe');
        }

        [$timestamp, $signatures] = $this->signatureParts(input: $input);

        if ($timestamp === null || $signatures === []) {
            return WebhookValidationResult::invalid(reason: 'Stripe-Signature header is malformed');
        }

        $currentTimestamp = $this->clock->now()->getTimestamp();

        if (abs($currentTimestamp - $timestamp) > $this->toleranceSeconds) {
            return WebhookValidationResult::invalid(reason: 'Stripe webhook timestamp is outside the allowed tolerance');
        }

        $expected = $this->secret->sign(payload: $timestamp . '.' . $input->rawBody);
        $matches = false;

        foreach ($signatures as $signature) {
            $matches = hash_equals($expected, $signature) || $matches;
        }

        if (!$matches) {
            return WebhookValidationResult::invalid(reason: 'Stripe webhook signature is invalid');
        }

        try {
            $payload = StripeWebhookPayload::decode(input: $input);
        } catch (\Throwable) {
            return WebhookValidationResult::invalid(reason: 'Stripe webhook body is not a JSON object');
        }

        $eventId = $payload['id'] ?? null;

        if (
            !is_string($eventId)
            || preg_match('/^' . preg_quote(StripeVocabulary::EVENT_ID_PREFIX, '/') . '[A-Za-z0-9]+\z/', $eventId) !== 1
            || strlen($eventId) > 255
        ) {
            return WebhookValidationResult::invalid(reason: 'Stripe webhook event id is invalid');
        }

        return WebhookValidationResult::valid(providerEventId: $eventId);
    }

    /**
     * @return array{int|null, list<string>}
     */
    private function signatureParts(WebhookInput $input): array
    {
        $timestamp = null;
        $signatures = [];

        foreach ($input->header(name: 'Stripe-Signature') as $header) {
            foreach (explode(',', $header) as $part) {
                [$key, $value] = array_pad(explode('=', trim($part), 2), 2, null);

                if ($key === 't' && is_string($value) && preg_match('/^[0-9]+\z/', $value) === 1) {
                    $parsed = filter_var($value, FILTER_VALIDATE_INT);
                    $timestamp = is_int($parsed) && $parsed >= 0 ? $parsed : null;
                }

                if ($key === 'v1' && is_string($value) && preg_match('/^[a-f0-9]{64}\z/', $value) === 1) {
                    $signatures[] = $value;
                }
            }
        }

        return [$timestamp, $signatures];
    }
}
