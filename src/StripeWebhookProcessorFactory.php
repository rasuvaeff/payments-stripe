<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Payments\WebhookEventAcceptanceInterface;
use Rasuvaeff\Payments\WebhookEventStoreInterface;
use Rasuvaeff\Payments\WebhookProcessor;

/**
 * Assembles the Stripe side of the webhook pipeline: signature validator,
 * event-type extractor, recognizer and payload mapper bound to a
 * {@see WebhookProcessor} with the application's event store and acceptance
 * mode. This is the whole list of Stripe objects an endpoint needs — the
 * store and the acceptance strategy stay application-owned because they are
 * the durable boundary.
 *
 * ```php
 * $processor = StripeWebhookProcessorFactory::create(
 *     secret: new StripeWebhookSecret($_ENV['STRIPE_WEBHOOK_SECRET']),
 *     clock: $clock,
 *     eventStore: $eventStore,
 *     eventAcceptance: new QueuedWebhookEventAcceptance($queue),
 * );
 * ```
 *
 * @api
 */
final readonly class StripeWebhookProcessorFactory
{
    public static function create(
        StripeWebhookSecret $secret,
        ClockInterface $clock,
        WebhookEventStoreInterface $eventStore,
        WebhookEventAcceptanceInterface $eventAcceptance,
        int $toleranceSeconds = 300,
    ): WebhookProcessor {
        return new WebhookProcessor(
            validator: new StripeWebhookValidator(secret: $secret, clock: $clock, toleranceSeconds: $toleranceSeconds),
            eventTypeExtractor: new StripeWebhookEventTypeExtractor(),
            eventRecognizer: new StripeWebhookEventRecognizer(),
            payloadMapper: new StripeWebhookPayloadMapper(),
            eventStore: $eventStore,
            eventAcceptance: $eventAcceptance,
        );
    }
}
